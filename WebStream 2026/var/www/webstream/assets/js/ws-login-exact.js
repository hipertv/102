/* Somente comportamento visual. O POST e a autenticação permanecem no login.php. */
(() => {
  const user = document.querySelector('body.ws-login-exact-mode input[name="login"]');
  const password = document.querySelector('body.ws-login-exact-mode input[name="password"]');
  if (user) user.setAttribute('placeholder','Usuário ou e-mail');
  if (password) password.setAttribute('placeholder','Senha');
})();
