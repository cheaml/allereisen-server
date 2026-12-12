// 0.8: on servers with e-mail/password (or Sign in with Apple) the button leads to the page with all ways to sign in.
(() => {
  const button = document.querySelector('a.login-button[href="./api/login.php"]');
  if (!button) return;
  fetch('./api/api.php?action=session', { credentials: 'same-origin', cache: 'no-store' })
    .then(response => response.ok ? response.json() : null)
    .then(session => {
      if (!session?.password_login && !session?.apple_login) return;
      button.textContent = 'ANMELDEN';
      const lede = document.querySelector('.lede');
      if (lede) lede.textContent = 'Melde dich mit E-Mail und Passwort oder mit deinem Microsoft-Konto an, um alle für dich freigegebenen Reisen zu sehen.';
    })
    .catch(() => {});
})();
