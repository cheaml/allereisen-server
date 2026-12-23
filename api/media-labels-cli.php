<?php
declare(strict_types=1);
// 1.1: command line for photo labels (never reachable over the web). "PC job"/"face job": the owner's own program, see docs/BILDSUCHE.md.
//   php media-labels-cli.php migrate                         create the tables (needs CREATE rights)
//   php media-labels-cli.php status
//   php media-labels-cli.php export                          PC job: photos (id, trip, cached 800 px preview yes/no, lat, lon, date)
//   php media-labels-cli.php fetch [limit] [seconds]         face job: fetch 800 px previews of photos without a CLIP run (listed in cache/bildsuche-geholt.txt)
//   php media-labels-cli.php aufraeumen                      after the PC download: delete the previews listed there again
//   php media-labels-cli.php import-persons <file.json>      face job: {"<media id>":[["Name",score],...],...}
//   php media-labels-cli.php import-content <file.json>      image model: same format, keywords instead of names
//   php media-labels-cli.php import-values <file.json>       PC job: {"<media id>":{"q":quality,"s":series,"p":{"Name":value}}} for "Fotos mit …"
//   php media-labels-cli.php participants <file.json> [--write]   trip participants missing per trip; writes only with --write
//   php media-labels-cli.php rename-participant <old> <new> [--write]   one name in all trip participant lists (whole name only)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
umask(0077); ini_set('display_errors', '0'); set_time_limit(900);
$config = require __DIR__ . '/config.php';
$db = new PDO($config['db_dsn'], $config['db_user'], $config['db_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
require_once __DIR__ . '/media-labels.php';
$out = static function (array $data): never { echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL; exit; };
$mode = $argv[1] ?? 'status';
if ($mode === 'migrate') {
    // Creates the three tables (IF NOT EXISTS), statement by statement from migration-media-labels.sql.
    $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(__DIR__ . '/migration-media-labels.sql'));
    try { foreach (array_filter(array_map('trim', explode(';', (string)$sql))) as $statement) $db->exec($statement); }
    catch (PDOException $e) { $out(['status' => 'error', 'reason' => 'migration_failed', 'sql_fehler' => (string)$e->getCode(), 'meldung' => substr($e->getMessage(), 0, 200)]); }
    $out(['status' => 'ok', 'tabellen' => $db->query("SHOW TABLES LIKE 'media_label%'")->fetchAll(PDO::FETCH_COLUMN)]);
}
if (!in_array($mode, ['export', 'fetch', 'aufraeumen'], true) && !labels_supported($db)) $out(['status' => 'error', 'reason' => 'migration_media_labels_missing']);
$lockFile = __DIR__ . '/cache/media-labels-' . preg_replace('/[^a-z-]/', '', $mode) . '.lock';
if (!is_dir(dirname($lockFile))) @mkdir(dirname($lockFile), 0750, true);
$lock = fopen($lockFile, 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) $out(['status' => 'busy']);

/** The trip-media pairs a JSON file from the face job talks about, checked against the database. */
$photoTrips = static function (PDO $db, array $ids): array {
    $ids = array_values(array_filter($ids, static fn($id) => is_string($id) && preg_match('/^[A-Za-z0-9-]{1,36}$/D', $id)));
    $map = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $q = $db->prepare('SELECT id,trip_id FROM media_items WHERE id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')');
        $q->execute($chunk);
        foreach ($q->fetchAll() as $row) $map[(string)$row['id']] = (string)$row['trip_id'];
    }
    return $map;
};
$readJson = static function (string $file): array {
    if (!is_file($file)) throw new RuntimeException('file_missing');
    $data = json_decode((string)file_get_contents($file), true, 16, JSON_THROW_ON_ERROR);
    return is_array($data) ? $data : [];
};

try {
    if ($mode === 'status') {
        $row = $db->query("SELECT (SELECT COUNT(*) FROM media_items WHERE media_type='photo') AS fotos,
            (SELECT COUNT(*) FROM media_label_runs WHERE job='clip') AS inhalt_angesehen,
            (SELECT COUNT(*) FROM media_label_runs WHERE job='gesicht') AS gesicht_angesehen,
            (SELECT COUNT(*) FROM media_labels WHERE kind='inhalt') AS stichwoerter,
            (SELECT COUNT(*) FROM media_labels WHERE kind='person') AS personen")->fetch();
        $out(['status' => 'ok'] + array_map('intval', $row));
    }
    if ($mode === 'export') {
        $rows = $db->query("SELECT m.id,m.trip_id,m.taken_at,m.latitude,m.longitude FROM media_items m WHERE m.media_type='photo' ORDER BY m.trip_id,m.taken_at")->fetchAll();
        $list = [];
        foreach ($rows as $r) $list[] = [$r['id'], $r['trip_id'], is_file(__DIR__ . '/cache/thumbs/' . $r['id'] . '-large.jpg') ? 1 : 0,
            $r['latitude'] === null ? null : round((float)$r['latitude'], 4), $r['longitude'] === null ? null : round((float)$r['longitude'], 4),
            $r['taken_at'] === null ? null : substr((string)$r['taken_at'], 0, 10)];
        $out(['status' => 'ok', 'fotos' => $list]);
    }
    if ($mode === 'aufraeumen') {
        // Only previews this job fetched itself; the app's own preview cache stays as it is.
        $listFile = __DIR__ . '/cache/bildsuche-geholt.txt'; $deleted = 0;
        foreach (is_file($listFile) ? file($listFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [] as $id) {
            if (!preg_match('/^[0-9a-f-]{36}$/iD', $id)) continue;
            $path = __DIR__ . '/cache/thumbs/' . $id . '-large.jpg';
            if (is_file($path) && @unlink($path)) $deleted++;
        }
        @unlink($listFile);
        $out(['status' => 'ok', 'geloescht' => $deleted]);
    }
    if ($mode === 'fetch') {
        $limit = max(1, min(5000, (int)($argv[2] ?? 500))); $until = microtime(true) + (int)($argv[3] ?? 600);
        // Photos the PC has already processed (CLIP run stored) are skipped, so cleaned-up previews are not fetched again.
        $done = labels_supported($db) ? " AND NOT EXISTS (SELECT 1 FROM media_label_runs r WHERE r.media_id=m.id AND r.job='clip')" : '';
        $q = $db->query("SELECT m.id,m.onedrive_item_id,m.source_provider,t.user_id FROM media_items m JOIN trips t ON t.id=m.trip_id WHERE m.media_type='photo'$done ORDER BY m.taken_at DESC");
        $fetched = 0; $failed = 0; $missing = 0; $list = fopen(__DIR__ . '/cache/bildsuche-geholt.txt', 'a');
        foreach ($q->fetchAll() as $item) {
            if (is_file(__DIR__ . '/cache/thumbs/' . $item['id'] . '-large.jpg')) continue;
            $missing++;
            if ($fetched + $failed >= $limit || microtime(true) > $until) continue;
            if (labels_large_image($db, $config, $item)) { $fetched++; fwrite($list, $item['id'] . "\n"); } else $failed++;
        }
        fclose($list);
        $out(['status' => 'ok', 'geholt' => $fetched, 'fehlgeschlagen' => $failed, 'noch_offen' => $missing - $fetched]);
    }
    if ($mode === 'import-persons' || $mode === 'import-content') {
        [$kind, $source] = $mode === 'import-persons' ? ['person', 'gesicht'] : ['inhalt', 'clip'];
        $data = $readJson((string)($argv[2] ?? ''));
        $trips = $photoTrips($db, array_keys($data));
        $photos = 0; $names = 0;
        foreach ($data as $mediaId => $found) {
            if (!isset($trips[$mediaId]) || !is_array($found)) continue;
            $labels = [];
            foreach ($found as $entry) if (is_array($entry) && is_string($entry[0] ?? null)) $labels[] = [$entry[0], isset($entry[1]) ? (int)$entry[1] : null];
            $names += labels_store($db, (string)$mediaId, $trips[$mediaId], $kind, $source, $labels, $source);
            $photos++;
        }
        $out(['status' => 'ok', 'fotos' => $photos, 'namen' => $names, 'unbekannte_fotos' => count($data) - count($trips)]);
    }
    if ($mode === 'rename-participant') {
        $old = labels_clean((string)($argv[2] ?? '')); $new = labels_clean((string)($argv[3] ?? '')); $write = in_array('--write', $argv, true);
        if ($old === '' || $new === '') $out(['status' => 'error', 'reason' => 'names_missing']);
        $pattern = '/(^|[,;&]\s*|\bund\s+)' . preg_quote($old, '/') . '(?=\s*(?:[,;&]|\bund\b|$))/u';
        $update = $db->prepare('UPDATE trips SET participants=? WHERE id=?'); $changes = [];
        foreach ($db->query("SELECT id,title,participants FROM trips WHERE participants LIKE " . $db->quote('%' . $old . '%'))->fetchAll() as $trip) {
            $current = (string)$trip['participants'];
            $have = array_map(static fn($n) => mb_strtolower(trim($n)), preg_split('/\s*(?:,|;|\bund\b|&)\s*/u', $current) ?: []);
            $next = preg_replace($pattern, '$1' . $new, $current);
            if (in_array(mb_strtolower($new), $have, true)) $next = preg_replace('/(^|\s*[,;&]\s*)' . preg_quote($old, '/') . '(?=\s*(?:[,;&]|$))/u', '', $current); // already listed: drop the old name
            $next = trim((string)$next, " ,;");
            if ($next === $current) continue;
            $changes[] = ['reise' => $trip['title'], 'bisher' => $current, 'neu' => $next];
            if ($write) $update->execute([$next, $trip['id']]);
        }
        $out(['status' => 'ok', 'geschrieben' => $write, 'aenderungen' => $changes]);
    }
    if ($mode === 'import-values') {
        // Quality (kind wert, label Bild), series (kind serie) and per-person values (score of the person label).
        $data = $readJson((string)($argv[2] ?? ''));
        $trips = $photoTrips($db, array_keys($data));
        $person = $db->prepare("UPDATE media_labels SET score=? WHERE media_id=? AND kind='person' AND label=?");
        $photos = 0; $people = 0;
        foreach ($data as $mediaId => $v) {
            if (!isset($trips[$mediaId]) || !is_array($v)) continue;
            labels_store($db, (string)$mediaId, $trips[$mediaId], 'wert', 'wert', [['Bild', (int)($v['q'] ?? 500)]], 'wert');
            labels_store($db, (string)$mediaId, $trips[$mediaId], 'serie', 'wert', is_string($v['s'] ?? null) ? [[$v['s'], null]] : [], 'serie');
            foreach (is_array($v['p'] ?? null) ? $v['p'] : [] as $name => $value) { $person->execute([max(0, min(1000, (int)$value)), (string)$mediaId, labels_clean((string)$name)]); $people += $person->rowCount(); }
            $photos++;
        }
        $out(['status' => 'ok', 'fotos' => $photos, 'personenwerte' => $people]);
    }
    if ($mode === 'participants') {
        // {"<trip id>":["Name",...]}: names the face job found often enough on that trip.
        $data = $readJson((string)($argv[2] ?? '')); $write = in_array('--write', $argv, true);
        $changes = [];
        $read = $db->prepare('SELECT title,participants FROM trips WHERE id=?');
        $update = $db->prepare('UPDATE trips SET participants=? WHERE id=?');
        foreach ($data as $tripId => $names) {
            if (!is_string($tripId) || !is_array($names)) continue;
            $read->execute([$tripId]); $trip = $read->fetch();
            if (!$trip) continue;
            $current = trim((string)$trip['participants']);
            $have = array_map(static fn($n) => mb_strtolower(trim($n)), preg_split('/\s*(?:,|;|\bund\b|&)\s*/u', $current) ?: []);
            $add = array_values(array_filter(array_map('labels_clean', array_filter($names, 'is_string')), static fn($n) => $n !== '' && !in_array(mb_strtolower($n), $have, true)));
            if (!$add) continue;
            $new = $current === '' ? implode(', ', $add) : $current . ', ' . implode(', ', $add);
            $changes[] = ['reise' => $trip['title'], 'bisher' => $current, 'neu' => $new];
            if ($write) $update->execute([$new, $tripId]);
        }
        $out(['status' => 'ok', 'geschrieben' => $write, 'aenderungen' => $changes]);
    }
    $out(['status' => 'error', 'reason' => 'unknown_mode']);
} catch (Throwable $e) {
    $out(['status' => 'error', 'reason' => preg_match('/^[a-z_0-9]+$/D', $e->getMessage()) ? $e->getMessage() : 'media_labels_failed']);
}
