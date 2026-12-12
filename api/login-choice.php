<?php
declare(strict_types=1);
// 0.8: sign-in page on servers with e-mail/password and/or Sign in with Apple: Microsoft, the password form and
// (optional) Apple. Part of login.php only; called directly it answers 404.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__ || !isset($config)) { http_response_code(404); exit; }
$e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$query = http_build_query(array_intersect_key($_GET, ['device_sync' => 1, 'select' => 1]));
$_SESSION['password_csrf'] ??= bin2hex(random_bytes(16));
$message = (string)($_SESSION['password_message'] ?? '');
unset($_SESSION['password_message']);
$button = 'display:flex;align-items:center;justify-content:center;padding:.95rem;border-radius:1rem;text-decoration:none;font-weight:600;border:0;font:inherit;font-weight:600;width:100%;cursor:pointer';
$field = 'font:inherit;width:100%;box-sizing:border-box;padding:.6rem;border-radius:.6rem;border:1px solid #b4c0d0';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Anmelden · Sign in</title>',
    '<body style="font:17px/1.5 system-ui;max-width:30rem;margin:2rem auto;padding:1rem;background:#f4f7f8;color:#16324a">',
    '<h1 style="font-size:1.5rem">Anmelden · Sign in</h1>';
if (password_login_enabled($config)) {
    echo $message !== '' ? '<p role="alert" style="color:#b42318;font-weight:600">' . $e($message) . '</p>' : '',
        '<form method="post" action="password-login.php" style="display:flex;flex-direction:column;gap:.7rem">',
        '<input type="hidden" name="csrf" value="', $e($_SESSION['password_csrf']), '">',
        '<label>E-Mail<br><input name="email" type="email" autocomplete="username" required style="', $field, '"></label>',
        '<label>Passwort · Password<br><input name="password" type="password" autocomplete="current-password" required style="', $field, '"></label>',
        '<button style="', $button, ';background:#c94f26;color:#fff">Anmelden · Sign in</button></form>',
        '<p style="margin-top:.6rem"><a href="password-set.php" style="color:#16324a">Passwort festlegen oder vergessen? · Set or forgot password?</a></p>',
        '<p style="text-align:center;color:#5e7480;margin:1.4rem 0 .4rem">oder · or</p>';
}
if (apple_settings($config)) {
    echo '<p><a href="apple-login.php', $query !== '' ? '?' . $e($query) : '', '" style="', $button, ';background:#000;color:#fff">Mit Apple anmelden · Sign in with Apple</a></p>';
}
// 7b: servers without a Microsoft app show no Microsoft button.
if (microsoft_login_enabled($config)) {
    echo '<p><a href="login.php?microsoft=1', $query !== '' ? '&amp;' . $e($query) : '', '" style="', $button, ';background:#16324a;color:#fff">Mit Microsoft anmelden · Sign in with Microsoft</a></p>',
        '<p style="font-size:.9rem;color:#5e7480">Mit Microsoft auch für Reisen aus OneDrive. Mit E-Mail und Passwort für Reisen aus den Fotos von iPhone und iCloud. · ',
        'Microsoft also for trips from OneDrive. E-mail and password for trips from iPhone and iCloud photos.</p>';
}
echo '</body></html>';
