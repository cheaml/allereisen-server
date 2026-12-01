// Shared sign-in with sister sites on a common domain: on the login page the browser asks once whether Microsoft can sign
// in silently. The server decides (at most every 12 hours, not after signing out; api/shared-sso.php) and sends the
// browser back here with ?still=0 when it cannot.
(() => {
  try {
    if (new URL(location.href).searchParams.get('still') === '0' || sessionStorage.getItem('lw-still')) return;
    sessionStorage.setItem('lw-still', '1');
  } catch (e) { return; }
  location.replace('./api/login.php?still=1');
})();
