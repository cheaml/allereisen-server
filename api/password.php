<?php
declare(strict_types=1);
// 0.8: sign-in with e-mail and password for owners without a Microsoft account (photos only on the iPhone / in
// iCloud). Switched on per server: 'password_login' => true in config.php. Works without any developer account.
// Who may have a password: addresses in admin_emails and accounts an administrator allowed to import (can_import).
// Guests keep the one-time e-mail link. Passwords are stored only as password_hash() in users.password_hash.
// A password is set (first time or forgotten) through a one-time link valid 24 hours: by e-mail (host mail, see
// mail.php host_mail) or, by the operator, with php tools/password-link.php ADDRESS on the server.

const PASSWORD_MIN_LENGTH = 10;
const PASSWORD_LINK_HOURS = 24;

function password_login_enabled(array $config): bool { return !empty($config['password_login']); }

/** May this address have a password? Main administrators (config) or existing admins/importers. */
function password_account_allowed(PDO $db, array $config, string $email): bool {
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return false;
    $main = array_map(static fn($e) => strtolower(trim((string)$e)), (array)($config['admin_emails'] ?? []));
    if (in_array($email, $main, true)) return true;
    $q = $db->prepare('SELECT 1 FROM users WHERE LOWER(email)=? AND (is_admin=1 OR can_import=1)');
    $q->execute([$email]);
    return (bool)$q->fetchColumn();
}

function password_link_file(string $directory, string $token): string { return $directory . '/password-' . hash('sha256', $token) . '.json'; }

/** Creates a one-time link token for the address (caller checked password_account_allowed). */
function password_link_create(string $directory, string $email): string {
    foreach (glob($directory . '/password-*.json') ?: [] as $old) {
        $data = json_decode((string)@file_get_contents($old), true);
        if (!is_array($data) || (int)($data['expires'] ?? 0) < time()) @unlink($old);
    }
    $token = bin2hex(random_bytes(32));
    $file = password_link_file($directory, $token);
    if (file_put_contents($file, json_encode(['email' => strtolower(trim($email)), 'expires' => time() + PASSWORD_LINK_HOURS * 3600]), LOCK_EX) === false) {
        throw new RuntimeException('password_link');
    }
    @chmod($file, 0600);
    return $token;
}
/** The address of a valid link, without using it up (for showing the form). */
function password_link_peek(string $directory, string $token): ?string {
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
    $data = json_decode((string)@file_get_contents(password_link_file($directory, $token)), true);
    return is_array($data) && (int)($data['expires'] ?? 0) >= time() ? (string)$data['email'] : null;
}
function password_link_use(string $directory, string $token): ?string {
    $email = password_link_peek($directory, $token);
    if ($email !== null && !@unlink(password_link_file($directory, $token))) return null; // only the first use counts
    return $email;
}

function password_problem(string $password, string $repeat): ?string {
    if (mb_strlen($password) < PASSWORD_MIN_LENGTH) return 'Das Passwort braucht mindestens ' . PASSWORD_MIN_LENGTH . ' Zeichen.';
    if (strlen($password) > 1000) return 'Das Passwort ist zu lang.';
    if (!hash_equals($password, $repeat)) return 'Die beiden Eingaben stimmen nicht überein.';
    return null;
}

/** Stores the password; creates the account for a main administrator who has none yet. Returns the user id. */
function password_store(PDO $db, array $config, string $email, string $password): int {
    $email = strtolower(trim($email));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $q = $db->prepare('SELECT id FROM users WHERE LOWER(email)=? LIMIT 1'); $q->execute([$email]); $uid = (int)$q->fetchColumn();
    if ($uid) { $q = $db->prepare('UPDATE users SET password_hash=? WHERE id=?'); $q->execute([$hash, $uid]); }
    else { $q = $db->prepare('INSERT INTO users(email,display_name,password_hash) VALUES(?,?,?)'); $q->execute([$email, $email, $hash]); $uid = (int)$db->lastInsertId(); }
    password_sync_admin($db, $config, $uid, $email);
    return $uid;
}
function password_sync_admin(PDO $db, array $config, int $uid, string $email): void {
    $main = array_map(static fn($e) => strtolower(trim((string)$e)), (array)($config['admin_emails'] ?? []));
    if (in_array(strtolower($email), $main, true)) { $q = $db->prepare('UPDATE users SET is_admin=1 WHERE id=?'); $q->execute([$uid]); }
}

/** Checks e-mail and password; returns the user id or 0. Same work for unknown addresses (no timing hint). */
function password_check(PDO $db, array $config, string $email, string $password): int {
    $email = strtolower(trim($email));
    $q = $db->prepare("SELECT id,password_hash FROM users WHERE LOWER(email)=? AND password_hash IS NOT NULL AND password_hash<>'' LIMIT 1");
    $q->execute([$email]); $row = $q->fetch(PDO::FETCH_ASSOC);
    $hash = $row ? (string)$row['password_hash'] : password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
    $ok = password_verify($password, $hash);
    if (!$row || !$ok || !password_account_allowed($db, $config, $email)) return 0;
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) { $q = $db->prepare('UPDATE users SET password_hash=? WHERE id=?'); $q->execute([password_hash($password, PASSWORD_DEFAULT), (int)$row['id']]); }
    password_sync_admin($db, $config, (int)$row['id'], $email);
    return (int)$row['id'];
}

/** At most 20 failed attempts per hour per address and network address, 200 per hour for the server. */
function password_throttle(string $directory, string $email, string $remote, bool $failed = false): bool {
    $file = $directory . '/password-attempts.json';
    $hour = gmdate('YmdH');
    $counts = [];
    $stored = json_decode((string)@file_get_contents($file), true);
    if (is_array($stored) && ($stored['hour'] ?? '') === $hour && is_array($stored['counts'] ?? null)) $counts = array_map('intval', $stored['counts']);
    $keys = ['e' . hash('sha256', strtolower(trim($email))), 'r' . hash('sha256', $remote)];
    if ($failed) {
        foreach ($keys as $key) $counts[$key] = ($counts[$key] ?? 0) + 1;
        $counts['all'] = ($counts['all'] ?? 0) + 1;
        file_put_contents($file, json_encode(['hour' => $hour, 'counts' => $counts]), LOCK_EX);
        @chmod($file, 0600);
    }
    foreach ($keys as $key) if (($counts[$key] ?? 0) >= 20) return false;
    return ($counts['all'] ?? 0) < 200;
}
