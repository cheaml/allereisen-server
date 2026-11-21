<?php
declare(strict_types=1);

// Personal travel pages: a short name (e.g. "anna") shows only that person's trips on this website.
// A subdomain such as anna.reisen.example.org forwards to /?reisen=anna, e.g. with this .htaccess in its own folder:
//   RewriteEngine On
//   RewriteRule ^\.well-known/acme-challenge/ - [L]
//   RewriteRule ^ https://reisen.example.org/?reisen=anna [R=302,L]
// Configured in config.php, never in the repository:
//   'personal_pages' => ['anna' => ['name' => 'Anna', 'emails' => ['anna@example.org']]],
// Several addresses are allowed because a person may sign in with more than one account.
// The page is a filter only: who may see which trip is decided exactly as on "Alle Reisen".

function personal_page_slug(string $slug): ?string {
    $slug = strtolower(trim($slug));
    return preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/', $slug) === 1 ? $slug : null;
}

/** @return array{slug:string,name:string,user_ids:list<int>}|null */
function personal_page(PDO $db, array $config, string $slug): ?array {
    $slug = personal_page_slug($slug);
    $pages = is_array($config['personal_pages'] ?? null) ? $config['personal_pages'] : [];
    $page = $slug !== null ? ($pages[$slug] ?? null) : null;
    if (!is_array($page)) return null;
    $name = trim((string)($page['name'] ?? ''));
    $emails = [];
    foreach ((array)($page['emails'] ?? []) as $email) {
        $email = strtolower(trim((string)$email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) $emails[$email] = true;
    }
    $ids = [];
    if ($emails) {
        $q = $db->prepare('SELECT id FROM users WHERE LOWER(email) IN (' . implode(',', array_fill(0, count($emails), '?')) . ') ORDER BY id');
        $q->execute(array_keys($emails));
        $ids = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    }
    return ['slug' => $slug, 'name' => $name !== '' ? $name : ucfirst($slug), 'user_ids' => $ids];
}

/** SQL condition for the trips of a personal page; no account yet means no trips. */
function personal_page_filter(array $page): string {
    return $page['user_ids'] ? ' AND t.user_id IN (' . implode(',', array_map('intval', $page['user_ids'])) . ')' : ' AND 1=0';
}
