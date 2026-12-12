<?php
declare(strict_types=1);
// 0.8: Sign in with Apple for owners without a Microsoft account (photos only on the iPhone / in iCloud).
// Switched on per server in config.php:
//   'apple_login' => ['client_id' => 'Services ID', 'team_id' => '…', 'key_id' => '…',
//                     'private_key_file' => '/home/…/AuthKey_….p8 (outside the web root)'],
// Apple only confirms who signs in (Apple ID "sub", e-mail, name on the first sign-in); it gives no access to photos.
// The callback is https://SERVER/api/apple-callback.php (register it at the Services ID, "Return URLs").

/** The validated settings, or null when Apple sign-in is off or incomplete. */
function apple_settings(array $config): ?array {
    $a = $config['apple_login'] ?? null;
    if (!is_array($a)) return null;
    foreach (['client_id', 'team_id', 'key_id', 'private_key_file'] as $key) {
        if (!is_string($a[$key] ?? null) || trim($a[$key]) === '') return null;
    }
    // base_url only for the local stand-in in tests; Apple's issuer is its base address.
    $a['base_url'] = rtrim(is_string($a['base_url'] ?? null) ? $a['base_url'] : 'https://appleid.apple.com', '/');
    return $a;
}
function apple_redirect_uri(array $config): string { return rtrim((string)$config['app_url'], '/') . '/api/apple-callback.php'; }

function apple_b64url(string $data): string { return rtrim(strtr(base64_encode($data), '+/', '-_'), '='); }
function apple_b64url_decode(string $data): string {
    $raw = base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
    if ($raw === false) throw new RuntimeException('apple_base64');
    return $raw;
}
function apple_der_length(int $length): string {
    if ($length < 128) return chr($length);
    $bytes = ltrim(pack('N', $length), "\0");
    return chr(0x80 | strlen($bytes)) . $bytes;
}
/** ES256 signature from OpenSSL (DER: SEQUENCE of two INTEGERs) to the 64-byte form JWT needs. */
function apple_der_signature_to_raw(string $der): string {
    if (strlen($der) < 8 || ord($der[0]) !== 0x30) throw new RuntimeException('apple_signature');
    $offset = 2 + ((ord($der[1]) & 0x80) ? (ord($der[1]) & 0x7f) : 0);
    $raw = '';
    for ($i = 0; $i < 2; $i++) {
        if (ord($der[$offset] ?? "\0") !== 0x02) throw new RuntimeException('apple_signature');
        $length = ord($der[$offset + 1]);
        $value = ltrim(substr($der, $offset + 2, $length), "\0");
        if (strlen($value) > 32) throw new RuntimeException('apple_signature');
        $raw .= str_pad($value, 32, "\0", STR_PAD_LEFT);
        $offset += 2 + $length;
    }
    return $raw;
}
/** Apple's client secret: a short-lived JWT signed with the .p8 key (ES256). */
function apple_client_secret(array $a): string {
    $pem = @file_get_contents($a['private_key_file']);
    $key = $pem === false ? false : openssl_pkey_get_private($pem);
    if ($key === false) throw new RuntimeException('apple_key');
    $header = apple_b64url(json_encode(['alg' => 'ES256', 'kid' => $a['key_id']]));
    $now = time();
    $claims = apple_b64url(json_encode(['iss' => $a['team_id'], 'iat' => $now, 'exp' => $now + 300,
        'aud' => 'https://appleid.apple.com', 'sub' => $a['client_id']]));
    if (!openssl_sign($header . '.' . $claims, $der, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('apple_sign');
    return $header . '.' . $claims . '.' . apple_b64url(apple_der_signature_to_raw($der));
}
/** RSA public key (JWK n/e) as PEM for openssl_verify. */
function apple_jwk_pem(array $jwk): string {
    $integer = static function (string $bytes): string {
        if (ord($bytes[0]) > 0x7f) $bytes = "\0" . $bytes;
        return "\x02" . apple_der_length(strlen($bytes)) . $bytes;
    };
    $sequence = static fn(string $body): string => "\x30" . apple_der_length(strlen($body)) . $body;
    $rsa = $sequence($integer(apple_b64url_decode((string)$jwk['n'])) . $integer(apple_b64url_decode((string)$jwk['e'])));
    $algorithm = $sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
    $spki = $sequence($algorithm . "\x03" . apple_der_length(strlen($rsa) + 1) . "\0" . $rsa);
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
/** Checks signature (Apple's published keys), issuer, audience, expiry and nonce; returns the claims. */
function apple_verify_id_token(string $jwt, array $keys, string $clientId, string $nonce, string $issuer): array {
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) throw new RuntimeException('apple_token');
    $header = json_decode(apple_b64url_decode($parts[0]), true);
    $claims = json_decode(apple_b64url_decode($parts[1]), true);
    if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256') throw new RuntimeException('apple_token');
    $jwk = null;
    foreach ($keys as $candidate) {
        if (is_array($candidate) && ($candidate['kty'] ?? '') === 'RSA' && ($candidate['kid'] ?? null) === ($header['kid'] ?? false)) $jwk = $candidate;
    }
    if ($jwk === null) throw new RuntimeException('apple_key_unknown');
    if (openssl_verify($parts[0] . '.' . $parts[1], apple_b64url_decode($parts[2]), apple_jwk_pem($jwk), OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('apple_signature_invalid');
    }
    $audience = (array)($claims['aud'] ?? []);
    if (($claims['iss'] ?? '') !== $issuer || !in_array($clientId, $audience, true)) throw new RuntimeException('apple_audience');
    if ((int)($claims['exp'] ?? 0) < time() - 60) throw new RuntimeException('apple_expired');
    if ($nonce === '' || !hash_equals($nonce, (string)($claims['nonce'] ?? ''))) throw new RuntimeException('apple_nonce');
    if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') throw new RuntimeException('apple_subject');
    return $claims;
}
function apple_http(string $url, ?array $form = null): array {
    $ch = curl_init($url);
    $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Accept: application/json']];
    if ($form !== null) $options += [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)];
    curl_setopt_array($ch, $options);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($data)) throw new RuntimeException('apple_http_' . $status);
    return $data;
}
/** Exchanges the authorization code and returns the verified id_token claims. */
function apple_exchange(array $a, array $config, string $code, string $nonce): array {
    $token = apple_http($a['base_url'] . '/auth/token', ['grant_type' => 'authorization_code', 'code' => $code,
        'redirect_uri' => apple_redirect_uri($config), 'client_id' => $a['client_id'], 'client_secret' => apple_client_secret($a)]);
    if (!is_string($token['id_token'] ?? null)) throw new RuntimeException('apple_no_id_token');
    $keys = apple_http($a['base_url'] . '/auth/keys')['keys'] ?? [];
    return apple_verify_id_token($token['id_token'], is_array($keys) ? $keys : [], $a['client_id'], $nonce, $a['base_url']);
}

// Apple answers with a cross-site POST, which carries no Lax session cookie. The answer is parked for two minutes
// under a random key (outside the web, api/cache is closed) and finished by a GET on this server, which does.
function apple_pending_file(string $key): string { return __DIR__ . '/cache/apple-' . hash('sha256', $key) . '.json'; }
function apple_pending_put(string $key, array $data): void {
    foreach (glob(__DIR__ . '/cache/apple-*.json') ?: [] as $old) { if (filemtime($old) < time() - 600) @unlink($old); }
    $file = apple_pending_file($key);
    if (file_put_contents($file, json_encode($data), LOCK_EX) === false) throw new RuntimeException('apple_pending');
    @chmod($file, 0600);
}
function apple_pending_take(string $key): ?array {
    $file = apple_pending_file($key);
    if (!is_file($file)) return null;
    $data = json_decode((string)file_get_contents($file), true);
    @unlink($file);
    return is_array($data) ? $data : null;
}
