<?php
declare(strict_types=1);
// 0.8: return from "Mit Apple anmelden". Step 1 (POST from Apple, no session: a session started here would replace
// the visitor's cookie) parks the answer; step 2 (GET, with the session) checks state and nonce, exchanges the code,
// verifies Apple's id_token and signs in. See apple.php.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $config = require __DIR__ . '/config.php';
    require_once __DIR__ . '/apple.php';
    if (!apple_settings($config)) { http_response_code(404); exit; }
    $field = static fn(string $name, int $max): string => is_string($_POST[$name] ?? null) && strlen($_POST[$name]) <= $max ? $_POST[$name] : '';
    $key = bin2hex(random_bytes(24));
    apple_pending_put($key, ['code' => $field('code', 2048), 'state' => $field('state', 128), 'user' => $field('user', 4096),
        'error' => $field('error', 128), 'expires' => time() + 120]);
    header('Cache-Control: no-store');
    header('Location: ' . rtrim((string)$config['app_url'], '/') . '/api/apple-callback.php?finish=' . $key, true, 303);
    exit;
}
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/apple.php';
$apple = apple_settings($config);
if (!$apple) { http_response_code(404); exit; }
header('Cache-Control: no-store');
$fail = static function (string $message): never {
    http_response_code(400);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>Anmeldung · Sign in</title><body style="font:17px/1.5 system-ui;max-width:30rem;margin:2rem auto;padding:1rem;background:#f4f7f8;color:#16324a">',
        '<h1 style="font-size:1.4rem">Anmeldung mit Apple</h1><p>', htmlspecialchars($message, ENT_QUOTES), '</p>',
        '<p><a href="../login.html" style="color:#c94f26">Erneut anmelden · Sign in again</a></p></body></html>';
    exit;
};
$key = (string)($_GET['finish'] ?? '');
$pending = preg_match('/^[a-f0-9]{48}$/D', $key) ? apple_pending_take($key) : null;
$state = (string)($_SESSION['apple_state'] ?? '');
$nonce = (string)($_SESSION['apple_nonce'] ?? '');
unset($_SESSION['apple_state'], $_SESSION['apple_nonce']);
if (!$pending || (int)($pending['expires'] ?? 0) < time()) $fail('Die Anmeldung ist abgelaufen. Bitte noch einmal anmelden.');
if (($pending['error'] ?? '') !== '') { header('Location: ../login.html', true, 303); exit; } // cancelled at Apple
if ($state === '' || !hash_equals($state, (string)$pending['state']) || (string)$pending['code'] === '') {
    $fail('Die Anmeldung konnte nicht bestätigt werden. Bitte noch einmal anmelden.');
}
try { $claims = apple_exchange($apple, $config, (string)$pending['code'], $nonce); }
catch (Throwable $error) { error_log('Apple sign-in: ' . $error->getMessage()); $fail('Apple hat die Anmeldung nicht bestätigt. Bitte noch einmal versuchen.'); }
$email = strtolower(trim((string)($claims['email'] ?? '')));
$verified = in_array($claims['email_verified'] ?? false, [true, 'true'], true);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$verified) $fail('Apple hat keine bestätigte E-Mail-Adresse geliefert.');
// Apple sends the name only on the very first sign-in.
$user = json_decode((string)$pending['user'], true);
$name = trim(implode(' ', array_filter([(string)($user['name']['firstName'] ?? ''), (string)($user['name']['lastName'] ?? '')])));
$sub = (string)$claims['sub'];
$q = $db->prepare('SELECT id FROM users WHERE apple_id=? LIMIT 1'); $q->execute([$sub]); $uid = (int)$q->fetchColumn();
if (!$uid) { $q = $db->prepare('SELECT id FROM users WHERE LOWER(email)=? LIMIT 1'); $q->execute([$email]); $uid = (int)$q->fetchColumn(); }
if ($uid) {
    $q = $db->prepare("UPDATE users SET apple_id=?,display_name=COALESCE(NULLIF(display_name,''),?) WHERE id=?");
    $q->execute([$sub, $name !== '' ? $name : $email, $uid]);
} else {
    $q = $db->prepare('INSERT INTO users(apple_id,email,display_name) VALUES(?,?,?)');
    $q->execute([$sub, $email, $name !== '' ? $name : $email]);
    $uid = (int)$db->lastInsertId();
}
$admins = array_map(static fn($address) => strtolower(trim((string)$address)), (array)($config['admin_emails'] ?? []));
if (in_array($email, $admins, true)) { $q = $db->prepare('UPDATE users SET is_admin=1 WHERE id=?'); $q->execute([$uid]); }
$returnToDevice = !empty($_SESSION['oauth_return_device_sync']) && ($_SESSION['device_sync_pending']['expires'] ?? 0) > time();
complete_login($uid, 'apple');
unset($_SESSION['oauth_return_device_sync']);
header('Location: ' . rtrim((string)$config['app_url'], '/') . ($returnToDevice ? '/api/device-sync.php?action=authorize' : '/#home'), true, 303);
exit;
