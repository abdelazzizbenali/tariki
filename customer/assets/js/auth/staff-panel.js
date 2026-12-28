/* Activation and recovery through single-use links issued by the server. */
const StaffPanel = (function () {
  let panel = null;
  function ensurePanel() {
    if (panel) return panel;
    panel = document.createElement('div');
    panel.className = 'staff-panel'; panel.id = 'staffPanel';
    const card = document.querySelector('.login__card');
    if (card) card.appendChild(panel);
    return panel;
  }
  function toggleMain(show) {
    const form = document.getElementById('loginForm'); if (form) form.hidden = !show;
    document.querySelectorAll('.login__subtitle, .login__register, .login__guest').forEach(function (el) { el.hidden = !show; });
    if (panel) panel.hidden = show;
  }
  function esc(text) {
    return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }
  function setTitle(text) { const el = document.getElementById('loginTitle'); if (el) el.textContent = text; }
  function showError(message) {
    const box = document.getElementById('staffError');
    if (box) { box.textContent = message; box.hidden = !message; }
  }
  function passField(id, label, autocomplete) {
    return '<div class="field"><label class="field__label" for="' + id + '">' + esc(label) + '</label>' +
      '<div class="field__control"><input class="field__input" type="password" id="' + id + '" autocomplete="' + autocomplete + '" minlength="8" maxlength="72" placeholder="8 أحرف على الأقل"></div></div>';
  }
  function close() {
    setTitle('مرحباً بعودتك'); toggleMain(true);
    if (window.history && history.replaceState) history.replaceState({}, '', window.location.pathname);
  }
  function finish(kind) {
    window.location.href = Access.routeFor(kind || 'user');
  }
  function missingToken() {
    ensurePanel(); toggleMain(false); setTitle('رابط غير مكتمل');
    panel.innerHTML = '<p class="login__subtitle">رابط التفعيل أو الاستعادة غير مكتمل. اطلب رابطاً جديداً من مدير المنصة.</p>' +
      '<p class="form-message form-message--error" id="staffError" role="alert"></p>' +
      '<p class="login__register"><a class="link" href="' + Access.urls.recovery + '">استعادة كلمة المرور</a> · <a class="link" href="#" id="staffBack">رجوع</a></p>';
    document.getElementById('staffBack').addEventListener('click', function (e) { e.preventDefault(); close(); });
  }
  function openActivate(email, token) {
    ensurePanel(); toggleMain(false); setTitle('تفعيل الحساب');
    panel.innerHTML =
      '<p class="login__subtitle">حساب <span dir="ltr">' + esc(email) + '</span> — اختر كلمة مرور لحسابك. الرابط صالح لمرة واحدة.</p>' +
      '<p class="form-message form-message--error" id="staffError" role="alert" hidden></p>' +
      passField('staffPass', 'كلمة المرور الجديدة', 'new-password') +
      passField('staffPass2', 'تأكيد كلمة المرور', 'new-password') +
      '<button type="button" class="btn-primary" id="staffSubmit">تفعيل الحساب</button>' +
      '<p class="login__register"><a class="link" href="#" id="staffBack">← رجوع</a></p>';
    document.getElementById('staffBack').addEventListener('click', function (e) { e.preventDefault(); close(); });
    document.getElementById('staffSubmit').addEventListener('click', async function () {
      const p1 = document.getElementById('staffPass').value, p2 = document.getElementById('staffPass2').value;
      if (p1.length < 8 || p1.length > 72) return showError('كلمة المرور يجب أن تكون بين 8 و72 حرفاً.');
      if (p1 !== p2) return showError('كلمتا المرور غير متطابقتين.');
      try {
        const activated = await Access.activate(email, p1, token);
        const loggedIn = await Access.login(email, p1);
        Access.cacheSession(loggedIn); finish(activated.kind || loggedIn.kind);
      } catch (error) { showError(error.message || 'تعذر تفعيل الحساب.'); }
    });
  }
  function openReset(email, token) {
    ensurePanel(); toggleMain(false); setTitle('استعادة كلمة المرور');
    panel.innerHTML =
      '<p class="login__subtitle">حساب <span dir="ltr">' + esc(email) + '</span> — أدخل كلمة مرور جديدة. سيتم إبطال الروابط السابقة.</p>' +
      '<p class="form-message form-message--error" id="staffError" role="alert" hidden></p>' +
      passField('staffPass', 'كلمة المرور الجديدة', 'new-password') +
      passField('staffPass2', 'تأكيد كلمة المرور', 'new-password') +
      '<button type="button" class="btn-primary" id="staffSubmit">تغيير كلمة المرور</button>' +
      '<p class="login__register"><a class="link" href="#" id="staffBack">← رجوع</a></p>';
    document.getElementById('staffBack').addEventListener('click', function (e) { e.preventDefault(); close(); });
    document.getElementById('staffSubmit').addEventListener('click', async function () {
      const p1 = document.getElementById('staffPass').value, p2 = document.getElementById('staffPass2').value;
      if (p1.length < 8 || p1.length > 72) return showError('كلمة المرور يجب أن تكون بين 8 و72 حرفاً.');
      if (p1 !== p2) return showError('كلمتا المرور غير متطابقتين.');
      try {
        const reset = await Access.reset(email, token, p1);
        const loggedIn = await Access.login(email, p1);
        Access.cacheSession(loggedIn); finish(reset.kind || loggedIn.kind);
      } catch (error) { showError(error.message || 'تعذرت الاستعادة.'); }
    });
  }
  async function open(mode, email, options) {
    options = options || {};
    const token = options.token || new URLSearchParams(window.location.search).get('token') || '';
    if (!token) { missingToken(); return; }
    if (mode === 'activate') openActivate(email, token); else if (mode === 'reset') openReset(email, token);
  }
  return { open: open, finish: finish };
})();

// Also expose the panel as a window property for older cached login scripts.
window.StaffPanel = StaffPanel;
