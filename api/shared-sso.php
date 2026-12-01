<?php
declare(strict_types=1);

// Optional shared sign-in with sister sites on a common domain (config shared_cookie_domain, e.g. .example.org): the
// same cookies on that domain, set and read by all of them. Off without shared_cookie_domain.
//   lw_anmeldung = time of the last sign-in someone started themselves (button, password)
//   lw_abmeldung = time of the last sign-out on any site -> older sign-ins end, no silent sign-in until signing in again
//   lw_still     = time of the last silent attempt (at most every 12 hours; 0 after a sign-in)
//   lw_konto     = Microsoft account of the last sign-in (login name + directory), sent as login_hint so Microsoft can
//                  sign in silently even when several Microsoft accounts are signed in in the browser
// Only for Microsoft sign-ins; guest (e-mail link) sessions are left alone. Works without a database.

const LW_STILL_PAUSE = 12 * 3600;
const LW_CONSUMER_TENANT = '9188040d-6c67-4c5b-b112-36a304b66dad';

function lw_cookie_int(string $name): int {
    $value = $_COOKIE[$name] ?? '';
    return is_string($value) && ctype_digit($value) ? (int) $value : 0;
}

/** The common domain, if this site lies under it (otherwise the browser would refuse the cookie). */
function lw_cookie_domain(array $config = []): string {
    $domain = ltrim((string) ($config['shared_cookie_domain'] ?? ''), '.');
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?? '';
    return $domain !== '' && str_ends_with('.' . $host, '.' . $domain) ? '.' . $domain : '';
}

function lw_set_cookie(string $name, int|string $value, array $config = []): void {
    if (headers_sent()) return;
    setcookie($name, (string) $value, ['expires' => time() + 400 * 86400, 'path' => '/', 'domain' => lw_cookie_domain($config),
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    $_COOKIE[$name] = (string) $value;
}

/** May this browser be sent to Microsoft silently now? */
function lw_silent_allowed(): bool {
    $signedIn = lw_cookie_int('lw_anmeldung');
    if (lw_cookie_int('lw_abmeldung') > $signedIn) return false; // signed out somewhere and not signed in again since
    $tried = lw_cookie_int('lw_still');
    return $tried === 0 || $signedIn > $tried || time() - $tried >= LW_STILL_PAUSE;
}

/** Last Microsoft account from lw_konto: ['h' => login name, 't' => directory for the URL] or null. */
function lw_account(): ?array {
    $raw = $_COOKIE['lw_konto'] ?? '';
    if (!is_string($raw) || $raw === '' || strlen($raw) > 600) return null;
    $k = json_decode((string) base64_decode(strtr($raw, '-_', '+/'), true), true);
    if (!is_array($k) || !is_string($k['h'] ?? null) || !is_string($k['t'] ?? null) || strlen($k['h']) > 200
        || !preg_match('/^[^\s@]+@[^\s@]+$/', $k['h']) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $k['t'])) {
        return null;
    }
    return ['h' => $k['h'], 't' => $k['t'] === LW_CONSUMER_TENANT ? 'consumers' : $k['t']];
}

/** lw_konto value from an ID token's claims (the token comes straight from Microsoft's token endpoint over TLS). */
function lw_account_value(string $idToken): string {
    $parts = explode('.', $idToken);
    $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true) : null;
    if (!is_array($claims)) return '';
    $value = rtrim(strtr(base64_encode((string) json_encode([
        'h' => strtolower(trim((string) ($claims['preferred_username'] ?? $claims['email'] ?? ''))),
        't' => strtolower((string) ($claims['tid'] ?? '')),
    ])), '+/', '-_'), '=');
    $saved = $_COOKIE['lw_konto'] ?? null;
    $_COOKIE['lw_konto'] = $value;
    $ok = lw_account() !== null;
    if ($saved === null) unset($_COOKIE['lw_konto']); else $_COOKIE['lw_konto'] = $saved;
    return $ok ? $value : '';
}

/** Ends a Microsoft session when a sister site signed out after this sign-in. */
function lw_shared_sign_out_check(): void {
    if (!isset($_SESSION['user_id']) || ($_SESSION['auth_method'] ?? '') !== 'microsoft') return;
    $since = (int) ($_SESSION['login_at'] ?? 0);
    if ($since === 0) { $_SESSION['login_at'] = time(); return; }
    if (lw_cookie_int('lw_abmeldung') > $since) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}

function lw_authority(array $config): string {
    return rtrim((string) ($config['microsoft_authority'] ?? 'https://login.microsoftonline.com'), '/');
}
