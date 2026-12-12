<?php
require __DIR__ . '/bootstrap.php';
$_SESSION['oauth_return_device_sync']=($_GET['device_sync']??'')==='1'
    && !empty($_SESSION['device_sync_pending'])
    && ($_SESSION['device_sync_pending']['expires']??0)>time();
// Silent sign-in (login.html, at most every 12 hours, see shared-sso.php): prompt=none with the account of the last
// sister-site sign-in. Not when signed out on purpose.
$still=($_GET['still']??'')==='1';
if($still&&(!lw_silent_allowed())){header('Location: ../login.html?still=0',true,303);exit;}
$_SESSION['oauth_still']=$still;
// 0.8: servers with e-mail/password ('password_login') or Sign in with Apple ('apple_login') first offer the ways to sign in
// - also to the app's server connection. Microsoft goes on below with ?microsoft=1.
require_once __DIR__.'/apple.php';require_once __DIR__.'/password.php';
// 7b: without a Microsoft app (no microsoft_client_id) the choice page is the only way, also for ?microsoft=1.
$microsoft=microsoft_login_enabled($config);
if($still&&!$microsoft){header('Location: ../login.html?still=0',true,303);exit;}
if(!$still&&(apple_settings($config)||password_login_enabled($config))&&(($_GET['microsoft']??'')!=='1'||!$microsoft)){require __DIR__.'/login-choice.php';exit;}
if(!$microsoft){http_response_code(503);exit('Auf diesem Server ist keine Anmeldung eingerichtet.');}
$state=bin2hex(random_bytes(24)); $verifier=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
$_SESSION['oauth_state']=$state; $_SESSION['pkce_verifier']=$verifier;
$challenge=rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'=');
$params=['client_id'=>$config['microsoft_client_id'],'response_type'=>'code','redirect_uri'=>$config['app_url'].'/api/callback.php','response_mode'=>'query','scope'=>'openid profile offline_access User.Read Files.Read Mail.Send','state'=>$state,'code_challenge'=>$challenge,'code_challenge_method'=>'S256'];
// "Mit einem anderen Konto anmelden": always show Microsoft's account picker instead of silently reusing the last account.
$tenant='common';
if($still){$params['prompt']='none';lw_set_cookie('lw_still',time(),$config);if($account=lw_account()){$params['login_hint']=$account['h'];$tenant=$account['t'];}}
elseif(($_GET['select']??'')==='1')$params['prompt']='select_account';
// Device sign-in started right after the app's OneDrive sign-in: suggest that same account,
// so Microsoft can reuse the browser sign-in instead of asking for the password again.
elseif($_SESSION['oauth_return_device_sync']&&($hint=(string)($_SESSION['device_sync_pending']['login_hint']??''))!=='')$params['login_hint']=$hint;
$_SESSION['oauth_tenant']=$tenant;
header('Location: '.lw_authority($config).'/'.$tenant.'/oauth2/v2.0/authorize?'.http_build_query($params));
exit;
