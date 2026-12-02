/* Sign-in and registration via fetch (JSON) with server-side validation messages shown inline. */
'use strict';
(() => {
  const { api, formData, showErrors, clearErrors, busy } = App;

  const login = document.getElementById('login-form');
  if (login) {
    login.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = login.querySelector('[type=submit]');
      clearErrors(login);
      busy(btn, true);
      try {
        const { user } = await api('POST', '/auth/login', formData(login));
        const next = login.dataset.next;
        const home = { contributor: 'requests.php', officer: 'officer.php', admin: 'admin.php' }[user.role] || 'index.php';
        window.location.href = next || home;
      } catch (err) {
        showErrors(login, err);
        busy(btn, false);
      }
    });
    document.querySelectorAll('[data-demo]').forEach((b) => b.addEventListener('click', () => {
      login.email.value = b.dataset.demo;
      login.password.value = 'Passw0rd!';
      login.password.focus();
    }));
  }

  const reg = document.getElementById('register-form');
  if (reg) {
    reg.addEventListener('submit', async (e) => {
      e.preventDefault();
      const btn = reg.querySelector('[type=submit]');
      clearErrors(reg);
      busy(btn, true);
      try {
        await api('POST', '/auth/register', formData(reg));
        window.location.href = 'requests.php';
      } catch (err) {
        showErrors(reg, err);
        busy(btn, false);
      }
    });
  }
})();
