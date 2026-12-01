<?php
declare(strict_types=1);

function manual_route_point(mixed $point): array {
    if (!is_array($point) || !array_is_list($point) || count($point)!==2) throw new InvalidArgumentException('Ungültige Routenposition.');
    foreach ($point as $n) if ((!is_int($n) && !is_float($n)) || !is_finite((float)$n)) throw new InvalidArgumentException('Ungültige Routenposition.');
    if (abs($point[0])>90 || abs($point[1])>180) throw new InvalidArgumentException('Ungültige Routenposition.');
    return [round((float)$point[0],7),round((float)$point[1],7)];
}
function manual_route_validate(array $input): array {
    $from=manual_route_point($input['from']??null);$to=manual_route_point($input['to']??null);
    if ($from===$to) throw new InvalidArgumentException('Start und Ziel müssen verschieden sein.');
    if (!array_key_exists('points',$input)) throw new InvalidArgumentException('Strecke fehlt.');
    $points=$input['points'];
    if ($points!==null) {
        if (!is_array($points)||!array_is_list($points)||count($points)<2||count($points)>200) throw new InvalidArgumentException('Ungültige Anzahl von Zwischenpunkten.');
        $points=array_map('manual_route_point',$points);
        if ($points[0]!==$from || $points[count($points)-1]!==$to) throw new InvalidArgumentException('Start und Ziel müssen an den Stationen bleiben.');
    }
    return [$from,$to,$points];
}
function handle_manual_routes(PDO $db, int $userId, array $input): never {
    $post=$_SERVER['REQUEST_METHOD']==='POST';
    if (!$post && $_SERVER['REQUEST_METHOD']!=='GET') json(['error'=>'Methode nicht erlaubt'],405);
    $trip=(string)($post?($input['trip']??''):($_GET['trip']??''));
    require_trip_access($db,$userId,$trip);
    if ($post) {
        require_trip_editor($db,$trip);
        // JSON writes require the application's own origin; never accept form posts.
        $expected=rtrim((string)($GLOBALS['config']['app_url']??''),'/');
        $origin=$_SERVER['HTTP_ORIGIN']??'';
        if ($origin!=='' && $origin!==$expected) json(['error'=>'Ungültiger Ursprung'],403);
        if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE']??''),'application/json')) json(['error'=>'JSON-Anfrage erforderlich'],415);
        try { [$from,$to,$points]=manual_route_validate($input); }
        catch (InvalidArgumentException $e) { json(['error'=>$e->getMessage()],422); }
        $q=$db->prepare('SELECT COUNT(*) FROM trip_stops WHERE trip_id=? AND ((latitude=? AND longitude=?) OR (latitude=? AND longitude=?))');
        $q->execute([$trip,$from[0],$from[1],$to[0],$to[1]]);
        if ((int)$q->fetchColumn()<2) json(['error'=>'Stationspositionen haben sich geändert. Bitte die Karte neu laden.'],409);
    }
    if (!$post) {
        $q=$db->prepare('SELECT payload FROM trip_manual_routes WHERE trip_id=?');$q->execute([$trip]);
        json(['routes'=>array_map(static fn($row)=>json_decode($row['payload'],true),$q->fetchAll())]);
    }
    $key=manual_route_key($from,$to);
    $q=$db->prepare('SELECT payload FROM trip_manual_routes WHERE trip_id=? AND route_key=?');$q->execute([$trip,$key]);
    $old=$q->fetchColumn();$old=$old===false?null:json_decode((string)$old,true);
    // 0.6.6: the map found this route at its stations' former positions (a station moved a little): take it over
    // under the current positions and remove the old entry.
    $previousKey=null;
    if ($old===null && is_array($input['previous']??null)) {
        try { $previousKey=manual_route_key(manual_route_point($input['previous']['from']??null),manual_route_point($input['previous']['to']??null)); }
        catch (InvalidArgumentException $e) { json(['error'=>$e->getMessage()],422); }
        $q->execute([$trip,$previousKey]);$found=$q->fetchColumn();
        if ($found!==false) $old=manual_route_snap(json_decode((string)$found,true),$from,$to); else $previousKey=null;
    }
    if ($previousKey!==null && $previousKey!==$key) { $d=$db->prepare('DELETE FROM trip_manual_routes WHERE trip_id=? AND route_key=?');$d->execute([$trip,$previousKey]); }
    $payload=manual_route_payload($from,$to,$points,is_array($old)?$old:null,($input['recorded']??false)===true);
    if ($payload===null) {
        $q=$db->prepare('DELETE FROM trip_manual_routes WHERE trip_id=? AND route_key=?');$q->execute([$trip,$key]);
    } else {
        $q=$db->prepare('INSERT INTO trip_manual_routes (trip_id,route_key,payload) VALUES(?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload)');
        $q->execute([$trip,$key,json_encode($payload,JSON_THROW_ON_ERROR)]);
    }
    // The route now shown: the recording when "Automatische Strecke" restored it, null = calculated automatically.
    json(['ok'=>true,'points'=>$payload['points']??null]);
}
function manual_route_key(array $from, array $to): string {
    return hash('sha256',json_encode([$from,$to],JSON_PRESERVE_ZERO_FRACTION));
}
/** 0.6.6: the same route with its ends at new station positions (points and recorded original). */
function manual_route_snap(array $payload, array $from, array $to): array {
    $payload['from']=$from;$payload['to']=$to;
    foreach (['points','recorded'] as $field) if (is_array($payload[$field]??null) && count($payload[$field])>=2) {
        $payload[$field][0]=$from;$payload[$field][count($payload[$field])-1]=$to;
    }
    return $payload;
}
/**
 * 0.6.6: a station was moved from $old to $new: its saved routes (way and recorded original) move along, so
 * they stay attached to the station instead of falling back to a straight line.
 */
function manual_routes_follow_stop(PDO $db, string $trip, array $old, array $new): int {
    $old=manual_route_point($old);$new=manual_route_point($new);
    if ($old===$new) return 0;
    $q=$db->prepare('SELECT route_key,payload FROM trip_manual_routes WHERE trip_id=?');$q->execute([$trip]);
    $moved=0;
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $p=json_decode((string)$row['payload'],true);
        if (!is_array($p) || !is_array($p['from']??null) || !is_array($p['to']??null)) continue;
        try { $pf=manual_route_point($p['from']);$pt=manual_route_point($p['to']); } catch (InvalidArgumentException) { continue; }
        $from=$pf===$old?$new:$pf;$to=$pt===$old?$new:$pt;
        if ($from===$pf && $to===$pt) continue;
        if ($from===$to) continue;
        $key=manual_route_key($from,$to);
        $d=$db->prepare('DELETE FROM trip_manual_routes WHERE trip_id=? AND route_key IN (?,?)');$d->execute([$trip,$row['route_key'],$key]);
        $i=$db->prepare('INSERT INTO trip_manual_routes (trip_id,route_key,payload) VALUES(?,?,?)');
        $i->execute([$trip,$key,json_encode(manual_route_snap($p,$from,$to),JSON_THROW_ON_ERROR)]);
        $moved++;
    }
    return $moved;
}
/**
 * 0.6.4: a way taken from the trip recording keeps its original in "recorded". Changing it keeps that copy;
 * "Automatische Strecke" (points null) goes back to the recording instead of the straight/automatic line.
 * Recorded ways saved before 0.6.4 have no copy; one with at least 30 points was not drawn by hand, so it is kept
 * as the original the first time it is changed.
 */
function manual_route_payload(array $from, array $to, ?array $points, ?array $old, bool $recorded): ?array {
    $original=null;
    if (is_array($old['recorded']??null)) $original=array_map('manual_route_point',$old['recorded']);
    elseif (is_array($old['points']??null) && count($old['points'])>=30) $original=array_map('manual_route_point',$old['points']);
    if ($recorded && $points!==null) $original=$points;
    if ($original!==null && ($original[0]!==$from || $original[count($original)-1]!==$to)) $original=null;
    if ($points===null) $points=$original;
    if ($points===null) return null;
    return ['from'=>$from,'to'=>$to,'points'=>$points]+($original!==null?['recorded'=>$original]:[]);
}
