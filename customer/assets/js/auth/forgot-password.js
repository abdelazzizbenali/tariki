// Admin-assisted recovery: the public page only shows request status, never a token.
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
  const input = document.getElementById('forgotEmail');
  const message = document.getElementById('formMessage');
  const error = document.getElementById('forgotEmailError');
  const submit = form.querySelector('button[type=submit]');
  const statusButton = document.getElementById('forgotStatus');
  let lastStatus = null;
  let lastEmail = '';

  function validEmail(email) {
    if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return true;
    error.textContent = 'يرجى إدخال بريد إلكتروني صحيح.';
    input.classList.add('is-invalid');
    input.focus();
    return false;
  }

  function showResult(data) {
    const status = ['pending', 'accepted', 'declined'].includes(data.status) ? data.status : 'none';
    lastStatus = status;
    lastEmail = Access.norm(input.value);
    const labels = {
      pending: 'بانتظار مراجعة المدير',
      accepted: 'تم قبول الطلب',
      declined: 'تم رفض الطلب',
      none: 'لا يوجد طلب ظاهر'
    };
    message.textContent = (labels[status] ? labels[status] + ' — ' : '') + (data.message || 'تواصل مع مدير المنصة لمساعدتك في استعادة كلمة المرور.');
    message.classList.toggle('form-message--success', status !== 'declined');
    message.classList.toggle('form-message--error', status === 'declined');
    message.dataset.status = status;
    message.hidden = false;
    submit.textContent = status === 'declined' ? 'إرسال طلب جديد' : 'طلب مساعدة الاستعادة أو التحقق من حالته';
  }

  async function send(newRequest) {
    message.hidden = true;
    error.textContent = '';
    const email = input.value.trim();
    if (!validEmail(email)) return;
    input.classList.remove('is-invalid');
    submit.disabled = true;
    if (statusButton) statusButton.disabled = true;
    try {
      const data = newRequest
        ? await Access.recoveryRequest(email, true)
        : await Access.recoveryRequest(email);
      showResult(data);
    } catch (e) {
      message.textContent = e.message || 'تعذر معالجة طلب الاستعادة. حاول مرة أخرى.';
      message.classList.add('form-message--error');
      message.classList.remove('form-message--success');
      message.hidden = false;
    } finally {
      submit.disabled = false;
      if (statusButton) statusButton.disabled = false;
    }
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    const email = Access.norm(input.value);
    // A declined request can be submitted again; pending and accepted requests
    // are returned as their current state rather than silently approved.
    send(lastStatus === 'declined' && lastEmail === email);
  });

  if (statusButton) {
    statusButton.addEventListener('click', async function () {
      message.hidden = true;
      error.textContent = '';
      const email = input.value.trim();
      if (!validEmail(email)) return;
      input.classList.remove('is-invalid');
      submit.disabled = true;
      statusButton.disabled = true;
      try {
        const data = await Access.recoveryStatus(email);
        showResult(data);
      } catch (e) {
        message.textContent = e.message || 'تعذر التحقق من الحالة. حاول مرة أخرى.';
        message.classList.add('form-message--error');
        message.classList.remove('form-message--success');
        message.hidden = false;
      } finally {
        submit.disabled = false;
        statusButton.disabled = false;
      }
    });
  }
});
