// ===== سكربت صفحة الحساب =====

const PREFS_KEY = 'transport-prefs';

document.addEventListener('DOMContentLoaded', async function () {
  await App.ready;
  if (!App.requireAuth()) return;

  fillSidebar();
  setupPanels();
  setupInfoForm();
  setupPrefs();
  setupPasswordForm();

  document.getElementById('profileLogout').addEventListener('click', App.logout);
});

// عرض خطأ حقل
function showError(inputId, errorId, message) {
  document.getElementById(errorId).textContent = message;
  document.getElementById(inputId).classList.toggle('is-invalid', Boolean(message));
}
async function profileRequest(body) {
  const response = await fetch(App.url('api/auth.php'), {
    method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
  });
  const data = await response.json();
  if (!response.ok) {
    if (response.status === 401) { App.logout(); return null; }
    throw new Error(data.message || 'تعذر حفظ البيانات.');
  }
  return data;
}

// تعبئة بطاقة المستخدم الجانبية
function fillSidebar() {
  const user = App.getUser();
  document.getElementById('sideAvatar').textContent = (user.name || 'م').trim().charAt(0);
  document.getElementById('sideName').textContent = user.name || 'مسافر';
  document.getElementById('sideEmail').textContent = user.email || '';
}

// التنقل بين الأقسام
function setupPanels() {
  const buttons = document.querySelectorAll('.profile-nav button[data-panel]');
  buttons.forEach(function (btn) {
    btn.addEventListener('click', function () {
      buttons.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
      document.querySelectorAll('.profile-panel').forEach(function (p) {
        p.hidden = p.id !== 'panel-' + btn.getAttribute('data-panel');
      });
    });
  });
}

// نموذج المعلومات الشخصية
function setupInfoForm() {
  const user = App.getUser();
  document.getElementById('pfName').value = user.name || '';
  document.getElementById('pfEmail').value = user.email || '';
  document.getElementById('pfPhone').value = user.phone || '';

  const cities = ['الجزائر العاصمة', 'وهران', 'قسنطينة', 'عنابة', 'سطيف', 'بجاية', 'تلمسان', 'سيدي بلعباس',
    'البليدة', 'تيزي وزو', 'بسكرة', 'سكيكدة', 'باتنة', 'الشلف', 'مستغانم', 'جيجل', 'البويرة', 'المدية',
    'تبسة', 'الجلفة', 'الأغواط', 'غرداية', 'ورقلة', 'ولاية أخرى'];
  const select = document.getElementById('pfWilaya');
  select.innerHTML = '<option value="">اختر الولاية</option>' + cities.map(function (c) {
    return '<option value="' + c + '"' + (c === user.wilaya ? ' selected' : '') + '>' + c + '</option>';
  }).join('');

  document.getElementById('infoForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const name = document.getElementById('pfName').value.trim();
    const email = document.getElementById('pfEmail').value.trim();
    const phone = document.getElementById('pfPhone').value.replace(/[\s.-]/g, '');
    let valid = true;

    if (name.length < 3) { showError('pfName', 'pfNameError', 'يرجى إدخال الاسم الكامل.'); valid = false; } else showError('pfName', 'pfNameError', '');
    if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { showError('pfEmail', 'pfEmailError', 'يرجى إدخال بريد إلكتروني صحيح.'); valid = false; } else showError('pfEmail', 'pfEmailError', '');
    if (phone && !/^(0|\+213|00213)[567]\d{8}$/.test(phone)) { showError('pfPhone', 'pfPhoneError', 'أدخل رقماً جزائرياً صحيحاً مثل 0555123456.'); valid = false; } else showError('pfPhone', 'pfPhoneError', '');
    if (!valid) return;

    try {
      const data = await profileRequest({ action: 'update_profile', name: name, email: email, phone: phone, city: select.value });
      if (!data) return;
      App.setUser(data.user); fillSidebar();
      App.toast('تم حفظ بياناتك على الخادم.', 'success');
    } catch (error) { App.toast(error.message, 'error'); }
  });
}

// التفضيلات
function setupPrefs() {
  let prefs = { type: 'all', reminders: true, offers: false };
  try { prefs = Object.assign(prefs, JSON.parse(localStorage.getItem(PREFS_KEY)) || {}); } catch (e) { /* تجاهل */ }

  document.getElementById('pfDefaultType').value = prefs.type;
  document.getElementById('prefReminders').checked = prefs.reminders;
  document.getElementById('prefOffers').checked = prefs.offers;

  document.getElementById('savePrefs').addEventListener('click', function () {
    const next = {
      type: document.getElementById('pfDefaultType').value,
      reminders: document.getElementById('prefReminders').checked,
      offers: document.getElementById('prefOffers').checked
    };
    try { localStorage.setItem(PREFS_KEY, JSON.stringify(next)); } catch (e) { /* تجاهل */ }
    App.toast('تم حفظ التفضيلات.', 'success');
  });
}

// تغيير كلمة المرور عبر الخادم؛ تبطل الجلسات والروابط القديمة.
function setupPasswordForm() {
  document.getElementById('passwordForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    const current = document.getElementById('pwCurrent').value;
    const next = document.getElementById('pwNew').value;
    const confirm = document.getElementById('pwConfirm').value;
    let valid = true;

    if (!current) { showError('pwCurrent', 'pwCurrentError', 'أدخل كلمة المرور الحالية.'); valid = false; } else showError('pwCurrent', 'pwCurrentError', '');
    if (next.length < 8 || next.length > 72) { showError('pwNew', 'pwNewError', 'يجب أن تكون بين 8 و72 حرفاً.'); valid = false; } else showError('pwNew', 'pwNewError', '');
    if (confirm !== next || !confirm) { showError('pwConfirm', 'pwConfirmError', 'كلمتا المرور غير متطابقتين.'); valid = false; } else showError('pwConfirm', 'pwConfirmError', '');
    if (!valid) return;

    try {
      const data = await profileRequest({ action: 'change_password', current: current, next: next });
      if (!data) return;
      e.target.reset();
      App.toast('تم تغيير كلمة المرور وإبطال الروابط والجلسات القديمة.', 'success');
    } catch (error) { showError('pwCurrent', 'pwCurrentError', error.message); }
  });
}
