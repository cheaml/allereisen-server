<?php
declare(strict_types=1);
// 1.1 "Fotos mit …": the nicest photos on which ALL chosen persons were recognised, across every trip the user may read.
// GET api.php?action=photos-with&names=Anna,Ben[&from=2010&to=2015][&trip=<id>][&q=Meer][&n=40]
// Ranking: 40 % picture quality (kind wert) + 60 % mean person value (score of the person labels); one photo per
// series of near-identical shots (kind serie), at most 3 per trip (unless one trip is chosen), sorted by date.
// Values come from the owner's PC program (media-labels-cli.php import-values, docs/BILDSUCHE.md); without them every photo counts the same.
require_once __DIR__ . '/media-labels.php';
require_once __DIR__ . '/trip-access.php';

function photos_with(PDO $db, int $userId): never {
    if (!labels_supported($db)) json(['names' => [], 'photos' => [], 'candidates' => 0]);
    $names = array_values(array_unique(array_filter(array_map('labels_clean', explode(',', (string)($_GET['names'] ?? ''))))));
    $from = preg_match('/^\d{4}$/', (string)($_GET['from'] ?? '')) ? (int)$_GET['from'] : null;
    $to = preg_match('/^\d{4}$/', (string)($_GET['to'] ?? '')) ? (int)$_GET['to'] : null;
    $trip = preg_match('/^[a-f0-9-]{36}$/i', (string)($_GET['trip'] ?? '')) ? (string)$_GET['trip'] : null;
    $query = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 40);
    $limit = max(1, min(120, (int)($_GET['n'] ?? 40)));

    // Trips this user may read among those with recognised persons (same check as every trip page).
    $readable = [];
    foreach ($db->query("SELECT DISTINCT l.trip_id, t.title FROM media_labels l JOIN trips t ON t.id=l.trip_id WHERE l.kind='person'")->fetchAll() as $row)
        if (trip_can_read($db, $userId, (string)$row['trip_id'])) $readable[(string)$row['trip_id']] = (string)$row['title'];
    if (!$readable) json(['names' => [], 'photos' => [], 'candidates' => 0, 'trips' => []]);
    $in = implode(',', array_fill(0, count($readable), '?'));
    $tripIds = array_keys($readable);

    $known = $db->prepare("SELECT label, COUNT(DISTINCT media_id) AS photos FROM media_labels WHERE kind='person' AND trip_id IN ($in) GROUP BY label ORDER BY label");
    $known->execute($tripIds);
    $available = array_map(static fn($r) => ['name' => (string)$r['label'], 'photos' => (int)$r['photos']], $known->fetchAll());
    $years = $db->prepare("SELECT MIN(YEAR(m.taken_at)) AS a, MAX(YEAR(m.taken_at)) AS b FROM media_items m WHERE m.trip_id IN ($in) AND m.media_type='photo'");
    $years->execute($tripIds); $span = $years->fetch() ?: ['a' => null, 'b' => null];
    $base = ['names' => $available, 'trips' => array_map(static fn($id, $t) => ['id' => $id, 'title' => $t], $tripIds, $readable), 'years' => [$span['a'] === null ? null : (int)$span['a'], $span['b'] === null ? null : (int)$span['b']]];
    if (!$names) json($base + ['photos' => [], 'candidates' => 0]);

    // Photos with every chosen person.
    $where = ["p.kind='person'", "p.label IN (" . implode(',', array_fill(0, count($names), '?')) . ")", "p.trip_id IN ($in)", "m.media_type='photo'"];
    $params = array_merge($names, $tripIds);
    if ($trip !== null) { $where[] = 'p.trip_id=?'; $params[] = $trip; }
    // Photos without capture time count with their trip date (manual or synced start), so they sort and filter by year too.
    $when = "COALESCE(m.taken_at, t.manual_starts_on, t.starts_on)";
    if ($from !== null) { $where[] = "$when>=?"; $params[] = sprintf('%04d-01-01', $from); }
    if ($to !== null) { $where[] = "$when<?"; $params[] = sprintf('%04d-01-01', $to + 1); }
    if ($query !== '') { $where[] = "EXISTS(SELECT 1 FROM media_labels c WHERE c.media_id=p.media_id AND c.kind='inhalt' AND c.label LIKE ?)"; $params[] = addcslashes($query, '%_\\') . '%'; }
    $sql = "SELECT p.media_id, p.trip_id, m.stop_id, m.taken_at, $when AS sort_at, AVG(COALESCE(p.score,500)) AS people,
              (SELECT w.score FROM media_labels w WHERE w.media_id=p.media_id AND w.kind='wert' LIMIT 1) AS quality,
              (SELECT s.label FROM media_labels s WHERE s.media_id=p.media_id AND s.kind='serie' LIMIT 1) AS series
            FROM media_labels p JOIN media_items m ON m.id=p.media_id JOIN trips t ON t.id=p.trip_id
            WHERE " . implode(' AND ', $where) . "
            GROUP BY p.media_id, p.trip_id, m.stop_id, m.taken_at, sort_at HAVING COUNT(DISTINCT p.label)=?";
    $params[] = count($names);
    $q = $db->prepare($sql); $q->execute($params); $rows = $q->fetchAll();
    foreach ($rows as &$r) $r['rank'] = 0.4 * (float)($r['quality'] ?? 500) + 0.6 * (float)$r['people'];
    unset($r);
    usort($rows, static fn($a, $b) => $b['rank'] <=> $a['rank']);

    $perTrip = $trip !== null ? $limit : 3; $chosen = []; $series = []; $count = [];
    foreach ($rows as $r) {
        if (count($chosen) >= $limit) break;
        if ($r['series'] !== null && isset($series[$r['series']])) continue;
        if (($count[$r['trip_id']] ?? 0) >= $perTrip) continue;
        $chosen[] = $r; $count[$r['trip_id']] = ($count[$r['trip_id']] ?? 0) + 1;
        if ($r['series'] !== null) $series[$r['series']] = true;
    }
    usort($chosen, static fn($a, $b) => [$a['sort_at'] === null, (string)$a['sort_at']] <=> [$b['sort_at'] === null, (string)$b['sort_at']]);
    json($base + ['candidates' => count($rows), 'photos' => array_map(static fn($r) => [
        'id' => (string)$r['media_id'], 'trip' => (string)$r['trip_id'], 'title' => $readable[(string)$r['trip_id']] ?? '',
        'stop' => $r['stop_id'] === null ? null : (string)$r['stop_id'], 'taken_at' => $r['taken_at'], 'day' => $r['sort_at'] === null ? null : substr((string)$r['sort_at'], 0, 10),
    ], $chosen)]);
}
