<?php
declare(strict_types=1);
// 1.1 (19.12.2026): searchable labels on photos (table media_labels, migration-media-labels.sql).
// Both kinds are made by a program on the owner's own PC (not part of this repository, formats: docs/BILDSUCHE.md) and sent with media-labels-cli.php; no photo goes to
// an outside service for this:
// - 'inhalt': what is on a photo (image model CLIP on the PC, place names from the photo's GPS position).
// - 'person': who is on a photo (face recognition on the PC). Face features stay on that PC; the server only learns
//   the name per photo.
// The trip list adds all labels of a trip as search_text, which trip-search.js already searches.

function labels_supported(PDO $db): bool {
    static $known = null;
    if ($known !== null) return $known;
    try { $db->query('SELECT 1 FROM media_labels LIMIT 0'); return $known = true; } catch (Throwable) { return $known = false; }
}

/** Field for the trip list: all labels of the trip, separated by spaces (empty when the table is missing). */
function labels_trip_search_field(PDO $db): string {
    if (!labels_supported($db)) return '';
    try { $db->exec('SET SESSION group_concat_max_len=65535'); } catch (Throwable) {}
    return ",(SELECT GROUP_CONCAT(DISTINCT l.label ORDER BY l.label SEPARATOR ' ') FROM media_labels l WHERE l.trip_id=t.id AND l.kind IN ('inhalt','person')) AS search_text";
}

/** Cleans one label: letters, digits, spaces and a few signs, at most 80 characters, first letter upper case. */
function labels_clean(string $label): string {
    $label = trim(preg_replace('/\s+/u', ' ', preg_replace('/[^\p{L}\p{N} \-\'’.&]/u', '', $label) ?? '') ?? '');
    if ($label === '' || mb_strlen($label) < 2) return '';
    return mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1, 79);
}

/** Replaces the labels of one source on a photo. $labels: list of [label, score|null]. */
function labels_store(PDO $db, string $mediaId, string $tripId, string $kind, string $source, array $labels, string $job): int {
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM media_labels WHERE media_id=? AND kind=? AND source=?')->execute([$mediaId, $kind, $source]);
        $insert = $db->prepare('INSERT IGNORE INTO media_labels (media_id,trip_id,kind,label,source,score) VALUES (?,?,?,?,?,?)');
        $stored = 0;
        foreach ($labels as [$label, $score]) {
            $label = labels_clean((string)$label);
            if ($label === '') continue;
            $insert->execute([$mediaId, $tripId, $kind, $label, $source, $score === null ? null : max(0, min(1000, (int)$score))]);
            $stored += $insert->rowCount();
        }
        $db->prepare('REPLACE INTO media_label_runs (media_id,job,status) VALUES (?,?,?)')->execute([$mediaId, $job, $stored ? 'ok' : 'leer']);
        $db->commit();
        return $stored;
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

/** The 800 px preview of a OneDrive photo for the PC job: from the server cache, otherwise fetched into the cache only until
 *  the PC has downloaded it (media-labels-cli.php aufraeumen deletes it again). media_items is not changed. */
function labels_large_image(PDO $db, array $config, array $item): ?string {
    $path = __DIR__ . '/cache/thumbs/' . preg_replace('/[^a-zA-Z0-9-]/', '', (string)$item['id']) . '-large.jpg';
    if (is_file($path)) return $path;
    if (($item['source_provider'] ?? '') !== 'onedrive') return null;
    require_once __DIR__ . '/mail.php';
    require_once __DIR__ . '/onedrive-items.php';
    static $tokens = [];
    $owner = (int)$item['user_id'];
    $tokens[$owner] ??= graph_access_token($db, $config, $owner);
    if (!$tokens[$owner]) return null;
    $ch = curl_init(onedrive_item_url((string)$item['onedrive_item_id']) . '/thumbnails/0/large/content');
    curl_setopt_array($ch, [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tokens[$owner]], CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30]);
    $image = curl_exec($ch); $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($status !== 200 || !is_string($image) || $image === '') return null;
    $directory = dirname($path);
    if (!is_dir($directory)) { @mkdir($directory, 0750, true); @file_put_contents(dirname($directory) . '/.htaccess', "Require all denied\nOptions -Indexes\n"); }
    if (@file_put_contents($path, $image, LOCK_EX) === false) return null;
    return $path;
}
