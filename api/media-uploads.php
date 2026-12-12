<?php
declare(strict_types=1);
// 0.8: photo store for trips from the iPhone's photos (Fotoalbum / recording) on servers without OneDrive.
// The iPhone app uploads per photo a web copy (JPEG, long edge about 2000 px) and a small preview; of a video only
// the preview (the video stays on the device). Originals never leave the device / iCloud.
// Switched on per server in config.php:
//   'upload_storage'  => '/home/USER/reise-media/SITE'   (outside the web root, writable for PHP)
//   'upload_quota_mb' => 5120                             (limit for the whole server, default 5 GB)
// Media of such trips have source_provider 'upload' (trip and media), source_item_id = the app's asset id.
// Files: STORAGE/<trip id>/<media id>-web.jpg and -thumb.jpg; table media_uploads (migration-media-uploads.sql).

const UPLOAD_KINDS = ['web' => 8 * 1024 * 1024, 'thumb' => 1024 * 1024]; // largest accepted file per kind
const UPLOAD_MAX_EDGE = 4096;

/** The validated settings, or null when uploads are off on this server. */
function upload_settings(array $config): ?array {
    $directory = $config['upload_storage'] ?? null;
    if (!is_string($directory) || $directory === '' || !is_dir($directory) || !is_writable($directory)) return null;
    $real = realpath($directory);
    $web = realpath(dirname(__DIR__));
    if ($real === false || ($web !== false && str_starts_with($real . DIRECTORY_SEPARATOR, $web . DIRECTORY_SEPARATOR))) return null; // never inside the web root
    $quota = (int)($config['upload_quota_mb'] ?? 5120);
    return ['directory' => $real, 'quota' => max(1, $quota) * 1024 * 1024];
}
function upload_uuid(string $value): string {
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $value)) throw new RuntimeException('Ungültige ID.', 422);
    return strtolower($value);
}
function upload_path(array $settings, string $trip, string $media, string $kind): string {
    if (!isset(UPLOAD_KINDS[$kind])) throw new RuntimeException('Ungültige Dateiart.', 422);
    return $settings['directory'] . '/' . upload_uuid($trip) . '/' . upload_uuid($media) . '-' . $kind . '.jpg';
}
function upload_used(PDO $db): int { return (int)$db->query('SELECT COALESCE(SUM(bytes),0) FROM media_uploads')->fetchColumn(); }
function upload_usage(PDO $db, array $settings): array {
    return ['usedBytes' => upload_used($db), 'quotaBytes' => $settings['quota']];
}

/** Stores one file of a medium of an own upload trip. Returns the usage after storing. */
function upload_store(PDO $db, array $settings, int $owner, string $trip, string $media, string $kind, string $body): array {
    $trip = upload_uuid($trip); $media = upload_uuid($media);
    if (!isset(UPLOAD_KINDS[$kind])) throw new RuntimeException('Ungültige Dateiart.', 422);
    $q = $db->prepare("SELECT m.media_type FROM media_items m JOIN trips t ON t.id=m.trip_id WHERE m.id=? AND m.trip_id=? AND t.user_id=? AND t.source_provider='upload' AND m.source_provider='upload'");
    $q->execute([$media, $trip, $owner]);
    $type = $q->fetchColumn();
    if ($type === false) throw new RuntimeException('Dieses Medium gehört zu keiner eigenen Fotoalbum-Reise auf der Website.', 404);
    if ($type === 'video' && $kind === 'web') throw new RuntimeException('Von Videos wird nur das Vorschaubild übertragen.', 422);
    $length = strlen($body);
    if ($length === 0 || $length > UPLOAD_KINDS[$kind]) throw new RuntimeException('Die Datei ist leer oder zu groß.', 413);
    $info = @getimagesizefromstring($body);
    if (!str_starts_with($body, "\xFF\xD8") || !is_array($info) || $info[2] !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1 || max($info[0], $info[1]) > UPLOAD_MAX_EDGE) {
        throw new RuntimeException('Nur JPEG-Bilder bis ' . UPLOAD_MAX_EDGE . ' Pixel werden angenommen.', 415);
    }
    $hash = hash('sha256', $body);
    $q = $db->prepare('SELECT bytes,sha256 FROM media_uploads WHERE media_id=? AND kind=?'); $q->execute([$media, $kind]);
    $previous = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    $path = upload_path($settings, $trip, $media, $kind);
    if ($previous && hash_equals((string)$previous['sha256'], $hash) && is_file($path)) return upload_usage($db, $settings); // already there
    if (upload_used($db) - (int)($previous['bytes'] ?? 0) + $length > $settings['quota']) {
        throw new RuntimeException('Der Fotospeicher dieser Website ist voll (' . round($settings['quota'] / 1073741824, 1) . ' GB). Bitte alte Reisen entfernen oder den Betreiber fragen.', 507);
    }
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('Der Fotospeicher ist nicht beschreibbar.', 500);
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.part';
    if (file_put_contents($temporary, $body, LOCK_EX) !== $length || !rename($temporary, $path)) { @unlink($temporary); throw new RuntimeException('Die Datei konnte nicht gespeichert werden.', 500); }
    @chmod($path, 0640);
    $q = $db->prepare($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? 'INSERT OR REPLACE INTO media_uploads(media_id,kind,trip_id,user_id,bytes,sha256) VALUES(?,?,?,?,?,?)'
        : 'INSERT INTO media_uploads(media_id,kind,trip_id,user_id,bytes,sha256) VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE trip_id=VALUES(trip_id),user_id=VALUES(user_id),bytes=VALUES(bytes),sha256=VALUES(sha256),created_at=CURRENT_TIMESTAMP');
    $q->execute([$media, $kind, $trip, $owner, $length, $hash]);
    return upload_usage($db, $settings);
}

/** What the app still has to upload for a trip: web copy for photos, preview for every medium. */
function upload_missing(PDO $db, array $settings, int $owner, string $trip): array {
    $trip = upload_uuid($trip);
    $q = $db->prepare("SELECT 1 FROM trips WHERE id=? AND user_id=? AND source_provider='upload'"); $q->execute([$trip, $owner]);
    if (!$q->fetchColumn()) throw new RuntimeException('Keine eigene Fotoalbum-Reise auf der Website.', 404);
    $q = $db->prepare('SELECT id,media_type,source_item_id FROM media_items WHERE trip_id=? ORDER BY taken_at,id'); $q->execute([$trip]);
    $have = [];
    $s = $db->prepare('SELECT media_id,kind FROM media_uploads WHERE trip_id=?'); $s->execute([$trip]);
    foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $row) $have[$row['media_id'] . '/' . $row['kind']] = true;
    $missing = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $kinds = $m['media_type'] === 'video' ? ['thumb'] : ['thumb', 'web'];
        $need = array_values(array_filter($kinds, static fn($k) => empty($have[$m['id'] . '/' . $k]) || !is_file(upload_path($settings, $trip, (string)$m['id'], $k))));
        if ($need) $missing[] = ['media' => $m['id'], 'originalReference' => $m['source_item_id'], 'kinds' => $need];
    }
    return ['trip' => $trip, 'missing' => $missing] + upload_usage($db, $settings);
}

/** Removes files and rows of media that no longer exist (after an update, media removal or trip deletion). */
function upload_cleanup(PDO $db, ?array $settings, string $trip): int {
    if ($settings === null) return 0;
    try { $trip = upload_uuid($trip); } catch (RuntimeException) { return 0; }
    $q = $db->prepare('SELECT u.media_id,u.kind FROM media_uploads u LEFT JOIN media_items m ON m.id=u.media_id AND m.trip_id=u.trip_id WHERE u.trip_id=? AND m.id IS NULL');
    $q->execute([$trip]);
    $removed = 0;
    $delete = $db->prepare('DELETE FROM media_uploads WHERE media_id=? AND kind=? AND trip_id=?');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $path = upload_path($settings, $trip, (string)$row['media_id'], (string)$row['kind']);
        if (is_file($path)) @unlink($path);
        $delete->execute([$row['media_id'], $row['kind'], $trip]);
        $removed++;
    }
    $directory = $settings['directory'] . '/' . $trip;
    if (is_dir($directory) && !(glob($directory . '/*') ?: [])) @rmdir($directory);
    return $removed;
}

/** Delivers the stored image of a medium (preview for 'small', otherwise the web copy, else the preview). */
function upload_serve(array $settings, array $item, string $size): never {
    $trip = (string)($item['trip_id'] ?? '');
    $candidates = $size === 'small' ? ['thumb', 'web'] : ['web', 'thumb'];
    foreach ($candidates as $kind) {
        $path = upload_path($settings, $trip, (string)$item['id'], $kind);
        if (is_file($path)) {
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=31536000, immutable');
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }
    }
    http_response_code(404);
    exit;
}
