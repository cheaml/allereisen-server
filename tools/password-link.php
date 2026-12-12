<?php
declare(strict_types=1);
// 0.8: one-time link for setting a password (e-mail/password sign-in, 'password_login' => true), for the operator
// when the server sends no mail or the mail does not arrive. CLI only. Pass the link on to the person (valid 24 hours).
//   php tools/password-link.php ADDRESS [path/to/api/config.php]
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$email = strtolower(trim((string)($argv[1] ?? '')));
$configFile = $argv[2] ?? $root . '/api/config.php';
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Aufruf: php tools/password-link.php ADRESSE [api/config.php]\n"); exit(1); }
if (!is_file($configFile)) { fwrite(STDERR, "Konfiguration nicht gefunden: $configFile\n"); exit(1); }
$config = require $configFile;
$api = dirname(realpath($configFile));
require $api . '/password.php';
if (!password_login_enabled($config)) { fwrite(STDERR, "Auf diesem Server ist die Anmeldung mit Passwort aus ('password_login' => true in config.php).\n"); exit(1); }
$db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!password_account_allowed($db, $config, $email)) {
    fwrite(STDERR, "Diese Adresse darf kein Passwort haben: nur Adressen aus admin_emails und Konten mit Importrecht.\n"); exit(1);
}
echo rtrim((string)$config['app_url'], '/') . '/api/password-set.php?token=' . password_link_create($api . '/cache', $email) . "\n";
echo 'Gültig ' . PASSWORD_LINK_HOURS . " Stunden, nur einmal.\n";
