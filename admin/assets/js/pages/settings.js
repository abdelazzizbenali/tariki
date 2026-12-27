/* Platform settings and staff accounts, persisted through management.php. */
(async function () {
  await DB.load();
  if (!Layout.init('settings')) return;
  const $ = id => document.getElementById(id);
  const PAYMENTS = { cib: 'بطاقة CIB', edahabia: 'الذهبية (بريد الجزائر)', cash: 'الدفع عند المحطة' };
  const stored = DB.get('settings');
  const s = Object.assign({ serviceFee: 3, cancelPolicy: 'flexible', cancelWindowHours: 24, payments: {} }, Array.isArray(stored) ? {} : stored);
  $('fee').value = s.serviceFee; $('window').value = s.cancelWindowHours; $('policy').value = s.cancelPolicy;
  $('pay-list').innerHTML = Object.keys(PAYMENTS).map(k => '<label><input type="checkbox" data-pay="' + k + '"' + (s.payments && s.payments[k] ? ' checked' : '') + '> ' + PAYMENTS[k] + '</label>').join('');

  function renderLog() {
    const log = DB.get('log').slice(0, 15);
    $('log-list').innerHTML = log.length ? log.map(l => '<div class="log-item"><strong>' + UI.esc(l.admin) + '</strong> — ' + UI.esc(l.text) + '<br><span class="muted">' + UI.dateTime(l.at) + '</span></div>').join('') : '<div class="state-box">لا توجد عمليات مسجّلة بعد.</div>';
  }
  function renderStaff() {
    const list = DB.get('staffAccounts');
    $('staff-list').innerHTML = list.length ? list.map(x => '<div class="log-item"><strong>' + UI.esc(x.name) + '</strong> — ' + UI.esc(x.role === 'admin' ? 'مدير' : 'محطة ' + (x.city || '')) + '<br><span class="ltr">' + UI.esc(x.email) + '</span> · ' + (x.active ? (x.accountActive ? 'مفعّل' : 'بانتظار التفعيل') : 'موقوف') + '</div>').join('') : '<div class="state-box">لا توجد حسابات موظفين.</div>';
  }
  renderLog(); renderStaff();

  $('settings-form').addEventListener('submit', async e => {
    e.preventDefault();
    const fee = Number($('fee').value), win = $('window').value;
    $('fee-error').textContent = $('fee').value !== '' && Number.isFinite(fee) && fee >= 0 && fee <= 20 ? '' : 'أدخل نسبة بين 0 و20.';
    $('window-error').textContent = win !== '' && Number.isInteger(Number(win)) && Number(win) >= 0 && Number(win) <= 720 ? '' : 'أدخل عدد ساعات صحيحاً بين 0 و720.';
    if ($('fee-error').textContent || $('window-error').textContent) return;
    const payments = {}; document.querySelectorAll('[data-pay]').forEach(c => payments[c.dataset.pay] = c.checked);
    const next = { serviceFee: fee, cancelPolicy: $('policy').value, cancelWindowHours: Number(win), payments };
    try {
      await DB.set('settings', next); renderLog(); UI.toast('تم حفظ الإعدادات.');
    } catch (error) { UI.toast(error.message || 'تعذر حفظ الإعدادات.', 'error'); }
  });

  $('staff-form').addEventListener('submit', async e => {
    e.preventDefault();
    const input = { name: $('staff-name').value.trim(), email: $('staff-email').value.trim().toLowerCase(), role: $('staff-role').value, city: $('staff-city').value, active: true };
    if (input.name.length < 3 || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(input.email) || (input.role === 'station' && !input.city)) {
      UI.toast('أكمل اسم الموظف وبريده ومدينة المحطة.', 'error'); return;
    }
    try {
      // Reuse a pending fixture/account when the administrator enters its email;
      // this also provides the first-activation path for station accounts.
      const existing = DB.get('staffAccounts').find(x => x.email === input.email);
      if (existing) input.id = existing.id;
      const data = await DB.staffAccount(input);
      await DB.load(); renderStaff(); renderLog(); e.target.reset();
      UI.toast(data.activation ? 'تم إنشاء الحساب؛ لم يتم إرسال رسالة تفعيل.' : 'تم حفظ حساب الموظف.');
    } catch (error) { UI.toast(error.message || 'تعذر إنشاء حساب الموظف.', 'error'); }
  });
})();
