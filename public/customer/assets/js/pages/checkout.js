// ===== سكربت صفحة بيانات الركاب وتأكيد الحجز =====

// رسوم الخدمة لكل تذكرة (قيمة تجريبية)
const SERVICE_FEE = 50;

// إعدادات لوحة المدير (إن وُجدت): نسبة رسوم الخدمة ووسائل الدفع المفعّلة
function adminSettings() {
  if (window.TransitNetwork && window.TransitNetwork.settings) return window.TransitNetwork.settings;
  try { return JSON.parse(localStorage.getItem('transport-settings')) || null; } catch (e) { return null; }
}
const PAY_METHODS = {
  cash: { label: 'الدفع عند المحطة', note: 'تدفع نقداً في المحطة قبل الانطلاق بساعتين على الأقل، وإلا قد يُلغى الحجز.' },
  cib: { label: 'بطاقة CIB', note: 'دفع إلكتروني تجريبي، يتطلب تأكيد الاستلام من الإدارة.' },
  edahabia: { label: 'البطاقة الذهبية', note: 'دفع إلكتروني تجريبي، يتطلب تأكيد الاستلام من الإدارة.' }
};
function enabledMethods() {
  const s = adminSettings(), flags = (s && s.payments) || { cash: true, cib: true, edahabia: true };
  const list = Object.keys(PAY_METHODS).filter(function (k) { return flags[k]; });
  return list.length ? list : ['cash'];
}
document.addEventListener('DOMContentLoaded', async function () {
  await App.ready;
  if (!App.requireAuth()) return;

  App.renderStepper(document.getElementById('stepper'), 3);
  const draft = App.draft.get();
  const content = document.getElementById('checkoutContent');

  // لا توجد مسودة حجز
  if (!draft || !draft.trip || !draft.seats || !draft.seats.length) {
    content.innerHTML = '<div class="card empty-state">' +
      '<span class="empty-state__icon">' + App.icon('ticket', 30) + '</span>' +
      '<h2>لا توجد رحلة قيد الحجز</h2>' +
      '<p>ابدأ بالبحث عن رحلة واختيار مقعدك.</p>' +
      '<a class="btn btn--primary" href="' + App.url('customer/pages/home/') + '">البحث عن رحلة</a></div>';
    return;
  }
  render(draft);
});

// بناء الصفحة
function render(draft) {
  const trip = draft.trip;
  const seats = draft.seats;
  const user = App.getUser() || {};
  const cfg = Data.TYPES[trip.type];
  const subtotal = trip.price * seats.length;
  const cfgSettings = adminSettings();
  // نسبة مئوية من المدير إن وُجدت، وإلا رسم ثابت لكل تذكرة
  const fee = cfgSettings && typeof cfgSettings.serviceFee === 'number' ? Math.round(subtotal * cfgSettings.serviceFee) / 100 : SERVICE_FEE * seats.length;
  const total = subtotal + fee;

  const passengers = seats.map(function (seat, i) {
    return '<article class="card passenger-card">' +
      '<div class="passenger-card__head"><h3>الراكب ' + (i + 1) + '</h3><span class="badge badge--teal">مقعد ' + seat + '</span></div>' +
      '<div class="form-grid">' +
        '<div class="form-field span-2"><label for="pname' + i + '">الاسم الكامل (كما في بطاقة الهوية)</label>' +
          '<input type="text" id="pname' + i + '" data-passenger="' + i + '" autocomplete="off" value="' + (i === 0 ? App.esc(user.name || '') : '') + '">' +
          '<span class="field-error" id="pnameError' + i + '" role="alert"></span></div>' +
      '</div></article>';
  }).join('');

  document.getElementById('checkoutContent').innerHTML =
    '<div class="split">' +
      '<form class="stack" id="checkoutForm" novalidate>' +

        '<section aria-labelledby="paxTitle"><h2 class="panel-title" id="paxTitle">بيانات الركاب</h2>' + passengers + '</section>' +

        // بيانات الاتصال
        '<section class="card card--pad" aria-labelledby="contactTitle">' +
          '<h2 class="panel-title" id="contactTitle">بيانات الاتصال</h2>' +
          '<div class="form-grid">' +
            '<div class="form-field"><label for="cPhone">رقم الهاتف</label>' +
              '<input type="tel" id="cPhone" inputmode="tel" autocomplete="tel" placeholder="05 55 00 00 00" value="' + App.esc(user.phone || '') + '">' +
              '<span class="field-error" id="cPhoneError" role="alert"></span></div>' +
            '<div class="form-field"><label for="cEmail">البريد الإلكتروني</label>' +
              '<input type="email" id="cEmail" autocomplete="email" placeholder="example@email.com" value="' + App.esc(user.email || '') + '" style="direction:ltr;text-align:right">' +
              '<span class="field-error" id="cEmailError" role="alert"></span></div>' +
          '</div>' +
        '</section>' +

        // طريقة الدفع
        '<section class="card card--pad" aria-labelledby="payTitle">' +
          '<h2 class="panel-title" id="payTitle">طريقة الدفع</h2>' +
          '<div class="pay-options">' +
            enabledMethods().map(function (k, i) {
              return '<label class="pay-option"><input type="radio" name="pay" value="' + k + '"' + (i === 0 ? ' checked' : '') + '>' +
                '<span><strong>' + PAY_METHODS[k].label + '</strong><small>' + PAY_METHODS[k].note + '</small></span></label>';
            }).join('') +
          '</div>' +
          '<div id="cardBox" class="notice" style="margin-top:14px" hidden>' + App.icon('info', 18) +
            '<span>الدفع الإلكتروني تجريبي: يبقى الحجز غير مؤكد الدفع حتى يتحقق المدير من مرجع العملية. لا تُدخل أي بيانات بطاقة في هذه الصفحة.</span></div>' +
          '<div class="notice" style="margin-top:16px">' + App.icon('info', 18) +
            '<span>نسخة تجريبية: لا يوجد بوابة دفع فعلية ولا تُؤخذ أموال. الدفع النقدي يُستلم في المحطة، والإلكتروني يُؤكَّد من الإدارة.</span></div>' +
        '</section>' +

        '<label class="check"><input type="checkbox" id="agree"><span>أوافق على <a href="' + App.url('customer/pages/terms/') + '" target="_blank" rel="noopener">شروط الحجز وسياسة الإلغاء</a>.</span></label>' +
        '<span class="field-error" id="agreeError" role="alert"></span>' +
      '</form>' +

      // ملخص الحجز
      '<aside class="side-sticky"><div class="card card--pad">' +
        '<h2 class="panel-title">ملخص الحجز</h2>' +
        '<div class="summary-route">' + App.esc(App.cityName(trip.from)) + App.icon('arrow', 18) + App.esc(App.cityName(trip.to)) + '</div>' +
        '<p class="muted" style="font-size:.9rem">' + cfg.label + ' · ' + App.esc(trip.operator) + '</p>' +
        '<p class="muted" style="font-size:.9rem;margin-bottom:12px">' + App.formatDate(trip.date) + ' · ' + App.time(trip.depart) + '</p>' +
        '<div class="summary-list">' +
          '<div class="summary-row"><span>المقاعد</span><span>' + App.seatTags(seats) + '</span></div>' +
          '<div class="summary-row"><span>' + seats.length + ' × ' + App.price(trip.price) + '</span><span>' + App.price(subtotal) + '</span></div>' +
          '<div class="summary-row"><span>رسوم الخدمة</span><span>' + App.price(fee) + '</span></div>' +
        '</div>' +
        '<div class="summary-total"><span>الإجمالي</span><strong>' + App.price(total) + '</strong></div>' +
        '<button type="button" class="btn btn--primary btn--lg btn--block" id="confirmBtn">تأكيد الحجز</button>' +
        '<a class="btn btn--outline btn--block" style="margin-top:10px" href="' + App.url('customer/pages/trip/?from=' + trip.from + '&to=' + trip.to + '&date=' + trip.date + '&id=' + trip.id + '&pax=' + seats.length) + '">تعديل المقاعد</a>' +
      '</div></aside>' +
    '</div>';

  document.getElementById('confirmBtn').addEventListener('click', function () { confirmBooking(draft, fee, total); });

  // إظهار حقول البطاقة عند اختيار CIB أو الذهبية، وتنسيق الإدخال
  const cardBox = document.getElementById('cardBox');
  const syncCard = function () { cardBox.hidden = document.querySelector('input[name=pay]:checked').value === 'cash'; };
  document.querySelectorAll('input[name=pay]').forEach(function (r) { r.addEventListener('change', syncCard); });
  syncCard();
  document.getElementById('checkoutForm').addEventListener('submit', function (e) { e.preventDefault(); });
}

// عرض خطأ حقل
function fieldError(inputId, errorId, message) {
  document.getElementById(errorId).textContent = message;
  document.getElementById(inputId).classList.toggle('is-invalid', Boolean(message));
}

// التحقق وإنشاء الحجز
async function confirmBooking(draft, fee, total) {
  let valid = true;
  const passengers = [];

  draft.seats.forEach(function (seat, i) {
    const name = document.getElementById('pname' + i).value.trim();
    if (name.length < 3) { fieldError('pname' + i, 'pnameError' + i, 'يرجى إدخال اسم الراكب كاملاً.'); valid = false; }
    else { fieldError('pname' + i, 'pnameError' + i, ''); passengers.push({ name: name, seat: seat }); }
  });

  const phone = document.getElementById('cPhone').value.replace(/[\s.-]/g, '');
  if (!/^(0|\+213|00213)[567]\d{8}$/.test(phone)) { fieldError('cPhone', 'cPhoneError', 'أدخل رقماً جزائرياً صحيحاً مثل 0555123456.'); valid = false; }
  else fieldError('cPhone', 'cPhoneError', '');

  const email = document.getElementById('cEmail').value.trim();
  if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { fieldError('cEmail', 'cEmailError', 'صيغة البريد الإلكتروني غير صحيحة.'); valid = false; }
  else fieldError('cEmail', 'cEmailError', '');

  // لا تُجمع بيانات البطاقة؛ الدفع الإلكتروني يتطلب تأكيداً إدارياً لاحقاً.
  const method = document.querySelector('input[name=pay]:checked').value;

  const agree = document.getElementById('agree');
  document.getElementById('agreeError').textContent = agree.checked ? '' : 'يجب الموافقة على الشروط لإتمام الحجز.';
  if (!agree.checked) valid = false;

  if (!valid) {
    const firstBad = document.querySelector('.is-invalid');
    if (firstBad) firstBad.focus();
    return;
  }

  // التحقق الأخير: قد يكون مقعد حُجز (أو أُلغيت الرحلة) منذ اختيارك له
  try { await App.refreshNetwork(); } catch(e) { App.toast(e.message,'error'); return; }
  const t = draft.trip;
  const fresh = Data.getTrip(t.from, t.to, t.date, t.id);
  const lost = !fresh || draft.seats.some(function (n) { return fresh.occupied.indexOf(n) !== -1; });
  if (lost) {
    App.draft.clear();
    App.toast(fresh ? 'حُجز أحد مقاعدك للتو. اختر مقاعد أخرى.' : 'هذه الرحلة لم تعد متاحة.', 'error');
    setTimeout(function () {
      window.location.href = fresh
        ? App.url('customer/pages/trip/?from=' + t.from + '&to=' + t.to + '&date=' + t.date + '&id=' + encodeURIComponent(t.id) + '&pax=' + draft.seats.length)
        : App.url('customer/pages/search/?from=' + t.from + '&to=' + t.to + '&date=' + t.date);
    }, 1400);
    return;
  }

  // No reference, price, status or payment state is trusted from this browser.
  const booking = {
    trip: draft.trip,
    seats: draft.seats,
    passengers: passengers,
    contact: { phone: phone, email: email },
    payment: method
  };
  let saved;
  try { saved = await App.addBooking(booking); } catch(e) { App.toast(e.message,'error'); return; }
  App.draft.clear();
  window.location.href = App.url('customer/pages/confirmation/?ref=' + encodeURIComponent(saved.ref));
}
