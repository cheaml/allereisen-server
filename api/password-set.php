<?php
declare(strict_types=1);
// 0.8: set a password (first time or forgotten) through a one-time link. See password.php.
//   GET  (no token)        form "send me a link"     POST action=request  mails the link (same answer for every address)
//   GET  ?token=…          form "new password"       POST action=set      stores it and signs in
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/password.php';
require_once __DIR__ . '/mail.php';
if (!password_login_enabled($config)) { http_response_code(404); exit; }
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex');
$cache = __DIR__ . '/cache';
$_SESSION['password_csrf'] ??= bin2hex(random_bytes(16));
$e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
$page = static function (string $title, string $html) use ($e): never {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">',
        '<title>', $e($title), '</title><body style="font:17px/1.5 system-ui;max-width:30rem;margin:2rem auto;padding:1rem;background:#f4f7f8;color:#16324a">',
        '<h1 style="font-size:1.4rem">', $e($title), '</h1>', $html, '</body></html>';
    exit;
};
$field = 'font:inherit;width:100%;box-sizing:border-box;padding:.6rem;border-radius:.6rem;border:1px solid #b4c0d0';
$button = 'font:inherit;padding:.9rem;background:#c94f26;color:#fff;border:0;border-radius:1rem;font-weight:600';
$csrf = '<input type="hidden" name="csrf" value="' . $e($_SESSION['password_csrf']) . '">';
$posted = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($posted && !hash_equals($_SESSION['password_csrf'], (string)($_POST['csrf'] ?? ''))) $page('Passwort', '<p>Bitte noch einmal versuchen.</p><p><a href="password-set.php">Zurück</a></p>');
$action = (string)($_POST['action'] ?? '');
$token = (string)($_POST['token'] ?? $_GET['token'] ?? '');

if ($posted && $action === 'request') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    // Every request counts against the limit (no flood of mails); the answer never reveals whether the address exists.
    if (password_throttle($cache, $email, $remote) && password_account_allowed($db, $config, $email)) {
        $link = rtrim((string)$config['app_url'], '/') . '/api/password-set.php?token=' . password_link_create($cache, $email);
        host_mail($config, $email, 'AlleReisen: Passwort festlegen',
            '<p>Mit diesem Link legst du dein Passwort für <strong>' . $e(parse_url((string)$config['app_url'], PHP_URL_HOST) ?: '') . '</strong> fest:</p>' .
            '<p><a href="' . $e($link) . '">Passwort festlegen</a></p><p>Der Link gilt ' . PASSWORD_LINK_HOURS . ' Stunden und nur einmal. ' .
            'Hast du ihn nicht angefordert, kannst du diese Mail ignorieren.</p>');
    }
    password_throttle($cache, $email, $remote, true);
    $page('Mail unterwegs', '<p>Wenn diese Adresse auf diesem Server ein Passwort haben darf, kommt in wenigen Minuten eine Mail mit einem Link. Er gilt ' .
        PASSWORD_LINK_HOURS . ' Stunden. Bitte auch im Spam-Ordner nachsehen.</p><p>Kommt keine Mail, kann dir der Betreiber der Website einen Link geben.</p><p><a href="login.php">Zur Anmeldung</a></p>');
}
if ($token !== '') {
    $email = password_link_peek($cache, $token);
    if ($email === null) $page('Link abgelaufen', '<p>Dieser Link ist abgelaufen oder wurde schon benutzt.</p><p><a href="password-set.php">Neuen Link anfordern</a></p>');
    $problem = null;
    if ($posted && $action === 'set') {
        $password = (string)($_POST['password'] ?? '');
        $problem = password_problem($password, (string)($_POST['repeat'] ?? ''));
        if ($problem === null) {
            if (password_link_use($cache, $token) !== $email || !password_account_allowed($db, $config, $email)) $page('Link abgelaufen', '<p>Dieser Link ist abgelaufen oder wurde schon benutzt.</p>');
            $uid = password_store($db, $config, $email, $password);
            unset($_SESSION['password_csrf']);
            complete_login($uid, 'password');
            header('Location: ' . rtrim((string)$config['app_url'], '/') . '/#home', true, 303);
            exit;
        }
    }
    $page('Passwort festlegen', ($problem !== null ? '<p role="alert" style="color:#b42318;font-weight:600">' . $e($problem) . '</p>' : '') .
        '<p>Für <strong>' . $e($email) . '</strong>. Mindestens ' . PASSWORD_MIN_LENGTH . ' Zeichen; ein Satz aus mehreren Wörtern ist gut zu merken und sicher.</p>' .
        '<form method="post" action="password-set.php" style="display:flex;flex-direction:column;gap:.7rem">' . $csrf .
        '<input type="hidden" name="action" value="set"><input type="hidden" name="token" value="' . $e($token) . '">' .
        '<input type="email" name="email" value="' . $e($email) . '" autocomplete="username" hidden>' .
        '<label>Neues Passwort<br><input name="password" type="password" autocomplete="new-password" minlength="' . PASSWORD_MIN_LENGTH . '" required style="' . $field . '"></label>' .
        '<label>Noch einmal<br><input name="repeat" type="password" autocomplete="new-password" minlength="' . PASSWORD_MIN_LENGTH . '" required style="' . $field . '"></label>' .
        '<button style="' . $button . '">Passwort speichern und anmelden</button></form>');
}
$page('Passwort festlegen oder vergessen', '<p>Gib deine E-Mail-Adresse ein. Du bekommst einen Link, mit dem du ein neues Passwort festlegst.</p>' .
    (host_mail_available($config) ? '' : '<p style="color:#b42318">Dieser Server verschickt keine Mails. Bitte den Betreiber der Website um einen Link.</p>') .
    '<form method="post" action="password-set.php" style="display:flex;flex-direction:column;gap:.7rem">' . $csrf .
    '<input type="hidden" name="action" value="request"><label>E-Mail<br><input name="email" type="email" autocomplete="username" required style="' . $field . '"></label>' .
    '<button style="' . $button . '">Link schicken</button></form><p><a href="login.php">Zur Anmeldung</a></p>');
