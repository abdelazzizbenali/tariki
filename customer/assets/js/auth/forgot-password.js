// Request a server-issued, single-use recovery link for any account role.
document.addEventListener('DOMContentLoaded', function () {
  const params = new URLSearchParams(window.location.search);
  if (params.get('mode') === 'reset' && params.get('token')) {
    const query = new URLSearchParams({ mode: 'reset', email: params.get('email') || '', token: params.get('token') || '' });
    if (params.get('type')) query.set('type', params.get('type'));
    window.location.replace(Access.urls.login + '?' + query.toString());
    return;
  }
  const form = document.getElementById('forgotForm');
  if (!form) return;
  const input = document.getElementById('forgotEmail'), message = document.getElementById('formMessage');
  const error = document.getElementById('forgotEmailError');
  form.addEventListener('submit', async function (event) {
    event.preventDefault(); message.hidden = true; error.textContent = '';
    const email = input.value.trim();
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      error.textContent = 'يرجى إدخال بريد إلكتروني صحيح.'; input.classList.add('is-invalid'); return;
    }
    input.classList.remove('is-invalid');
    const button = form.querySelector('button[type=submit]'); button.disabled = true;
    try {
      const data = await Access.recoveryRequest(email);
      message.textContent = data.message || 'تواصل مع مدير المنصة لمساعدتك في استعادة كلمة المرور.';
      message.hidden = false;
    } catch (e) {
      message.textContent = e.message || 'تعذر إرسال الرابط. حاول مرة أخرى.'; message.hidden = false;
    } finally { button.disabled = false; }
  });
});
