<?php
declare(strict_types=1);
/* Review cases of the trip automation, settled by hand on the settings page: show a thumbnail, add the
 * original to an existing trip (as a reference, at the time of the chosen station) or ignore it.
 * Only captures that are on the review list can be shown or added. */
require_once __DIR__.'/travel-automation-settings.php';

final class TravelReviewError extends RuntimeException {}

/** The open review entry for a OneDrive item id, or null. */
function travel_review_entry(string $privateDirectory,string $itemId):?array {
    if(!preg_match('/^[A-Za-z0-9!._-]{1,128}$/D',$itemId))return null;
    // 1.0: from the small run summary (the state of a large archive is too big to read on every request).
    $summary=travel_summary($privateDirectory);
    return $summary!==null&&in_array($itemId,$summary['reviewOpen']??[],true)?['id'=>$itemId]:null;
}

/** Marks a review entry as settled by hand, under the worker lock so a running job cannot overwrite it. */
function travel_review_settle(string $privateDirectory,string $itemId,array $how):void {
    $lock=fopen($privateDirectory.'/worker.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new TravelReviewError('Die Automatik läuft gerade. Bitte in einer Minute erneut versuchen.');
    try{
        $path=$privateDirectory.'/state.json';$state=json_decode((string)file_get_contents($path),true,256,JSON_THROW_ON_ERROR);
        if(!isset($state['seen'][$itemId]))throw new TravelReviewError('Diese Aufnahme steht nicht mehr zur Prüfung.');
        $state['seen'][$itemId]['review']=false;$state['seen'][$itemId]['manual']=$how+['at'=>gmdate(DATE_ATOM)];
        travel_save($path,$state);travel_summary_save($privateDirectory,$state);
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

/** Ignores every open review case whose best known time lies within the days from..to (inclusive, in the
 * automation's time zone). Cases without any known time are left alone. Returns the number ignored. */
function travel_review_ignore_range(string $privateDirectory,string $from,string $to,string $timezone):int {
    try{$zone=new DateTimeZone($timezone);}catch(Exception){$zone=new DateTimeZone('Europe/Vienna');}
    $start=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$zone);$end=DateTimeImmutable::createFromFormat('!Y-m-d',$to,$zone);
    if(!$start||!$end||$start>$end)throw new TravelReviewError('Bitte einen gültigen Zeitraum wählen (von bis bis).');
    $first=$start->getTimestamp();$last=$end->modify('+1 day')->getTimestamp();
    $lock=fopen($privateDirectory.'/worker.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new TravelReviewError('Die Automatik läuft gerade. Bitte in einer Minute erneut versuchen.');
    try{
        $path=$privateDirectory.'/state.json';$state=json_decode((string)file_get_contents($path),true,256,JSON_THROW_ON_ERROR);$count=0;
        foreach($state['seen']??[] as $id=>$seen){
            if(empty($seen['review'])||!empty($seen['manual']))continue;
            $time=travel_review_time($seen);if($time===null||$time<$first||$time>=$last)continue;
            $state['seen'][$id]['review']=false;$state['seen'][$id]['manual']=['action'=>'ignored','range'=>$from.'..'.$to,'at'=>gmdate(DATE_ATOM)];$count++;
        }
        if($count){travel_save($path,$state);travel_summary_save($privateDirectory,$state);}return $count;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

/** Ignores every open review case (empties the list). Returns the number ignored. */
function travel_review_ignore_all(string $privateDirectory):int {
    $lock=fopen($privateDirectory.'/worker.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new TravelReviewError('Die Automatik läuft gerade. Bitte in einer Minute erneut versuchen.');
    try{
        $path=$privateDirectory.'/state.json';$state=json_decode((string)file_get_contents($path),true,256,JSON_THROW_ON_ERROR);$count=0;
        foreach($state['seen']??[] as $id=>$seen){
            if(empty($seen['review'])||!empty($seen['manual']))continue;
            $state['seen'][$id]['review']=false;$state['seen'][$id]['manual']=['action'=>'ignored','all'=>true,'at'=>gmdate(DATE_ATOM)];$count++;
        }
        if($count){travel_save($path,$state);travel_summary_save($privateDirectory,$state);}return $count;
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

/** GET on Microsoft Graph with the owner's token (read only). */
function travel_review_graph(string $token,string $path,bool $binary=false):array {
    $ch=curl_init('https://graph.microsoft.com/v1.0/'.$path);
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token],CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>$binary,CURLOPT_MAXREDIRS=>3,CURLOPT_TIMEOUT=>20,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS]);
    $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);$type=(string)curl_getinfo($ch,CURLINFO_CONTENT_TYPE);curl_close($ch);
    if($body===false||$status!==200)throw new TravelReviewError('OneDrive hat die Aufnahme nicht geliefert.');
    return [$body,$type];
}

/** Trips the person may add photos to, newest first: [id => title]. */
function travel_review_trips(PDO $db,int $user):array {
    $all=user_is_admin($db,$user);
    $q=$db->prepare('SELECT id,title FROM trips'.($all?'':' WHERE user_id=?').' ORDER BY COALESCE(starts_on,DATE(created_at)) DESC,title');
    $q->execute($all?[]:[$user]);$trips=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$trips[(string)$row['id']]=(string)$row['title'];return $trips;
}

/** Stations of a trip for the choice: [[id,label]]. */
function travel_review_stops(PDO $db,int $user,string $trip):array {
    if(!user_can_edit_trip($db,$user,$trip))throw new TravelReviewError('Keine Berechtigung für diese Reise.');
    $q=$db->prepare('SELECT id,position,name,starts_at FROM trip_stops WHERE trip_id=? ORDER BY position');$q->execute([$trip]);
    return array_map(static fn($s)=>[(string)$s['id'],($s['position']+1).' · '.$s['name'].($s['starts_at']?' ('.date('d.m.Y',strtotime((string)$s['starts_at'])).')':'')],$q->fetchAll(PDO::FETCH_ASSOC));
}

/** Adds the original as a reference to the trip at the chosen station (time of the station).
 * Returns false when the trip already has it (e.g. a second click), so the case can still be settled. */
function travel_review_add(PDO $db,int $user,string $token,string $itemId,string $trip,string $stop):bool {
    if(!user_can_edit_trip($db,$user,$trip))throw new TravelReviewError('Keine Berechtigung für diese Reise.');
    $q=$db->prepare($stop===''?'SELECT id,starts_at,latitude,longitude FROM trip_stops WHERE trip_id=? ORDER BY position LIMIT 1':'SELECT id,starts_at,latitude,longitude FROM trip_stops WHERE trip_id=? AND id=?');
    $q->execute($stop===''?[$trip]:[$trip,$stop]);$station=$q->fetch(PDO::FETCH_ASSOC);
    if(!$station)throw new TravelReviewError('Bitte eine Station der Reise wählen.');
    [$raw]=travel_review_graph($token,'me/drive/items/'.rawurlencode($itemId).'?$select=id,name,file,image,photo,video,webUrl');
    $item=json_decode($raw,true);if(!is_array($item)||($item['id']??null)!==$itemId||!isset($item['file']))throw new TravelReviewError('OneDrive hat die Aufnahme nicht geliefert.');
    $type=isset($item['video'])?'video':'photo';
    $db->beginTransaction();
    try{
        $q=$db->prepare('SELECT 1 FROM media_items WHERE trip_id=? AND onedrive_item_id=?');$q->execute([$trip,$itemId]);
        if($q->fetchColumn()){$db->rollBack();return false;}
        $q=$db->prepare('INSERT INTO media_items(id,trip_id,stop_id,onedrive_item_id,name,media_type,taken_at,latitude,longitude,web_url,capture_source,capture_details) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        // Same columns as the OneDrive sync (sync-trip-media.php), present on every server version.
        $q->execute([uuid(),$trip,$station['id'],$itemId,mb_substr((string)($item['name']??''),0,1024),$type,$station['starts_at'],null,null,$item['webUrl']??null,'manual',
            json_encode(['reason'=>'automation-review','note'=>'Zeit und Station von Hand gewählt'],JSON_UNESCAPED_UNICODE)]);
        $q=$db->prepare('UPDATE trips SET media_count=(SELECT COUNT(*) FROM media_items WHERE trip_id=?) WHERE id=?');$q->execute([$trip,$trip]);
        $db->commit();
    }catch(Throwable $error){if($db->inTransaction())$db->rollBack();throw $error;}
    return true;
}

/** Sends the OneDrive thumbnail of a capture (the caller checked that it may be shown) or answers 404; ends the request.
 * Used by the automation page (review cases, found trips) and by the app (device-sync travel-backfill-thumb). */
function travel_review_send_thumb(PDO $db,array $config,int $owner,string $itemId,bool $large):never {
    require_once __DIR__.'/mail.php';$token=graph_access_token($db,$config,$owner);
    try{if(!$token)throw new TravelReviewError('no_token');[$image,$type]=travel_review_graph($token,'me/drive/items/'.rawurlencode($itemId).'/thumbnails/0/'.($large?'large':'small').'/content',true);}
    catch(TravelReviewError){http_response_code(404);exit;}
    header('Content-Type: '.(preg_match('~^image/[a-z0-9.+-]+$~',$type)?$type:'image/jpeg'));header('Cache-Control: private, max-age=3600');header('X-Content-Type-Options: nosniff');echo $image;exit;
}

/** 1.0: trips of a catch-up period waiting for the person's choice (from the small run summary). */
function travel_choice_list(string $privateDirectory):array {return travel_summary($privateDirectory)['choices']??[];}

/** Whether a OneDrive item belongs to a proposed trip (its preview may be shown). */
function travel_choice_item(string $privateDirectory,string $itemId):bool {
    if(!preg_match('/^[A-Za-z0-9!._-]{1,128}$/D',$itemId))return false;
    foreach(travel_choice_list($privateDirectory) as $trip)if(in_array($itemId,$trip['items'],true))return true;
    return false;
}

/** Settles the shown proposals: chosen ones (with their possibly changed titles) are made on the next run,
 * the others are dropped - their captures are done and never offered again. Returns [made, dropped]. */
function travel_choice_settle(string $privateDirectory,array $shown,array $chosen,array $titles):array {
    $lock=fopen($privateDirectory.'/worker.lock','c');
    if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))throw new TravelReviewError('Die Automatik läuft gerade. Bitte in einer Minute erneut versuchen.');
    try{
        $path=$privateDirectory.'/state.json';$state=json_decode((string)file_get_contents($path),true,256,JSON_THROW_ON_ERROR);
        $made=0;$dropped=0;$at=gmdate(DATE_ATOM);
        foreach(array_unique(array_map('strval',$shown)) as $tripId){
            if(($state['trips'][$tripId]['choice']??null)!=='pending')continue;
            if(in_array($tripId,array_map('strval',$chosen),true)){
                $title=trim(preg_replace('/[\x00-\x1F\x7F]+/u',' ',(string)($titles[$tripId]??''))??'');
                if($title!=='')$state['trips'][$tripId]['title']=mb_substr($title,0,120);
                $state['trips'][$tripId]['choice']='chosen';$state['trips'][$tripId]['choiceAt']=$at;$made++;
            }else{
                $state['trips'][$tripId]['choice']='dropped';$state['trips'][$tripId]['choiceAt']=$at;$dropped++;
                foreach($state['jobs'] as $id=>$job)if(($job['tripId']??null)===$tripId&&($job['status']??'')!=='imported'){$state['jobs'][$id]['status']='imported';$state['jobs'][$id]['dropped']='not-chosen';}
            }
        }
        if($made||$dropped){travel_save($path,$state);travel_summary_save($privateDirectory,$state);}
        return [$made,$dropped];
    }finally{flock($lock,LOCK_UN);fclose($lock);}
}

/** Title of a trip of the person that already covers days of this period (e.g. made on the iPhone or from a folder), or null. */
function travel_choice_existing(PDO $db,int $user,int $first,int $last,string $timezone):?string {
    try{$zone=new DateTimeZone($timezone);}catch(Exception){$zone=new DateTimeZone('Europe/Vienna');}
    $from=(new DateTimeImmutable('@'.$first))->setTimezone($zone)->format('Y-m-d');$until=(new DateTimeImmutable('@'.$last))->setTimezone($zone)->format('Y-m-d');
    $q=$db->prepare('SELECT title FROM trips WHERE user_id=? AND COALESCE(manual_starts_on,starts_on) IS NOT NULL AND COALESCE(manual_starts_on,starts_on)<=? AND COALESCE(manual_ends_on,ends_on,manual_starts_on,starts_on)>=? ORDER BY COALESCE(manual_starts_on,starts_on) LIMIT 1');
    $q->execute([$user,$until,$from]);$title=$q->fetchColumn();return is_string($title)?$title:null;
}
