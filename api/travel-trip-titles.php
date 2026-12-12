<?php
declare(strict_types=1);
require_once __DIR__.'/travel-automation-plan.php';

/**
 * 1.0.1: trips of the travel automation are first named after the nearest city of the small offline place list
 * (e.g. "Neunkirchen 2025" for photos on the Schneeberg). Once their stations carry names from the online place search,
 * a trip that still has its automatic title gets the place of most of its photos instead ("Schneeberg 2025").
 * A title changed by the person (on the website, in the app or in the proposal list) is never touched.
 */
const TRAVEL_DATED_STATION='/^(?:[0-9]{4}-[0-9]{2}-[0-9]{2}|Tag [0-9]+)(?: · Station [0-9]+)?$/u';

/** Automatic titles of the automation's trips: [tripId => title, or false when the title was chosen by the person]. */
function travel_trip_auto_titles(array $state):array {
    $places=[];foreach(['jobs','events'] as $part)foreach((array)($state[$part]??[]) as $entry)
        if(is_array($entry)&&isset($entry['tripId']))$places[(string)$entry['tripId']][travel_place_name((string)($entry['place']??'Reise'))]=true;
    $auto=[];
    foreach((array)($state['trips']??[]) as $id=>$trip){
        $title=(string)($trip['title']??'');$id=(string)$id;
        if(isset($trip['autoTitle'])){$auto[$id]=$trip['autoTitle']===$title?$title:false;continue;}
        // Trips from before 1.0.1: automatic when the title is "<place of one of its captures> <year>".
        $auto[$id]=preg_match('/^(.+) ([0-9]{4})$/u',$title,$m)&&($m[1]==='Reise'||isset($places[$id][$m[1]]))?$title:false;
    }
    return $auto;
}

/** Same place in another spelling ("St. Pölten" / "Sankt Pölten", case) is no reason to rename. */
function travel_title_place_key(string $place):string {
    return mb_strtolower(trim((string)preg_replace(['/\bSt\.\s*/u','/\bSte\.\s*/u','/\s+/u'],['Sankt ','Sainte ',' '],$place)));
}

/** The place of most photos among the trip's named stations; null while a located station still waits for its name. */
function travel_trip_station_place(PDO $db,int $owner,string $tripId):?string {
    $q=$db->prepare('SELECT s.id,s.name,s.latitude,s.position,(SELECT COUNT(*) FROM media_items m WHERE m.stop_id=s.id) AS photos
        FROM trip_stops s JOIN trips t ON t.id=s.trip_id WHERE t.id=? AND t.user_id=? ORDER BY s.position');
    $q->execute([$tripId,$owner]);$weights=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $stop){
        if($stop['latitude']===null)continue;
        $name=trim((string)$stop['name']);if($name===''||preg_match(TRAVEL_DATED_STATION,$name))return null;
        $weights[$name]=($weights[$name]??0)+max(1,(int)$stop['photos']);
    }
    if(!$weights)return '';
    $best=array_key_first($weights);foreach($weights as $name=>$weight)if($weight>$weights[$best])$best=$name;
    return $best;
}

/**
 * Renames the automation's trips whose stations are named. $loadState is called only when a trip is new to the
 * small file trip-titles.json (the state can be large). Returns how many trips were renamed.
 */
function travel_titles_from_stations(PDO $db,int $owner,string $private,Closure $loadState):int {
    $file=$private.'/trip-titles.json';$known=is_file($file)?json_decode((string)file_get_contents($file),true):null;
    if(!is_array($known))$known=[];$known+=['auto'=>[],'done'=>[]];$changed=false;
    $q=$db->prepare("SELECT id,title FROM trips WHERE user_id=? AND source_folder LIKE 'reise://%'");$q->execute([$owner]);
    $trips=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)if(!isset($known['done'][$row['id']]))$trips[(string)$row['id']]=(string)$row['title'];
    if(array_diff_key($trips,$known['auto'])){
        $auto=travel_trip_auto_titles($loadState());
        foreach($trips as $id=>$_)if(!array_key_exists($id,$known['auto'])){$known['auto'][$id]=$auto[$id]??false;$changed=true;}
    }
    $renamed=0;$update=$db->prepare('UPDATE trips SET title=?,updated_at=NOW() WHERE id=? AND user_id=? AND title=?');
    foreach($trips as $id=>$title){
        $auto=$known['auto'][$id]??false;
        if($auto===false||$title!==$auto||!preg_match('/^(.+) ([0-9]{4})$/u',$auto,$m)){$known['done'][$id]=true;$changed=true;continue;}
        $place=travel_trip_station_place($db,$owner,$id);if($place===null)continue;
        if($place!==''&&travel_title_place_key($place)!==travel_title_place_key($m[1])){$new=mb_substr($place,0,250).' '.$m[2];$update->execute([$new,$id,$owner,$title]);$renamed+=$update->rowCount();}
        $known['done'][$id]=true;$changed=true;
    }
    if($changed)travel_save($file,$known);
    return $renamed;
}
