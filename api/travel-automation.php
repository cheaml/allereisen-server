<?php
declare(strict_types=1);
require_once __DIR__.'/travel-automation-plan.php';
require_once __DIR__.'/travel-automation-settings.php';

/**
 * 1.0.1: the trip of the owner (other than $tripId) that already holds this OneDrive capture, or null. The same file
 * (OneDrive item, also as source of a trip made in the app) or, for photos the app uploaded from the iPhone, the same
 * capture second and kind. The automation then leaves the capture out instead of making a second copy of the trip.
 */
function travel_already_in_trip(PDO $db,int $owner,string $tripId,array $media):?string {
    $item=(string)($media['itemId']??'');if($item==='')return null;
    try{$q=$db->prepare('SELECT t.id FROM media_items m JOIN trips t ON t.id=m.trip_id WHERE t.user_id=? AND t.id<>? AND (m.onedrive_item_id=? OR m.source_item_id=?) LIMIT 1');$q->execute([$owner,$tripId,$item,$item]);}
    catch(PDOException){$q=$db->prepare('SELECT t.id FROM media_items m JOIN trips t ON t.id=m.trip_id WHERE t.user_id=? AND t.id<>? AND m.onedrive_item_id=? LIMIT 1');$q->execute([$owner,$tripId,$item]);}
    if(($found=$q->fetchColumn())!==false)return (string)$found;
    if(empty($media['takenAt'])||!in_array($media['kind']??'',['photo','video'],true))return null;
    try{$taken=(new DateTimeImmutable((string)$media['takenAt']))->format('Y-m-d H:i:s');}catch(Exception){return null;}
    try{$q=$db->prepare("SELECT t.id FROM media_items m JOIN trips t ON t.id=m.trip_id WHERE t.user_id=? AND t.id<>? AND m.source_provider='upload' AND m.taken_at=? AND m.media_type=? LIMIT 1");$q->execute([$owner,$tripId,$taken,$media['kind']]);}
    catch(PDOException){return null;}
    return ($found=$q->fetchColumn())!==false?(string)$found:null;
}
function travel_save(string $path,array $data):void {
    // 0.6.0: a run stopped hard (e.g. out of memory) cannot remove its temporary file; leftovers older than an hour go here.
    foreach(glob(dirname($path).'/commit-*')?:[] as $old)if(is_file($old)&&filemtime($old)<time()-3600)@unlink($old);
    $temp=tempnam(dirname($path),'commit-');if($temp===false)throw new RuntimeException('state_write_failed');
    try{$f=fopen($temp,'wb');if(!$f)throw new RuntimeException('state_write_failed');try{$body=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);if(fwrite($f,$body)!==strlen($body)||!fflush($f))throw new RuntimeException('state_write_failed');if(function_exists('fsync')&&!fsync($f))throw new RuntimeException('state_write_failed');}finally{fclose($f);}chmod($temp,0600);
        // A scanner or indexer can hold the target for a moment (seen on Windows): retry briefly.
        $moved=false;for($try=0;$try<5&&!$moved;$try++){$moved=@rename($temp,$path);if(!$moved)usleep(100000);}
        if(!$moved)throw new RuntimeException('state_commit_failed');}finally{if(is_file($temp))unlink($temp);}
}
/** 1.0.1: the folder chain kept with a capture, reduced to what registration needs: it reads every part fresh by its id
 * (pipeline_metadata) and takes only the drive of the root from the stored one. The full Graph items made a state of
 * about 58 MB on reisen (36 MB of chains), which the host's memory limit stopped while saving. */
function travel_slim_chain(array $chain):array {
    $slim=[];
    foreach($chain as $part){
        if(!is_array($part))continue;$s=['id'=>$part['id']??null];
        foreach(['name','eTag'] as $key)if(isset($part[$key]))$s[$key]=$part[$key];
        foreach(['root','folder','file'] as $key)if(isset($part[$key]))$s[$key]=[];
        $ref=array_intersect_key(is_array($part['parentReference']??null)?$part['parentReference']:[],['id'=>1,'driveId'=>1]);if($ref)$s['parentReference']=$ref;
        $slim[]=$s;
    }
    return $slim;
}
/** 1.0.1: a registered capture (status imported is final) needs no folder chain any more; others keep a slim one. */
function travel_compact_state(array &$state):void {
    foreach(['events','jobs'] as $part)foreach((array)($state[$part]??[]) as $id=>$entry){
        if(!is_array($entry)||!isset($entry['chain']))continue;
        if(($state['jobs'][$id]['status']??null)==='imported')unset($state[$part][$id]['chain']);
        elseif(is_array($entry['chain'])&&array_diff_key($entry['chain'][0]??[],['id'=>1,'name'=>1,'eTag'=>1,'root'=>1,'folder'=>1,'file'=>1,'parentReference'=>1]))$state[$part][$id]['chain']=travel_slim_chain($entry['chain']);
    }
}

/** 0.4.1: trip recordings started in the iPhone app ("Reise aufzeichnen"). While one is active the automation
 * runs every ten minutes; every capture inside a recording joins that recording's trip, whatever the home
 * distance or quiet days say, and its stations are split from 300 m on. Stored next to the run state. */
const TRAVEL_RECORDING_STATION_KM=0.3;
function travel_recordings(string $privateDirectory):array {
    $file=$privateDirectory.'/recordings.json';if(!is_file($file))return [];
    try{$list=json_decode((string)file_get_contents($file),true,8,JSON_THROW_ON_ERROR);}catch(JsonException){return [];}
    if(!is_array($list))return [];
    return array_values(array_filter($list,static fn($r)=>is_array($r)&&is_string($r['id']??null)&&preg_match('/^[a-f0-9-]{8,64}$/D',$r['id'])&&is_int($r['from']??null)&&(($r['until']??null)===null||is_int($r['until']))&&is_string($r['title']??null)));
}
/** Capture time known from the OneDrive listing alone (photo.takenDateTime, or the UTC time in an iPhone file name such
 * as 20260129_070953206_iOS.jpg); only used to skip originals far before the scan window without downloading them. */
function travel_capture_hint(array $item):?int {
    $taken=$item['photo']['takenDateTime']??null;
    if(is_string($taken)&&($at=strtotime($taken))!==false)return $at;
    if(preg_match('/^(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})\d*_iOS\./i',(string)($item['name']??''),$m)&&checkdate((int)$m[2],(int)$m[3],(int)$m[1]))
        return gmmktime((int)$m[4],(int)$m[5],(int)$m[6],(int)$m[2],(int)$m[3],(int)$m[1]);
    // Otherwise the file's last change on the device (camera files such as P1010768.JPG): a photo cannot have
    // been taken after its file was last changed, so this is a safe upper bound for "far before the window".
    $modified=$item['fileSystemInfo']['lastModifiedDateTime']??null;
    if(is_string($modified)&&($at=strtotime($modified))!==false)return $at;
    return null;
}
function travel_recording_active(array $recordings):?array {foreach($recordings as $r)if($r['until']===null)return $r;return null;}
/** recording id => trip id of the trips the automation made from recordings (written by the runner). */
function travel_recording_trips(string $privateDirectory):array {
    $file=$privateDirectory.'/recording-trips.json';if(!is_file($file))return [];
    try{$map=json_decode((string)file_get_contents($file),true,4,JSON_THROW_ON_ERROR);}catch(JsonException){return [];}
    return is_array($map)?array_filter($map,static fn($v,$k)=>is_string($k)&&is_string($v)&&preg_match('/^[a-f0-9-]{36}$/D',$v),ARRAY_FILTER_USE_BOTH):[];
}
// 0.4.2: photos a few minutes before the start or after the end still belong to the recording (same margin as the app,
// RecordingRange.Margin): the first photo is often taken just before tapping "Reise starten".
const TRAVEL_RECORDING_MARGIN=600;
// 0.4.2: a finished recording under 30 minutes is not processed (mostly started by mistake); the app lists these
// once a week for deleting. A running recording forms its trip only once it is 30 minutes old (see run()).
const TRAVEL_RECORDING_MIN=1800;
function travel_recording_short(array $r):bool {return $r['until']!==null&&$r['until']-$r['from']<TRAVEL_RECORDING_MIN;}
function travel_recording_for(array $recordings,int $capture):?array {
    foreach($recordings as $r)if(!travel_recording_short($r)&&$capture>=$r['from']-TRAVEL_RECORDING_MARGIN&&($r['until']===null||$capture<=$r['until']+TRAVEL_RECORDING_MARGIN))return $r;return null;
}
/** 0.6.7: the recording whose period (with margin) holds the capture - also a short or still young one. Such captures
 * are the app's (see run()); only deleting the recording gives them back to the automation. */
function travel_recording_reserving(array $recordings,int $capture):?array {
    foreach($recordings as $r)if($capture>=$r['from']-TRAVEL_RECORDING_MARGIN&&($r['until']===null||$capture<=$r['until']+TRAVEL_RECORDING_MARGIN))return $r;return null;
}
/** 0.8.1: periods of trips the iPhone app made from its own photos ("Alte Reisen finden"). Like a recording they keep
 * the automation away from their captures (run()), so the OneDrive copies of these photos make no second trip.
 * Never shown as recordings and never scanned for on their own. Stored next to the run state. */
const TRAVEL_PHOTO_RANGES_MAX=5000;
function travel_photo_ranges(string $privateDirectory):array {
    $file=$privateDirectory.'/photo-trips.json';if(!is_file($file))return [];
    try{$list=json_decode((string)file_get_contents($file),true,8,JSON_THROW_ON_ERROR);}catch(JsonException){return [];}
    if(!is_array($list))return [];
    return array_values(array_filter($list,static fn($r)=>is_array($r)&&is_string($r['id']??null)&&preg_match('/^[a-f0-9]{32}$/D',$r['id'])&&is_int($r['from']??null)&&is_int($r['until']??null)&&$r['until']>=$r['from']&&is_string($r['title']??null)));
}
/** Adds periods [{from,until}] (unix seconds, at most 200 per call, each at most a year long); a period already stored
 * (same start and end) is not added again. Returns the number of new periods. */
function travel_photo_ranges_add(string $privateDirectory,mixed $ranges,int $now):int {
    if(!is_array($ranges)||!array_is_list($ranges)||!$ranges||count($ranges)>200)throw new InvalidArgumentException('invalid_photo_trips');
    $list=travel_photo_ranges($privateDirectory);$known=[];foreach($list as $r)$known[$r['from'].':'.$r['until']]=true;$added=0;
    foreach($ranges as $r){
        $from=is_array($r)?($r['from']??null):null;$until=is_array($r)?($r['until']??null):null;
        if(!is_int($from)||!is_int($until)||$from<315532800||$until<$from||$until-$from>366*86400||$until>$now+86400)throw new InvalidArgumentException('invalid_photo_trips');
        if(isset($known[$from.':'.$until]))continue;$known[$from.':'.$until]=true;
        $list[]=['id'=>bin2hex(random_bytes(16)),'from'=>$from,'until'=>$until,'title'=>'Fotos'];$added++;
    }
    if($added)travel_save($privateDirectory.'/photo-trips.json',array_slice($list,-TRAVEL_PHOTO_RANGES_MAX));
    return $added;
}
/** Participant name of the automation owner (as set in the app); new automatic trips start with it. */
function travel_owner_participant(string $privateDirectory):?string {
    $file=$privateDirectory.'/participant.json';if(!is_file($file))return null;
    try{$data=json_decode((string)file_get_contents($file),true,4,JSON_THROW_ON_ERROR);}catch(JsonException){return null;}
    return is_array($data)?travel_participant_name($data['name']??null):null;
}
function travel_participant_name(mixed $name):?string {
    if(!is_string($name))return null;$name=trim(preg_replace('/\s+/u',' ',$name)??'');
    return $name!==''&&mb_strlen($name)<=60&&!str_contains($name,',')&&!str_contains($name,'@')&&!preg_match('/[\x00-\x1F<>]/u',$name)?$name:null;
}
function travel_owner_participant_save(string $privateDirectory,mixed $name):void {
    $name=travel_participant_name($name);if($name===null)throw new InvalidArgumentException('invalid_participant');
    if(travel_owner_participant($privateDirectory)!==$name)travel_save($privateDirectory.'/participant.json',['name'=>$name]);
}
/** Start (only one at a time) or stop the recording; returns the updated list. */
/**
 * start / stop / delete a recording. 0.6.0: "stop" with $from and $until closes only the open recording that started
 * then (within 5 minutes), at the end the iPhone knows - for a recording ended while the app had no server connection.
 */
function travel_recording_change(string $privateDirectory,string $mode,int $now,string $timezone,?int $from=null,?int $until=null):array {
    $recordings=travel_recordings($privateDirectory);
    if($mode==='start'&&travel_recording_active($recordings)===null){
        try{$day=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone($timezone))->format('d.m.Y');}catch(Exception){$day=gmdate('d.m.Y',$now);}
        $recordings[]=['id'=>bin2hex(random_bytes(16)),'from'=>$now,'until'=>null,'title'=>'Reise ab '.$day];
    }elseif($mode==='stop'){foreach($recordings as &$r)if($r['until']===null&&($from===null||abs($r['from']-$from)<=300))$r['until']=$until===null?$now:max($r['from'],min($now,$until));unset($r);}
    elseif($mode==='delete'){
        // Deleting is only for short recordings (weekly overview in the app), found by their start (app and server clocks).
        if($from===null)throw new InvalidArgumentException('invalid_recording_mode');
        $recordings=array_values(array_filter($recordings,static fn($r)=>!(travel_recording_short($r)&&abs($r['from']-$from)<=300)));
    }
    elseif($mode!=='start')throw new InvalidArgumentException('invalid_recording_mode');
    // 0.6.7: kept longer - a recording dropped from the list would give its captures back to the automation.
    travel_save($privateDirectory.'/recordings.json',array_slice($recordings,-500));
    return $recordings;
}

/** Captures up to the start of today (nightly) or, with frequent runs (every ten minutes during the day),
 * up to five minutes ago (gives the phone time to finish uploading a series to OneDrive). */
const TRAVEL_FREQUENT_GRACE_SECONDS=300;
const TRAVEL_FREQUENT_INTERVAL_SECONDS=600;
function travel_window(array $s,DateTimeImmutable $now,?int $from=null):array {
    if(!empty($s['frequentRuns'])){
        $until=$now->getTimestamp()-TRAVEL_FREQUENT_GRACE_SECONDS;
        return ['from'=>$from??travel_timestamp($s['backfillFrom']??$s['startAt']??null)??$now->getTimestamp(),'until'=>$until,'next'=>$now->getTimestamp()+TRAVEL_FREQUENT_INTERVAL_SECONDS,'through'=>$now->setTimezone(new DateTimeZone($s['timezone']))->format('Y-m-d')];
    }
    $end=$now->setTimezone(new DateTimeZone($s['timezone']))->setTime(0,0);
    return ['from'=>$from??travel_timestamp($s['backfillFrom']??$s['startAt']??null)??$now->getTimestamp(),'until'=>$end->getTimestamp(),'next'=>$end->modify('+1 day')->getTimestamp(),'through'=>$end->modify('-1 day')->format('Y-m-d')];
}
function travel_reason(Throwable $e):string {return preg_match('/^[a-z][a-z0-9_-]{0,100}$/D',$e->getMessage())?$e->getMessage():'verification_failed_retry_or_review';}
function travel_is_night(array $settings,DateTimeImmutable $now):bool{return (int)$now->setTimezone(new DateTimeZone($settings['timezone']))->format('G')<6;}
/** Failures that concern a single original and become its review case. */
const TRAVEL_ITEM_REVIEW_REASONS=['original_size_review','original_read_incomplete'];
function travel_job_priority(array $job):int{return $job['status']==='discovered'?1:2;}

/** Only a completed discovery cycle can authorize catalog registration. Originals
 * stay in place: the register port verifies identity, version and content hash
 * and binds the source item to its journey; nothing is copied or deleted. */
final class TravelAutomationRunner {
    public function __construct(private array $settings,private string $private,private array $identity,
        private Closure $children,private Closure $metadata,private Closure $register,
        private Closure $backup){}

    public function run(array $source,DateTimeImmutable $now,bool $dryRun=false):array {
        $s=$this->settings;$path=$this->private.($dryRun?'/preview-state.json':'/state.json');
        // 0.6.7: a running trip recording no longer switches the automation on or to every ten minutes - the app makes
        // the recording's trip itself (see the recording block below).
        $recordings=travel_recordings($this->private);
        $identity=hash('sha256',json_encode($this->identity,JSON_THROW_ON_ERROR));
        $state=is_file($path)?json_decode((string)file_get_contents($path),true,256,JSON_THROW_ON_ERROR):[
            'schema'=>2,'identity'=>$identity,'activatedAt'=>$now->getTimestamp(),'events'=>[],'jobs'=>[],'trips'=>[],'seen'=>[],'excludedTargets'=>[],'choiceMigrated'=>1];
        if(($state['schema']??null)!==2||($state['identity']??null)!==$identity)throw new RuntimeException('state_identity_or_schema_changed');
        // 1.0.1, once: trips planned before the choice existed (1.0) from captures before the activation that never got a
        // capture registered become proposals too (a 2025 catch-up had planned 24 such trips; most of their captures were
        // already in trips made in the app). New states start migrated.
        if(!isset($state['choiceMigrated'])){
            $registered=[];$open=[];foreach($state['jobs'] as $j){if($j['status']==='imported'&&empty($j['dropped']))$registered[$j['tripId']]=true;elseif($j['status']!=='imported')$open[$j['tripId']]=true;}
            foreach($state['trips'] as $tripId=>$trip)if(!isset($trip['choice'])&&empty($trip['deleted'])&&!isset($registered[$tripId])&&isset($open[$tripId])&&($trip['last']??PHP_INT_MAX)<(int)$state['activatedAt'])$state['trips'][$tripId]['choice']='pending';
            if(!$dryRun)$state['choiceMigrated']=1;
        }
        // Resolution rules join the fingerprint only when changed, so existing setups keep their state.
        $resolution=($s['minPhotoShortSide']??TRAVEL_DEFAULT_PHOTO_SIDE)!==TRAVEL_DEFAULT_PHOTO_SIDE||($s['minVideoShortSide']??TRAVEL_DEFAULT_VIDEO_SIDE)!==TRAVEL_DEFAULT_VIDEO_SIDE?[[$s['minPhotoShortSide'],$s['minVideoShortSide']]]:[];
        $period=($s['backfillUntil']??null)!==null?[['until',$s['backfillUntil']]]:[];
        $rules=hash('sha256',json_encode(array_merge([$s['sourceFolder'],$s['smallPhotos'],$s['home'],$s['extraHomes'],$s['radiusKm'],$s['timezone'],$s['startAt'],$s['backfillFrom']],$resolution,$period),JSON_THROW_ON_ERROR));
        if(($state['rules']??null)!==$rules){
            $first=!isset($state['rules']);$newBackfill=$s['backfillFrom']!==null&&($state['backfillFrom']??null)!==$s['backfillFrom'];
            $state['rulesFrom']=$newBackfill?travel_timestamp($s['backfillFrom']):($first?(travel_timestamp($s['startAt'])??$state['activatedAt']):$now->getTimestamp());
            $state['rules']=$rules;$state['backfillFrom']=$s['backfillFrom'];$state['scan']=null;
            // A configuration change affects future captures, never silently
            // reclassifies previously recorded home evidence or imported trips.
        }
        $window=travel_window($s,$now,$state['rulesFrom']);
        // A trip recording (running or ended in the last 7 days) is always covered, also when a rule change after its
        // start (e.g. another photo folder) moved the start of the scan window behind it.
        foreach($recordings as $recording)if($recording['until']===null||$recording['until']>=$now->getTimestamp()-7*86400)$window['from']=min($window['from'],$recording['from']);
        $result=['at'=>$now->format(DATE_ATOM),'status'=>'ready','through'=>$window['through'],'dryRun'=>$dryRun,'scanned'=>0,'candidates'=>0,'timed'=>0,'homeCaptures'=>0,'imported'=>0,'review'=>0];
        if(!$s['enabled']&&!$dryRun)return $result+['disabled'=>true];
        // 0.4.2: year/month folders (e.g. "2017", "2017/05") outside every period that matters are not listed at all.
        $periods=travel_scan_periods($s,$state,$window,$recordings,$now->getTimestamp());
        // Files met in the current discovery cycle: the review list only shows cases of the folders still watched.
        // 1.0.1: right after a completed discovery cycle that left registrations waiting, one run only registers (full time
        // budget, no listing). Before, registration had only the time the completing run left over (often 2-3 per cycle).
        // Still only what a completed cycle planned is registered; the next run starts the next cycle.
        $registerOnly=!$dryRun&&!empty($state['registerNext'])&&($state['scan']??null)===null;unset($state['registerNext']);
        if(($state['scan']??null)===null&&!$registerOnly)$state['cycle']=[];
        $scan=$registerOnly?[]:($state['scan']??[['chain'=>$source,'next'=>null,'items'=>[],'offset'=>0,'loaded'=>false,'pages'=>[]]]);
        if($registerOnly)$result['registerOnly']=true;
        $persist=function()use(&$state,&$scan,$path){$state['scan']=$scan;travel_compact_state($state);travel_save($path,$state);};$persist();
        $started=microtime(true);$readCount=0;$blocked=false;
        // Large photo archives: the state (all seen files) is saved at most every 5 seconds instead of after every file,
        // and only files that need work count against scanItemsPerRun; maxRunSeconds still bounds every run.
        $processed=0;$saved=microtime(true);$persistSoon=function()use(&$saved,$persist){if(microtime(true)-$saved>=5){$persist();$saved=microtime(true);}};
        while($scan&&$processed<$s['scanItemsPerRun']&&$readCount<$s['mediaPerRun']&&microtime(true)-$started<$s['maxRunSeconds']){
            try{
                if(!$scan[0]['loaded']){
                    $page=($this->children)($scan[0]['chain'],$scan[0]['next']);
                    if($page['next']!==null&&isset($scan[0]['pages'][$page['next']]))throw new RuntimeException('cyclic_pagination');
                    if($page['next']!==null)$scan[0]['pages'][$page['next']]=true;
                    $scan[0]['items']=$page['items'];$scan[0]['next']=$page['next'];$scan[0]['offset']=0;$scan[0]['loaded']=true;
                }
                if($scan[0]['offset']>=count($scan[0]['items'])){
                    if($scan[0]['next']!==null){$scan[0]['loaded']=false;$scan[0]['items']=[];}else array_shift($scan);
                    $persist();continue;
                }
                $item=$scan[0]['items'][$scan[0]['offset']];$chain=array_merge([$item],$scan[0]['chain']);$result['scanned']++;
                $itemPath=implode('/',array_reverse(array_column(array_slice($chain,0,-1),'name')));
                $excluded=false;foreach($state['excludedTargets'] as $target=>$_)if(TravelOneDriveScope::within($itemPath,$target)){$excluded=true;break;}
                if(!$excluded&&!isset($item['remoteItem'])){
                    if(isset($item['folder'])&&!travel_folder_outside((string)($item['name']??''),(string)($scan[0]['chain'][0]['name']??''),$periods,$s['timezone']))$scan[]=['chain'=>$chain,'next'=>null,'items'=>[],'offset'=>0,'loaded'=>false,'pages'=>[]];
                    if(isset($item['file'])&&(isset($item['image'])||isset($item['photo'])||isset($item['video'])||preg_match('/\.(jpe?g|heic|heif|png|webp|tiff?|mov|mp4|m4v)$/i',$item['name']??''))){
                        $id=(string)$item['id'];$version=(string)($item['eTag']??'');$seen=$state['seen'][$id]??null;$known=$state['events'][$id]??null;$state['cycle'][$id]=1;
                        // 0.6.0: the iPhone often uploads a photo again (new eTag) shortly after taking it. As long as it is
                        // not in a trip yet, the new version is simply read again like a new capture (same trip, no review).
                        if($known&&$known['media']['version']!==$version&&($state['jobs'][$id]['status']??null)!=='imported'){unset($state['events'][$id],$state['jobs'][$id],$state['seen'][$id]);$known=null;$seen=null;}
                        // Ignored by hand on the settings page: that version is not offered again.
                        if($known&&$known['media']['version']!==$version&&!(!empty($seen['manual'])&&($seen['version']??null)===$version)){$state['seen'][$id]=['version'=>$version,'name'=>$item['name'],'review'=>true,'reason'=>'event-version-changed'];if(isset($state['jobs'][$id]))$state['jobs'][$id]['blocked']='event-version-changed';
                            // 0.4.2: a changed original (e.g. edited on the iPhone, uploaded again) becomes a review case of its
                            // own; the discovery goes on, so new photos (and running trip recordings) are not held up by it.
                            $scan[0]['offset']++;$persistSoon();continue;}
                        // Settled by hand on the settings page (added to a trip or ignored): never offered for review again.
                        elseif(!$known&&empty($seen['manual'])&&($seen===null||$seen['version']!==$version||($seen['retryAfter']??0)<=$now->getTimestamp()||($seen['rules']??null)!==$rules)){
                            // Unchanged file already read once (rule change, or a capture newer than the window
                            // checked again): classify from the stored capture data, without loading the original.
                            $cached=is_array($seen['media']??null)&&($seen['version']??null)===$version;
                            if($cached){$processed++;$m=$seen['media'];$read=['chain'=>$chain,'place'=>$seen['place']??'Reise'];}
                            elseif(($hint=travel_capture_hint($item))!==null&&$hint<$window['from']-2*86400){
                                // Far before the scan window (e.g. a whole photo archive since 2008): noted without
                                // downloading the original; checked again tomorrow, again from the listing only.
                                $state['seen'][$id]=['name'=>$item['name'],'version'=>$version,'rules'=>$rules,'review'=>false,'reason'=>'before-window','retryAfter'=>$now->getTimestamp()+86400];
                                $scan[0]['offset']++;$persistSoon();continue;
                            }
                            else{
                            $readCount++;$processed++;
                            try{$read=($this->metadata)($chain);}catch(Throwable $itemError){
                                // One unreadable or oversized original is a review case for that file only;
                                // it must not stop the scan of all other captures.
                                if(!in_array(travel_reason($itemError),TRAVEL_ITEM_REVIEW_REASONS,true))throw $itemError;
                                $state['seen'][$id]=['name'=>$item['name'],'version'=>$version,'rules'=>$rules,'review'=>true,'reason'=>travel_reason($itemError),'retryAfter'=>$now->getTimestamp()+7*86400];
                                $scan[0]['offset']++;$persist();continue;
                            }
                            // Only downloads of originals count against the per-run budget; listing data is free.
                            if(($read['downloaded']??true)===false)$readCount--;
                            $current=$read['chain'][0];$version=(string)($current['eTag']??'');$m=array_replace(automation_graph_photo($current,$this->identity['account']),$read['metadata']);$m['fileCreatedAt']=$current['fileSystemInfo']['createdDateTime']??null;
                            }
                            $captured=$m;
                            $decision=travel_classify($m,$s);$stamp=$decision['capture']??null;
                            // Inside a trip recording a capture at home is a journey capture like any other.
                            $recording=$stamp!==null?travel_recording_reserving($recordings,$stamp):null;
                            $homeInRecording=$recording!==null&&$decision['outcome']==='home';if($homeInRecording)$decision['outcome']='away';
                            if(($decision['captureSource']??null)==='file-created'){$m['takenAt']=gmdate('Y-m-d\TH:i:s\Z',$stamp);$m['captureSource']='file-created';}
                            $state['seen'][$id]=['name'=>$item['name'],'version'=>$version,'rules'=>$rules,'review'=>$decision['outcome']==='review','reason'=>$decision['reason'],'retryAfter'=>$now->getTimestamp()+86400,'media'=>$captured,'place'=>$read['place']??'Reise'];
                            $skipped=$stamp!==null&&($s['backfillUntil']??null)!==null&&$stamp>=travel_timestamp($s['backfillUntil'])&&$stamp<(int)$state['activatedAt'];
                            if($stamp!==null&&!$skipped&&$stamp>=$window['from']&&$stamp<$window['until']&&in_array($decision['outcome'],['home','away','timed'],true)){
                                $extension=strtolower(pathinfo($item['name'],PATHINFO_EXTENSION));if(!preg_match('/^[a-z0-9]{1,10}$/D',$extension))throw new RuntimeException('invalid_media_extension');
                                $state['events'][$id]=['outcome'=>$decision['outcome'],'capture'=>$stamp,'media'=>$m,'chain'=>travel_slim_chain($read['chain']),'place'=>$read['place']??'Reise','extension'=>$extension,'sourceFolder'=>$s['sourceFolder'],'storageMode'=>'reference']+($recording!==null?['recording'=>$recording['id']]+($homeInRecording?['homeInRecording'=>true]:[]):[]);
                                $result[['home'=>'homeCaptures','timed'=>'timed'][$decision['outcome']]??'candidates']++;
                            }elseif($stamp!==null&&$stamp>=$window['until'])$state['seen'][$id]['retryAfter']=$window['next'];
                        }
                    }
                }
                $scan[0]['offset']++;$persistSoon();
            }catch(Throwable $e){$result['status']='discovery-blocked';$result['reason']=travel_reason($e);$blocked=true;$persist();break;}
        }
        $persist();
        if(!$scan&&!$blocked){
            // 0.6.7: captures of a trip recording belong to the app. It makes the recording's trip right away from the
            // iPhone's photos (device-sync reports tripsFromRecordings=false) and switches it to OneDrive later; the
            // automation leaves these captures out of its planning, so no second trip appears. Until 0.6.6 the automation
            // made the trip itself, which stayed empty until its next run (nightly: the next night). Captures that already
            // have a job (trips made that way before) are left as they are. Deleting the recording gives its captures back
            // (a capture at home counts as home again). 0.8.1: the same for the periods of trips the app made from the
            // iPhone's photos ("Alte Reisen finden", travel_photo_ranges) - their OneDrive copies make no second trip.
            $reserving=array_merge($recordings,travel_photo_ranges($this->private));
            $byRecording=array_column($reserving,null,'id');$reserved=[];
            foreach($state['events'] as $id=>$e){
                if(isset($e['recording'])||isset($state['jobs'][$id])||!is_int($e['capture']??null))continue;
                $r=travel_recording_reserving($reserving,$e['capture']);if($r===null)continue;
                $state['events'][$id]['recording']=$r['id'];if($e['outcome']==='home'){$state['events'][$id]['outcome']='away';$state['events'][$id]['homeInRecording']=true;}
            }
            foreach($state['events'] as $id=>$e){
                if(!isset($e['recording'])||isset($state['jobs'][$id]))continue;
                if(isset($byRecording[$e['recording']])){$reserved[$id]=true;continue;}
                unset($state['events'][$id]['recording']);if(!empty($e['homeInRecording']))$state['events'][$id]['outcome']='home';unset($state['events'][$id]['homeInRecording']);
            }
            $known=$state['trips'];
            $plan=travel_plan(array_diff_key($state['events'],$reserved),$state['trips'],['quietDays'=>$s['quietDays'],'homeBreakHours'=>$s['homeBreakHours']]);
            // 1.0: new trips of a catch-up period ("Ältere Aufnahmen nachholen") are proposals: like "Alte Reisen finden" on
            // the iPhone the person picks them (and their titles) on the settings page; until then nothing is registered.
            // Trips of the ongoing period stay automatic.
            // 1.0.1: "Nur Aufnahmen in vorhandene Reisen": such new trips are not proposed at all; their captures stay unassigned
            // (no job), so a later catch-up with trips can still propose them.
            if($s['backfillFrom']!==null)foreach($state['trips'] as $tripId=>$trip)if(!isset($known[$tripId])&&$trip['last']<(int)$state['activatedAt']){
                if($s['backfillTrips']??true){$state['trips'][$tripId]['choice']='pending';continue;}
                unset($state['trips'][$tripId]);foreach($plan['assignments'] as $id=>$assigned)if($assigned===$tripId)unset($plan['assignments'][$id]);
            }
            foreach($plan['assignments'] as $id=>$tripId){
                if(!isset($state['jobs'][$id])){$state['events'][$id]['tripId']=$tripId;$state['jobs'][$id]=$state['events'][$id]+['tripId'=>$tripId,'status'=>'discovered','stationRadiusKm'=>isset($state['events'][$id]['recording'])?TRAVEL_RECORDING_STATION_KM:$s['stationRadiusKm']];}
                if(($state['jobs'][$id]['blocked']??null)==='late-home-splits-existing-trip'||($state['jobs'][$id]['blocked']??null)==='multiple-existing-trips-in-segment')unset($state['jobs'][$id]['blocked']);
            }
            foreach($plan['review'] as $id=>$reason){$state['seen'][$id]['review']=true;$state['seen'][$id]['reason']=$reason;if(isset($state['jobs'][$id]))$state['jobs'][$id]['blocked']=$reason;}
            $persist();
            uasort($state['jobs'],static fn($a,$b)=>travel_job_priority($a)<=>travel_job_priority($b)?:strcmp($a['lastAttempt']??'',$b['lastAttempt']??'')?:$a['capture']<=>$b['capture']);
            $worked=0;$backedUp=false;
            // Trips that already got photos: if such a trip is gone from the catalog, the person deleted it (see trip_deleted).
            $made=[];foreach($state['jobs'] as $j)if($j['status']==='imported'&&empty($j['dropped']))$made[$j['tripId']]=true;
            foreach($state['jobs'] as $id=>&$job){
                if($dryRun||$worked>=$s['mediaPerRun']||microtime(true)-$started>=$s['maxRunSeconds'])break;
                if(isset($job['blocked'])||$job['status']==='imported'||($state['trips'][$job['tripId']]['choice']??null)==='pending')continue;
                $worked++;try{
                    if(!$backedUp){($this->backup)($window['through']);$backedUp=true;}
                    $reply=($this->register)($job,$state['trips'][$job['tripId']]+(isset($made[$job['tripId']])?['made'=>true]:[]));$job['status']=$reply['status'];$job['reason']=$reply['reason']??null;
                    // 1.0.1: the capture is already in a trip of the person (e.g. made in the app): done, never registered twice.
                    if(!empty($reply['dropped'])){$job['dropped']=(string)$reply['dropped'];$result['skipped']=($result['skipped']??0)+1;}
                    elseif($job['status']==='imported'){$result['imported']++;$made[$job['tripId']]=true;}
                }catch(Throwable $e){$job['reason']=travel_reason($e);
                    // 0.4.2: its trip was deleted by the person: the capture is done (not added, not offered for review).
                    if($job['reason']==='trip_deleted'){$job['status']='imported';$job['dropped']='trip-deleted';$state['trips'][$job['tripId']]['deleted']=true;}}
                $job['lastAttempt']=$now->format(DATE_ATOM);$persist();
            }unset($job);
            if(!$dryRun&&!$registerOnly)foreach($state['jobs'] as $j)if($j['status']!=='imported'&&!isset($j['blocked'])&&($state['trips'][$j['tripId']]['choice']??null)!=='pending'){$state['registerNext']=true;break;}
            // Null means a NEW complete scan starts next run, not an empty page.
            if(!$registerOnly)$state['reviewScope']=$state['cycle']??[];
            $scan=null;$persist();
        }
        $result['scanComplete']=$scan===null||$scan===[];
        $result['pending']=count(array_filter($state['jobs'],static fn($j)=>$j['status']!=='imported'));
        $result['choices']=count(array_filter($state['trips'],static fn($t)=>($t['choice']??null)==='pending'));
        // 0.3.8: a catch-up period counts as done once a complete discovery cycle with these dates finished
        // and no discovered capture still waits for registration. The dates stay in force (no double trips);
        // the settings page only shows them as done and offers empty fields for a new period.
        $period=[$s['backfillFrom']??null,$s['backfillUntil']??null];
        // 1.0.1: the period the status lines of the summary count for (travel_period_stats), also after choices by hand.
        if(!$dryRun&&$period[0]!==null&&[$state['period']['from']??null,$state['period']['until']??null]!==$period){$state['period']=['from'=>$period[0],'until'=>$period[1]];$persist();}
        if(!$dryRun&&$period[0]!==null&&$result['status']==='ready'&&$result['scanComplete']
            &&!array_filter($state['jobs'],static fn($j)=>$j['status']==='discovered'&&!isset($j['blocked']))){
            if([$state['backfillDone']['from']??null,$state['backfillDone']['until']??null]!==$period){$state['backfillDone']=['from'=>$period[0],'until'=>$period[1],'at'=>$now->format(DATE_ATOM)];$persist();}
        }
        if(isset($state['backfillDone'])&&[$state['backfillDone']['from'],$state['backfillDone']['until']]===$period)$result['backfillDone']=$state['backfillDone'];
        $issues=[];foreach($state['seen'] as $id=>$e)if(($e['review']??false)&&travel_in_review_scope($state,(string)$id))$issues[$id]=true;
        // Like the review list: a capture the owner has already ignored or added by hand is no longer counted.
        foreach($state['jobs'] as $id=>$j)if((isset($j['blocked'])||$j['status']==='review')&&empty($state['seen'][$id]['manual']))$issues[$id]=true;
        $result['review']=count($issues);
        $result['planned']=[];foreach($state['jobs'] as $id=>$job)$result['planned'][]=['source'=>$job['media']['name'],'trip'=>$state['trips'][$job['tripId']]['title'],'tripId'=>$job['tripId'],'status'=>$job['status'],'review'=>$job['blocked']??$job['reason']??null];
        $result['homeEvidence']=count(array_filter($state['events'],static fn($e)=>$e['outcome']==='home'));
        travel_save($this->private.($dryRun?'/preview-status.json':'/status.json'),$result);
        $lines=['# Reiseautomatik – '.($dryRun?'Probelauf':'Journal'),'','Stand: '.$now->format(DATE_ATOM),'Verarbeitet bis einschließlich '.$window['through'].' ('.$s['timezone'].').',''];
        foreach($state['seen'] as $entry)if($entry['review']??false)$lines[]=str_replace(["\r","\n"],' ',($entry['name']??'Datei').' | '.$entry['reason']);
        foreach($result['planned'] as $entry)$lines[]=str_replace(["\r","\n"],' ',$entry['source'].' | '.$entry['trip'].' | '.$entry['status'].' | '.($entry['review']??''));
        if(file_put_contents($this->private.($dryRun?'/preview.md':'/journal.md'),implode("\n",$lines)."\n",LOCK_EX)===false)throw new RuntimeException('report_write_failed');
        // 1.0: the small summary for the settings page and the app (see travel_summary).
        if(!$dryRun)travel_summary_save($this->private,$state);
        return $result;
    }
}

