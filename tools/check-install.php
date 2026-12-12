<?php
// CLI only: never expose diagnostics or customer configuration through HTTP.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$root=dirname(__DIR__);$failed=0;
function result(string $name,bool $ok,string $detail=''): void {global $failed;echo ($ok?'OK   ':'FAIL ').$name.($detail!==''?' — '.$detail:'').PHP_EOL;if(!$ok)$failed++;}
result('PHP >= 8.3',PHP_VERSION_ID>=80300,PHP_VERSION);
foreach(['pdo_mysql','curl','openssl','mbstring','exif','fileinfo','session','json'] as $extension)result('Extension '.$extension,extension_loaded($extension));
result('AES-256-GCM',extension_loaded('openssl')&&in_array('aes-256-gcm',openssl_get_cipher_methods(),true));
$heic=class_exists('Imagick')&&count(Imagick::queryFormats('HEI*'))>0;
result('HEIC/HEIF-Anzeige', $heic,'Imagick mit ImageMagick/libheif erforderlich');
result('Cache beschreibbar',is_dir($root.'/api/cache')&&is_writable($root.'/api/cache'));
result('Temporärer Ordner beschreibbar',is_writable(sys_get_temp_dir()));
$schema=(string)file_get_contents($root.'/api/schema.sql');
$configFile=$argv[1]??$root.'/api/config.php';
if(!is_file($configFile)){result('Konfiguration',false,'api/config.php aus der Vorlage erstellen');exit(1);}
try{
 $config=require $configFile;
 result('HTTPS-App-URL',filter_var($config['app_url']??'',FILTER_VALIDATE_URL)!==false&&parse_url($config['app_url'],PHP_URL_SCHEME)==='https'&&!str_contains($config['app_url'],'example.invalid'));
 result('Verschlüsselungsschlüssel',preg_match('/^[a-f0-9]{64}$/i',$config['encryption_key']??'')===1);
 result('Admin-E-Mail',count(array_filter($config['admin_emails']??[],fn($e)=>filter_var($e,FILTER_VALIDATE_EMAIL)))>0);
 // 0.8: without Microsoft the server works with e-mail/password only (no OneDrive functions).
 $microsoft=!empty($config['microsoft_client_id'])&&!empty($config['microsoft_client_secret'])&&$config['microsoft_client_id']!=='MICROSOFT_APPLICATION_ID';
 if(!empty($config['password_login'])&&!$microsoft)echo 'INFO Microsoft OAuth nicht eingerichtet: nur Anmeldung mit E-Mail und Passwort, keine OneDrive-Funktionen'.PHP_EOL;else result('Microsoft OAuth',$microsoft);
 if(!empty($config['password_login']))result('Mailabsender (mail_from) für Passwort-Links',filter_var((string)($config['mail_from']??''),FILTER_VALIDATE_EMAIL)!==false,'sonst Links mit php tools/password-link.php erzeugen');
 if(!empty($config['upload_storage'])){$store=realpath((string)$config['upload_storage']);result('Fotospeicher außerhalb des Webordners und beschreibbar',$store!==false&&is_writable($store)&&!str_starts_with($store.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR));}
 $db=new PDO($config['db_dsn'],$config['db_user'],$config['db_password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 echo 'INFO Datenbankversion: '.$db->getAttribute(PDO::ATTR_SERVER_VERSION).PHP_EOL;
 preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?(\w+) \((.*?)\) ENGINE/s',$schema,$tables,PREG_SET_ORDER);
 foreach($tables as $table){
   preg_match_all('/^  ([a-z][a-z0-9_]*) /m',$table[2],$columns);
   // 0.8: optional parts only when switched on (users.apple_id: apple_login, media_uploads: upload_storage).
   if($table[1]==='media_uploads'&&empty($config['upload_storage']))continue;
   $actual=$db->query('SHOW COLUMNS FROM `'.$table[1].'`')->fetchAll(PDO::FETCH_COLUMN);
   $missing=array_diff($columns[1],$actual);if($table[1]==='users'&&empty($config['apple_login']))$missing=array_diff($missing,['apple_id']);
   result('Schema '.$table[1],!$missing,$missing?'fehlt: '.implode(', ',$missing):'');
 }
}catch(Throwable $e){result('Konfiguration/Datenbank',false,'Prüfung fehlgeschlagen. Verbindung und Schema lokal prüfen; keine Zugangsdaten ausgegeben.');}
echo 'INFO OAuth-Anmeldung, HTTPS, HTTP-Zugriffsschutz und echtes HEIC müssen anschließend im Browser geprüft werden.'.PHP_EOL;
exit($failed?1:0);
