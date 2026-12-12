<?php
declare(strict_types=1);
// 0.8: start of "Mit Apple anmelden" (website and the app's server connection). See apple.php.
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/apple.php';
$apple = apple_settings($config);
if (!$apple) { http_response_code(404); exit; }
$_SESSION['oauth_return_device_sync'] = ($_GET['device_sync'] ?? '') === '1'
    && !empty($_SESSION['device_sync_pending'])
    && ($_SESSION['device_sync_pending']['expires'] ?? 0) > time();
$_SESSION['apple_state'] = bin2hex(random_bytes(24));
$_SESSION['apple_nonce'] = bin2hex(random_bytes(24));
header('Cache-Control: no-store');
header('Location: ' . $apple['base_url'] . '/auth/authorize?' . http_build_query([
    'response_type' => 'code', 'response_mode' => 'form_post', 'client_id' => $apple['client_id'],
    'redirect_uri' => apple_redirect_uri($config), 'scope' => 'name email',
    'state' => $_SESSION['apple_state'], 'nonce' => $_SESSION['apple_nonce'],
]), true, 303);
exit;
