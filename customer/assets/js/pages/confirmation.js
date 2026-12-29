// ===== سكربت صفحة تأكيد الحجز والدفع =====

const CONFIRMATION_PAYMENT_LABELS = {
  cash: 'الدفع عند المحطة',
  cib: 'بطاقة CIB',
  edahabia: 'البطاقة الذهبية'
};

function confirmationTimestamp(value) {
  if (!value) return '—';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return String(value);
  return date.toLocaleString('ar-DZ-u-nu-latn', {
    year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit',
    timeZone: 'Africa/Algiers'
  });
}

function confirmationDetail(label, value) {
  return '<div><dt>' + App.esc(label) + '</dt><dd>' + App.esc(value) + '</dd></div>';
}

function confirmationPaymentPanel(booking) {
  const method = CONFIRMATION_PAYMENT_LABELS[booking.payment] || CONFIRMATION_PAYMENT_LABELS.cash;
  const paid = booking.paymentStatus === 'paid';

  if (booking.payment === 'cash') {
    return '<section class="card card--pad payment-panel" aria-labelledby="paymentTitle">' +
      '<h2 id="paymentTitle">الدفع عند المحطة</h2>' +
      '<p>جهّز مبلغ <strong>' + App.esc(App.price(booking.total)) + '</strong> نقداً قبل الصعود.</p>' +
      '</section>';
  }

  if (paid) {
    const rows = [
      ['طريقة الدفع', method],
      ['حالة الدفع', 'مدفوع'],
      ['مرجع العملية', booking.paymentReference || '—'],
      ['آخر أرقام البطاقة', booking.paymentCardLast4 ? '•••• ' + booking.paymentCardLast4 : '—'],
      ['تاريخ الدفع', confirmationTimestamp(booking.paidAt)]
    ];
    return '<section class="card card--pad payment-panel payment-panel--paid" aria-labelledby="paymentTitle">' +
      '<div class="payment-success-head">' + App.icon('check', 24) + '<h2 id="paymentTitle">تم إتمام الدفع</h2></div>' +
      '<dl class="payment-details">' + rows.map(function (row) { return confirmationDetail(row[0], row[1]); }).join('') + '</dl>' +
      '</section>';
  }

  return '<section class="card card--pad payment-panel" aria-labelledby="paymentTitle">' +
    '<h2 id="paymentTitle">إتمام الدفع</h2>' +
    '<p>اخترت ' + App.esc(method) + '. أدخل رقم البطاقة لتأكيد الدفع وإضافة العملية إلى حسابك.</p>' +
    '<form id="paymentForm" class="payment-form" novalidate>' +
      '<div class="form-field"><label for="cardNumber">رقم البطاقة</label>' +
        '<input type="text" id="cardNumber" name="cardNumber" inputmode="numeric" autocomplete="cc-number" placeholder="أدخل رقم البطاقة" required dir="ltr">' +
        '<small class="muted">أدخل الرقم كما يظهر على البطاقة.</small></div>' +
      '<span class="field-error" id="paymentError" role="alert"></span>' +
      '<button type="submit" class="btn btn--primary" id="payNowBtn">' + App.icon('wallet', 18) + ' تأكيد الدفع · ' + App.esc(App.price(booking.total)) + '</button>' +
    '</form>' +
    '</section>';
}

function renderConfirmation(booking) {
  const content = document.getElementById('confirmContent');
  const paidElectronic = booking.payment !== 'cash' && booking.paymentStatus === 'paid';
  const notice = booking.payment === 'cash'
    ? 'الدفع عند المحطة: جهّز مبلغ ' + App.price(booking.total) + ' نقداً.'
    : paidElectronic
      ? 'تم تسجيل الدفع بنجاح، وتظهر تفاصيل العملية أسفل التذكرة.'
      : 'أكمل بيانات البطاقة في القسم التالي لإتمام الدفع.';

  content.innerHTML =
    '<div class="success-head">' +
      '<span class="success-head__icon">' + App.icon('check', 34) + '</span>' +
      '<h1>تم تأكيد حجزك</h1>' +
      '<p>رقم الحجز <strong dir="ltr">' + App.esc(booking.ref) + '</strong>. احتفظ بالتذكرة وأبرزها عند الصعود.</p>' +
    '</div>' +
    App.ticketHtml(booking, { showPayment: false }) +
    '<div class="notice confirmation-notice" style="margin-top:18px">' + App.icon('info', 18) +
      '<span>' + App.esc(notice) + '</span></div>' +
    confirmationPaymentPanel(booking) +
    '<div class="actions-row">' +
      '<button type="button" class="btn btn--outline" id="printBtn">' + App.icon('print', 18) + ' طباعة التذكرة</button>' +
      '<a class="btn btn--outline" href="' + App.esc(App.ticketUrl(booking.ref)) + '">' + App.icon('ticket', 18) + ' التذكرة الإلكترونية</a>' +
      '<a class="btn btn--primary" href="' + App.url('customer/bookings.html') + '">' + App.icon('ticket', 18) + ' عرض حجوزاتي</a>' +
      '<a class="btn btn--outline" href="' + App.url('customer/home.html') + '">حجز رحلة أخرى</a>' +
    '</div>';

  document.getElementById('printBtn').addEventListener('click', function () { window.print(); });

  const form = document.getElementById('paymentForm');
  if (!form) return;
  const cardInput = document.getElementById('cardNumber');
  const error = document.getElementById('paymentError');
  const button = document.getElementById('payNowBtn');
  const buttonContent = button.innerHTML;

  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    const cardNumber = cardInput.value.trim();
    error.textContent = '';
    cardInput.classList.remove('is-invalid');
    if (!cardNumber) {
      error.textContent = 'أدخل رقم البطاقة.';
      cardInput.classList.add('is-invalid');
      cardInput.focus();
      return;
    }

    button.disabled = true;
    button.textContent = 'جارٍ تأكيد الدفع...';
    try {
      const updated = await App.payBooking(booking.ref, cardNumber);
      cardInput.value = '';
      renderConfirmation(updated);
      App.toast('تم تسجيل الدفع بنجاح.', 'success');
    } catch (e) {
      error.textContent = e.message || 'تعذر إتمام الدفع.';
      button.disabled = false;
      button.innerHTML = buttonContent;
    }
  });
}

document.addEventListener('DOMContentLoaded', async function () {
  await App.ready;
  if (!App.requireAuth()) return;

  App.renderStepper(document.getElementById('stepper'), 4);
  const ref = App.params().get('ref');
  const booking = ref ? App.getBooking(ref) : null;
  const content = document.getElementById('confirmContent');

  if (!booking) {
    content.innerHTML = '<div class="card empty-state">' +
      '<span class="empty-state__icon">' + App.icon('info', 30) + '</span>' +
      '<h2>لم نعثر على هذا الحجز</h2>' +
      '<p>يمكنك مراجعة كل حجوزاتك من صفحة «حجوزاتي».</p>' +
      '<a class="btn btn--primary" href="' + App.url('customer/bookings.html') + '">حجوزاتي</a></div>';
    return;
  }

  renderConfirmation(booking);
});
