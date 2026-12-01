<?php
// 0.6.1: station names from OpenStreetMap (Nominatim), shared by the web import (api.php) and the travel automation:
// a station the automation made carries only its date until a place name is found.
function is_latin_station_name(string $name): bool {
  return $name!=='' && preg_match('/^[\p{Latin}\p{M}\p{N}\p{P}\p{Z}]+$/u',$name)===1;
}
function latin_place_name(array $place, ?string $preferred, string $fallback): string {
  $details=is_array($place['namedetails']??null)?$place['namedetails']:[];
  foreach([$preferred,$details['name:de']??null,$details['name:en']??null,$details['int_name']??null] as $candidate){
    $candidate=trim((string)$candidate); if(is_latin_station_name($candidate))return substr($candidate,0,255);
  }
  return substr($fallback,0,255);
}
function station_place_parts(array $place): array {
  $address=is_array($place['address']??null)?$place['address']:[];
  $pick=static function(array $keys) use($address): string {
    foreach($keys as $key){$value=trim((string)($address[$key]??''));if($value!==''&&is_latin_station_name($value))return $value;}
    return '';
  };
  $island=$pick(['island']);
  if($island!=='')$island=trim((string)preg_replace('/^(?:otok|island|insel)\s+/iu','',$island));
  return ['island'=>$island,'locality'=>$pick(['hamlet','village','town','city','municipality'])];
}
function station_import_name(array $place, string $fallback): string {
  $parts=station_place_parts($place);$island=$parts['island'];$locality=$parts['locality'];
  if($locality!==''&&$island!==''&&mb_strtolower($locality)!==mb_strtolower($island))return mb_substr($locality.' · Insel '.$island,0,255);
  if($island!=='')return mb_substr('Insel '.$island,0,255);
  if($locality!=='')return mb_substr($locality,0,255);
  return latin_place_name($place,null,$fallback);
}
function station_reverse_lookup(float $latitude, float $longitude, array $config): ?array {
  static $remoteUnavailable=false;
  $directory=__DIR__.'/cache/geocode';
  if(!is_dir($directory)&&!@mkdir($directory,0750,true))return null;
  $guard=__DIR__.'/cache/.htaccess';
  if(!is_file($guard)&&@file_put_contents($guard,"Require all denied\nOptions -Indexes\n")===false)return null;
  $key=hash('sha256',number_format($latitude,5,'.','').','.number_format($longitude,5,'.',''));
  $path=$directory.'/'.$key.'.json';
  $cached=@file_get_contents($path);
  if($cached!==false){$data=json_decode($cached,true);if(is_array($data))return is_array($data['address']??null)?$data:null;}
  if($remoteUnavailable)return null;
  $lock=@fopen($directory.'/.request-lock','c+');if(!$lock||!flock($lock,LOCK_EX)){if($lock)fclose($lock);return null;}
  try {
    $cached=@file_get_contents($path);
    if($cached!==false){$data=json_decode($cached,true);if(is_array($data))return is_array($data['address']??null)?$data:null;}
    rewind($lock);$last=(float)stream_get_contents($lock);
    $delay=1.1-(microtime(true)-$last);if($delay>0)usleep((int)ceil($delay*1000000));
    $url=($config['nominatim_reverse_url']??'https://nominatim.openstreetmap.org/reverse').'?'.http_build_query(['format'=>'jsonv2','zoom'=>13,'lat'=>$latitude,'lon'=>$longitude,'addressdetails'=>1,'namedetails'=>1,'accept-language'=>'de,en'], '', '&', PHP_QUERY_RFC3986);
    $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: AlleReisen/1.0'.(!empty($config['app_url'])?' ('.$config['app_url'].')':'')],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);
    $raw=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
    rewind($lock);ftruncate($lock,0);fwrite($lock,(string)microtime(true));fflush($lock);
    $data=$status===200?json_decode((string)$raw,true):null;
    if($status===404||($status===200&&(!is_array($data)||!is_array($data['address']??null)))){
      @file_put_contents($path,'{}',LOCK_EX);return null;
    }
    if(!is_array($data)||!is_array($data['address']??null)){$remoteUnavailable=true;return null;}
    if(@file_put_contents($path,json_encode($data,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),LOCK_EX)===false){$remoteUnavailable=true;return null;}
    return $data;
  } finally { flock($lock,LOCK_UN);fclose($lock); }
}
/**
 * 0.6.1: stations of the owner's trips still named by their date ("2026-11-25", or the app's "2026-11-25 · Station 2")
 * get their place name, newest trips first, for at most $seconds per call (Nominatim: one request per second, every
 * answer cached). A station renamed meanwhile (by a person or the app) is never overwritten. Returns how many were named.
 */
function station_name_dated(PDO $db, int $owner, array $config, float $seconds = 30.0): int {
  $q=$db->prepare("SELECT s.id,s.name,s.latitude,s.longitude FROM trip_stops s JOIN trips t ON t.id=s.trip_id
    WHERE t.user_id=? AND s.latitude IS NOT NULL AND s.longitude IS NOT NULL AND (s.name REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}( · Station [0-9]+)?$' OR s.name REGEXP '^Tag [0-9]+( · Station [0-9]+)?$')
    ORDER BY t.updated_at DESC,s.position");
  $q->execute([$owner]);$named=0;$until=microtime(true)+$seconds;
  $rename=$db->prepare('UPDATE trip_stops SET name=? WHERE id=? AND name=?');$touch=$db->prepare('UPDATE trips SET updated_at=NOW() WHERE id=(SELECT trip_id FROM trip_stops WHERE id=?)');
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $stop){if(microtime(true)>$until)break;
    $place=station_reverse_lookup((float)$stop['latitude'],(float)$stop['longitude'],$config);if($place===null)continue;
    $name=station_import_name($place,'');if($name===''||$name===$stop['name'])continue;
    $rename->execute([$name,$stop['id'],$stop['name']]);if($rename->rowCount()>0){$touch->execute([$stop['id']]);$named++;}
  }
  return $named;
}

// 0.6.3: stations without a position (photos without location) that still carry only their date. With a named
// station of the same trip on the same day they take the name of the one nearest in time (no position is invented);
// otherwise they become "Tag N" (N = day of the trip), which reads better than the date. Names chosen by a person
// are never touched (the UPDATE only applies while the old name is still there). Returns both counts.
function station_name_without_position(PDO $db, ?int $owner = null): array {
  $dated='/^(\d{4}-\d{2}-\d{2})( · Station \d+)?$/u';$day='/^Tag \d+( · Station \d+)?$/u';
  $q=$db->prepare('SELECT s.id,s.trip_id,s.name,s.starts_at,s.latitude,s.longitude FROM trip_stops s JOIN trips t ON t.id=s.trip_id'
    .($owner===null?'':' WHERE t.user_id=?').' ORDER BY s.trip_id,s.starts_at,s.position');
  $q->execute($owner===null?[]:[$owner]);
  $trips=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $stop)$trips[$stop['trip_id']][]=$stop;
  $rename=$db->prepare('UPDATE trip_stops SET name=? WHERE id=? AND name=?');
  $touch=$db->prepare('UPDATE trips SET updated_at=NOW() WHERE id=?');
  $counts=['neighbour'=>0,'day'=>0];
  foreach($trips as $tripId=>$stops){
    $days=array_values(array_unique(array_filter(array_map(static fn($s)=>substr((string)$s['starts_at'],0,10),$stops))));sort($days);
    $named=array_values(array_filter($stops,static fn($s)=>$s['latitude']!==null&&$s['longitude']!==null&&$s['starts_at']&&!preg_match($dated,$s['name'])&&!preg_match($day,$s['name'])));
    $changed=false;
    foreach($stops as $stop){
      if($stop['latitude']!==null&&$stop['longitude']!==null)continue; // with a position the place lookup names it
      $isDated=preg_match($dated,$stop['name'],$m)===1;$isDay=preg_match($day,$stop['name'])===1;
      if((!$isDated&&!$isDay)||!$stop['starts_at'])continue;
      $date=substr((string)$stop['starts_at'],0,10);$time=strtotime((string)$stop['starts_at']);$best=null;$distance=PHP_INT_MAX;
      foreach($named as $other){if(substr((string)$other['starts_at'],0,10)!==$date)continue;$d=abs(strtotime((string)$other['starts_at'])-$time);if($d<$distance){$distance=$d;$best=$other;}}
      if($best!==null){$name=$best['name'];$kind='neighbour';}
      elseif($isDated){$index=array_search($date,$days,true);if($index===false)continue;$name='Tag '.($index+1).($m[2]??'');$kind='day';}
      else continue;
      if($name===$stop['name'])continue;
      $rename->execute([$name,$stop['id'],$stop['name']]);
      if($rename->rowCount()>0){$counts[$kind]++;$changed=true;}
    }
    if($changed)$touch->execute([$tripId]);
  }
  return $counts;
}
