<?php
declare(strict_types=1);
// 0.8: sign-in with e-mail and password (form on the sign-in page of api/login.php). See password.php.
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/password.php';
if (!password_login_enabled($config) || $_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(404); exit; }
header('Cache-Control: no-store');
$back = static function (string $message): never {
    $_SESSION['password_message'] = $message;
    header('Location: login.php' . (!empty($_SESSION['oauth_return_device_sync']) ? '?device_sync=1' : ''), true, 303);
    exit;
};
if (!hash_equals((string)($_SESSION['password_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) $back('Bitte noch einmal versuchen.');
$email = strtolower(trim((string)($_POST['email'] ?? '')));
$password = (string)($_POST['password'] ?? '');
$cache = __DIR__ . '/cache';
$remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
if (!password_throttle($cache, $email, $remote)) $back('Zu viele Versuche. Bitte in einer Stunde noch einmal.');
sleep(1);
$uid = strlen($password) <= 1000 ? password_check($db, $config, $email, $password) : 0;
if (!$uid) { password_throttle($cache, $email, $remote, true); $back('E-Mail oder Passwort falsch.'); }
unset($_SESSION['password_csrf'], $_SESSION['password_message']);
$returnToDevice = !empty($_SESSION['oauth_return_device_sync']) && ($_SESSION['device_sync_pending']['expires'] ?? 0) > time();
complete_login($uid, 'password');
unset($_SESSION['oauth_return_device_sync']);
header('Location: ' . rtrim((string)$config['app_url'], '/') . ($returnToDevice ? '/api/device-sync.php?action=authorize' : '/#home'), true, 303);
exit;
