<?php
declare(strict_types=1);
// 0.8: what counts as a full account. Until 0.7 only Microsoft. On servers with 'password_login' in config.php an
// account signed in with e-mail and password counts as well (owners whose photos are only on the iPhone / in iCloud),
// likewise with 'apple_login' (optional, needs the operator's own Apple developer account). Guests (e-mail link)
// never do. Without these settings the database needs no users.apple_id column and password_hash is ignored.
if (!function_exists('full_login_method')) {
    function full_login_method(?string $method): bool {
        global $config;
        return $method === 'microsoft'
            || ($method === 'password' && !empty($config['password_login']))
            || ($method === 'apple' && !empty($config['apple_login']));
    }
}
if (!function_exists('full_account_sql')) {
    /** SQL condition "this users row is a full account" (optionally with a table alias). */
    function full_account_sql(string $alias = ''): string {
        global $config;
        $p = $alias !== '' ? $alias . '.' : '';
        $parts = ["({$p}microsoft_id IS NOT NULL AND {$p}microsoft_id<>'')"];
        if (!empty($config['password_login'])) $parts[] = "({$p}password_hash IS NOT NULL AND {$p}password_hash<>'')";
        if (!empty($config['apple_login'])) $parts[] = "({$p}apple_id IS NOT NULL AND {$p}apple_id<>'')";
        return count($parts) === 1 ? $parts[0] : '(' . implode(' OR ', $parts) . ')';
    }
}
if (!function_exists('microsoft_login_enabled')) {
    /** 0.8 (plan 7b): a server can run without a Microsoft app (only e-mail/password, trips from the iPhone app). */
    function microsoft_login_enabled(array $config): bool {
        // Empty or still the template's placeholder (capitals and _ only, e.g. MICROSOFT_APPLICATION_ID) = no Microsoft.
        $set = static fn($value): bool => is_string($value) && trim($value) !== '' && !preg_match('/^[A-Z_]+$/', trim($value));
        return $set($config['microsoft_client_id'] ?? null) && $set($config['microsoft_client_secret'] ?? null);
    }
}
