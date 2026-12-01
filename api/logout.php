<?php
declare(strict_types=1);

// Abmelden braucht keine Datenbank. So funktioniert es auch dann zuverlässig,
// wenn die Datenbank gerade nicht erreichbar ist.
require_once __DIR__ . '/session.php';
atlas_start_session();
$guestSession=($_SESSION['auth_method']??'')==='guest';
// Signing out of a Microsoft session signs out of all sister sites (shared-sso.php).
if(($_SESSION['auth_method']??'')==='microsoft'){require_once __DIR__.'/shared-sso.php';lw_set_cookie('lw_abmeldung',time());}
$_SESSION=[];
if (ini_get('session.use_cookies')) {
  $params=session_get_cookie_params();
  setcookie(session_name(),'',time()-42000,$params['path']??'/',$params['domain']??'',(bool)($params['secure']??true),(bool)($params['httponly']??true));
}
session_destroy();
header('Location: ../'.($guestSession?'gastzugang.html':'login.html'),true,303);
exit;
