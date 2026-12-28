// Theme and the unified server-backed login form.
const THEME_KEY = 'transport-theme';
function getSavedTheme() { try { return localStorage.getItem(THEME_KEY); } catch (e) { return null; } }
function saveTheme(theme) { try { localStorage.setItem(THEME_KEY, theme); } catch (e) {} }
function applyTheme(theme) { document.documentElement.setAttribute('data-theme', theme); }
(function initTheme() {
  const saved = getSavedTheme();
  const dark = saved === 'dark' || (!saved && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
  applyTheme(dark ? 'dark' : 'light');
})();

function setupThemeToggle() {
  const button = document.getElementById('themeToggle');
  if (!button) return;
  function update() {
    const dark = document.documentElement.getAttribute('data-theme') === 'dark';
    button.setAttribute('aria-pressed', String(dark));
    button.setAttribute('aria-label', dark ? 'التبديل إلى الوضع الفاتح' : 'التبديل إلى الوضع الداكن');
  }
  update();
  button.addEventListener('click', function () {
    const next = document.documentElement.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
    applyTheme(next); saveTheme(next); update();
  });
}

function setupPasswordToggle() {
  const input = document.getElementById('password'), button = document.getElementById('passwordToggle');
  if (!input || !button) return;
  button.addEventListener('click', function () {
    const show = input.type === 'password'; input.type = show ? 'text' : 'password';
    button.classList.toggle('is-visible', show); button.setAttribute('aria-pressed', String(show));
    button.setAttribute('aria-label', show ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور');
  });
}

function showFormMessage(text) {
  const message = document.getElementById('formMessage');
  if (!message) return; message.textContent = text; message.hidden = !text;
}
function hideMessage() { showFormMessage(''); }
function setLoginError(input, error, message) {
  if (error) error.textContent = message;
  if (input) input.classList.toggle('is-invalid', Boolean(message));
}
function isValidEmail(value) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value); }

function getNextPage() {
  const next = new URLSearchParams(window.location.search).get('next');
  if (next && !next.startsWith('/') && !next.includes('..') && !next.includes(String.fromCharCode(92))) {
    try {
      const base = new URL(Access.urls.base);
      const candidate = new URL(next, base);
      const customerBase = new URL('customer/', base);
      if (candidate.origin === base.origin && candidate.pathname.startsWith(customerBase.pathname)) {
        return candidate.href;
      }
    } catch (e) { /* use the default customer route */ }
  }
  return Access.routeFor('user');
}

async function routeLogin(email, password) {
  try {
    const data = await Access.login(email, password);
    Access.cacheSession(data);
    if (data.kind === 'user') {
      try { localStorage.setItem('transport-user', JSON.stringify(data.user)); } catch (e) {}
      window.location.href = getNextPage();
    } else {
      window.location.href = Access.routeFor(data.kind);
    }
  } catch (error) {
    showFormMessage(error.message || 'تعذر تسجيل الدخول.');
  }
}

function setupLoginForm() {
  const form = document.getElementById('loginForm');
  if (!form) return;
  const emailInput = document.getElementById('email'), passwordInput = document.getElementById('password');
  const emailError = document.getElementById('emailError'), passwordError = document.getElementById('passwordError');
  emailInput.addEventListener('input', function () { setLoginError(emailInput, emailError, ''); hideMessage(); });
  passwordInput.addEventListener('input', function () { setLoginError(passwordInput, passwordError, ''); hideMessage(); });
  form.addEventListener('submit', function (event) {
    event.preventDefault(); hideMessage();
    const email = emailInput.value.trim(), password = passwordInput.value;
    let valid = true;
    if (!email || !isValidEmail(email)) { setLoginError(emailInput, emailError, 'يرجى إدخال بريد إلكتروني صحيح.'); valid = false; }
    else setLoginError(emailInput, emailError, '');
    if (!password) { setLoginError(passwordInput, passwordError, 'يرجى إدخال كلمة المرور.'); valid = false; }
    else setLoginError(passwordInput, passwordError, '');
    if (valid) routeLogin(email, password);
  });
}

function openAccountLink() {
  const params = new URLSearchParams(window.location.search);
  const mode = params.get('mode'), email = (params.get('email') || '').trim();
  const token = params.get('token') || '', type = params.get('type') || '';
  if (!['activate', 'reset'].includes(mode) || !email || !token || typeof StaffPanel === 'undefined') return;
  StaffPanel.open(mode, email, { token: token, type: type });
}

document.addEventListener('DOMContentLoaded', function () {
  setupThemeToggle(); setupPasswordToggle(); setupLoginForm(); openAccountLink();
});
