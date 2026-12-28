/* Platform settings and staff accounts, persisted through management.php. */
(async function () {
  await DB.load();
  if (!Layout.init('settings')) return;
  const $ = id => document.getElementById(id);
  let activationPanel = null;
  let recoveryLinkPanel = null;

  function ensureActivationPanel() {
    if (activationPanel) return activationPanel;
    activationPanel = document.createElement('div');
    activationPanel.id = 'activation-panel';
    activationPanel.className = 'block';
    activationPanel.hidden = true;
    activationPanel.innerHTML =
      '<h3>رابط التفعيل لمرة واحدة</h3>' +
      '<p class="muted">انسخ الرابط وأرسله إلى صاحب الحساب. لا يُحفظ الرابط في المتصفح.</p>' +
      '<div class="field"><label for="activation-url">رابط التفعيل</label>' +
      '<input id="activation-url" class="ltr" readonly autocomplete="off" spellcheck="false"></div>' +
      '<div class="drawer-actions"><button type="button" class="btn" id="copy-activation">نسخ الرابط</button>' +
      '<button type="button" class="btn btn-outline" id="close-activation">إغلاق</button></div>';
    $('staff-list').parentNode.insertBefore(activationPanel, $('staff-list'));
    $('copy-activation').addEventListener('click', copyActivation);
    $('close-activation').addEventListener('click', hideActivation);
    return activationPanel;
  }
  function showActivation(data) {
    const link = data && data.activation && data.activation.link;
    if (typeof link !== 'string' || !link) return false;
    ensureActivationPanel();
    $('activation-url').value = link;
    activationPanel.hidden = false;
    return true;
  }
  function hideActivation() {
    if (!activationPanel) return;
    activationPanel.hidden = true;
    $('activation-url').value = '';
  }
  function ensureRecoveryLinkPanel() {
    if (recoveryLinkPanel) return recoveryLinkPanel;
    recoveryLinkPanel = document.createElement('div');
    recoveryLinkPanel.id = 'recovery-link-panel';
    recoveryLinkPanel.className = 'block';
    recoveryLinkPanel.hidden = true;
    recoveryLinkPanel.innerHTML =
      '<h3>رابط استعادة لمرة واحدة</h3>' +
      '<p class="muted">انسخ الرابط وأرسله إلى صاحب الطلب يدوياً. لا يحفظ المتصفح الرابط، ولا يظهر للعميل في صفحة الاستعادة.</p>' +
      '<div class="field"><label for="recovery-url">رابط الاستعادة</label>' +
      '<input id="recovery-url" class="ltr" readonly autocomplete="off" spellcheck="false"></div>' +
      '<div class="drawer-actions"><button type="button" class="btn" id="copy-recovery">نسخ الرابط</button>' +
      '<button type="button" class="btn btn-outline" id="close-recovery">إغلاق</button></div>';
    $('recovery-list').insertAdjacentElement('afterend', recoveryLinkPanel);
    $('copy-recovery').addEventListener('click', copyRecoveryLink);
    $('close-recovery').addEventListener('click', hideRecoveryLink);
    return recoveryLinkPanel;
  }
  function showRecoveryLink(data) {
    const link = data && data.recovery && data.recovery.link;
    if (typeof link !== 'string' || !link) return false;
    ensureRecoveryLinkPanel();
    $('recovery-url').value = link;
    recoveryLinkPanel.hidden = false;
    return true;
  }
  function hideRecoveryLink() {
    if (!recoveryLinkPanel) return;
    recoveryLinkPanel.hidden = true;
    $('recovery-url').value = '';
  }
  async function copyRecoveryLink() {
    const input = $('recovery-url');
    if (!input.value) return;
    input.focus(); input.select();
    let copied = false;
    try {
      if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
        await window.navigator.clipboard.writeText(input.value); copied = true;
      } else if (document.execCommand) {
        copied = document.execCommand('copy');
      }
    } catch (error) { copied = false; }
    UI.toast(copied ? 'تم نسخ رابط الاستعادة.' : 'تم تحديد الرابط؛ انسخه يدوياً.', copied ? '' : 'error');
  }

  const RECOVERY_STATUS = {
    pending: ['بانتظار المراجعة', 'amber'],
    accepted: ['تم القبول', 'green'],
    declined: ['مرفوض', 'red']
  };
  function recoveryDate(value) { return value ? UI.dateTime(value) : '—'; }
  function renderRecovery() {
    const list = DB.get('recoveryRequests');
    $('recovery-list').innerHTML = list.length ? list.map(x => {
      const status = RECOVERY_STATUS[x.status] || RECOVERY_STATUS.pending;
      const pending = x.status === 'pending';
      const accepted = x.status === 'accepted';
      const actions = pending
        ? '<button type="button" class="btn" data-recovery-review="accept" data-request-id="' + UI.esc(x.id) + '">قبول وإصدار رابط</button>' +
          '<button type="button" class="btn btn-danger" data-recovery-review="decline" data-request-id="' + UI.esc(x.id) + '">رفض</button>'
        : accepted
          ? '<button type="button" class="btn btn-outline" data-recovery-review="accept" data-request-id="' + UI.esc(x.id) + '">إصدار رابط جديد</button>' : '';
      const matched = Boolean(x.accountId && x.accountType);
      const identity = matched
        ? UI.esc(x.accountName || x.email) + (x.accountRole ? ' · ' + UI.esc(x.accountRole) : '') : 'لم يتم ربطه بحساب واحد مؤكد';
      const reviewed = x.reviewedAt ? '<br><span class="muted">تمت المراجعة: ' + UI.esc(recoveryDate(x.reviewedAt)) + (x.reviewedByName ? ' بواسطة ' + UI.esc(x.reviewedByName) : '') + '</span>' : '';
      const note = x.reviewNote ? '<br><span class="muted">ملاحظة: ' + UI.esc(x.reviewNote) + '</span>' : '';
      return '<div class="log-item"><strong>' + UI.esc(x.reference || x.email) + '</strong> — <span class="ltr">' + UI.esc(x.email) + '</span><br>' +
        '<span class="muted">المقدم: ' + identity + '</span><br><span class="muted">أُرسل: ' + UI.esc(recoveryDate(x.createdAt)) + '</span> ' +
        '<span class="badge badge-' + status[1] + '">' + UI.esc(status[0]) + '</span>' + reviewed + note +
        (actions ? '<div class="drawer-actions">' + actions + '</div>' : '') + '</div>';
    }).join('') : '<div class="state-box">لا توجد طلبات استعادة.</div>';
  }

  async function refreshStaffAfterActivation() {
    try {
      await DB.load();
      renderStaff();
      renderLog();
      return true;
    } catch (error) {
      // The issued link is still valid. Keep it visible instead of replacing a
      // successful response with a misleading activation error.
      return false;
    }
  }
  async function copyActivation() {
    const input = $('activation-url');
    if (!input.value) return;
    input.focus(); input.select();
    let copied = false;
    try {
      if (window.navigator.clipboard && window.navigator.clipboard.writeText) {
        await window.navigator.clipboard.writeText(input.value); copied = true;
      } else if (document.execCommand) {
        copied = document.execCommand('copy');
      }
    } catch (error) { copied = false; }
    UI.toast(copied ? 'تم نسخ رابط التفعيل.' : 'تم تحديد الرابط؛ انسخه يدوياً.', copied ? '' : 'error');
  }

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
    $('staff-list').innerHTML = list.length ? list.map(x => {
      const status = x.active ? (x.accountActive ? 'مفعّل' : 'بانتظار التفعيل') : 'موقوف';
      const activation = x.active && !x.accountActive ?
        '<button type="button" class="btn btn-outline" data-issue-activation="' + UI.esc(x.id) + '">إنشاء رابط التفعيل</button>' : '';
      return '<div class="log-item"><strong>' + UI.esc(x.name) + '</strong> — ' + UI.esc(x.role === 'admin' ? 'مدير' : 'محطة ' + (x.city || '')) + '<br><span class="ltr">' + UI.esc(x.email) + '</span> · ' + status + (activation ? '<br>' + activation : '') + '</div>';
    }).join('') : '<div class="state-box">لا توجد حسابات موظفين.</div>';
  }
  renderLog(); renderStaff(); renderRecovery();

  $('recovery-list').addEventListener('click', async event => {
    const button = event.target.closest('[data-recovery-review]');
    if (!button) return;
    const request = DB.get('recoveryRequests').find(x => x.id === button.dataset.requestId);
    if (!request) return;
    const decision = button.dataset.recoveryReview;
    if (!['accept', 'decline'].includes(decision)) return;
    const declining = decision === 'decline';
    const confirmation = await UI.confirm({
      title: declining ? 'رفض طلب الاستعادة' : 'قبول طلب الاستعادة',
      message: declining
        ? 'سيظهر الطلب للعميل كمرفوض. اكتب سبباً للمراجعة.'
        : 'سيُصدر رابط استعادة لمرة واحدة فقط. انسخه من هذه الواجهة وسلمه إلى ' + request.email + ' يدوياً؛ لا يتم إرسال بريد إلكتروني.',
      reasonLabel: declining ? 'سبب الرفض' : '',
      confirmText: declining ? 'تأكيد الرفض' : 'قبول وإصدار الرابط',
      danger: declining
    });
    if (!confirmation.ok) return;
    hideRecoveryLink();
    document.querySelectorAll('[data-recovery-review]').forEach(b => {
      if (b.dataset.requestId === request.id) b.disabled = true;
    });
    try {
      const data = await DB.reviewRecovery(request.id, decision, confirmation.reason || '');
      const hasLink = showRecoveryLink(data);
      let refreshed = false;
      try {
        await DB.load();
        renderRecovery(); renderLog();
        refreshed = true;
      } catch (error) {
        renderRecovery();
      }
      if (decision === 'decline') {
        UI.toast(refreshed ? 'تم رفض الطلب.' : 'تم رفض الطلب، لكن تحديث القائمة فشل.', refreshed ? '' : 'error');
      } else if (hasLink) {
        UI.toast(refreshed ? 'تم قبول الطلب؛ انسخ رابط الاستعادة يدوياً.' : 'تم قبول الطلب والرابط، لكن تحديث القائمة فشل.', refreshed ? '' : 'error');
      } else {
        throw new Error('لم يعد الخادم رابط الاستعادة.');
      }
    } catch (error) {
      UI.toast(error.message || 'تعذر مراجعة طلب الاستعادة.', 'error');
    } finally {
      document.querySelectorAll('[data-recovery-review]').forEach(b => {
        if (b.dataset.requestId === request.id) b.disabled = false;
      });
    }
  });

  $('staff-list').addEventListener('click', async event => {
    const button = event.target.closest('[data-issue-activation]');
    if (!button) return;
    const account = DB.get('staffAccounts').find(x => x.id === button.dataset.issueActivation);
    if (!account) return;
    hideActivation();
    button.disabled = true;
    try {
      const data = await DB.issueActivation({ accountType: 'staff', id: account.id, email: account.email });
      if (!showActivation(data)) throw new Error('لم يعد الخادم رابط تفعيل.');
      const refreshed = await refreshStaffAfterActivation();
      UI.toast(refreshed ? 'تم إنشاء رابط التفعيل لمرة واحدة.' : 'تم إنشاء الرابط، لكن تحديث القائمة فشل.', refreshed ? '' : 'error');
    } catch (error) {
      UI.toast(error.message || 'تعذر إنشاء رابط التفعيل.', 'error');
    } finally {
      button.disabled = false;
    }
  });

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
    hideActivation();
    try {
      // Reuse a pending fixture/account when the administrator enters its email;
      // this also provides the first-activation path for station accounts.
      const existing = DB.get('staffAccounts').find(x => x.email === input.email);
      if (existing) input.id = existing.id;
      const data = await DB.staffAccount(input);
      const hasActivation = showActivation(data);
      e.target.reset();
      const refreshed = await refreshStaffAfterActivation();
      if (hasActivation) {
        UI.toast(refreshed ? 'تم إنشاء الحساب؛ انسخ رابط التفعيل أدناه.' : 'تم إنشاء الحساب والرابط، لكن تحديث القائمة فشل.', refreshed ? '' : 'error');
      } else if (!refreshed) {
        UI.toast('تم حفظ حساب الموظف، لكن تحديث القائمة فشل.', 'error');
      } else {
        UI.toast('تم حفظ حساب الموظف.');
      }
    } catch (error) { UI.toast(error.message || 'تعذر إنشاء حساب الموظف.', 'error'); }
  });
})();
