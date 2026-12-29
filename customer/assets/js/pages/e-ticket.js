// Owner-only online e-ticket. App.ready loads only this customer's booking.
document.addEventListener('DOMContentLoaded', async function () {
  await App.ready;
  if (!App.requireAuth()) return;

  const ref = App.params().get('ref') || '';
  const booking = ref ? App.getBooking(ref) : null;
  const content = document.getElementById('ticketContent');

  if (!booking) {
    content.innerHTML = '<div class="card empty-state">' +
      '<span class="empty-state__icon">' + App.icon('info', 30) + '</span>' +
      '<h1>لم نعثر على هذه التذكرة</h1>' +
      '<p>تأكد من المرجع أو راجع حجوزات حسابك. لا تظهر تذكرة أخرى إلا بعد تسجيل دخول صاحبها.</p>' +
      '<a class="btn btn--primary" href="' + App.url('customer/bookings.html') + '">حجوزاتي</a></div>';
    return;
  }

  const trip = booking.trip || {};
  const state = App.bookingState(booking);
  const stateLabel = { upcoming: 'قادمة', past: 'منتهية', cancelled: 'ملغاة' }[state] || 'قادمة';
  const user = App.getUser() || {};
  const passengers = Array.isArray(booking.passengers) ? booking.passengers : [];
  const contact = booking.contact || {};
  const paymentMethods = { cash: 'عند المحطة', cib: 'بطاقة CIB', edahabia: 'البطاقة الذهبية' };
  const payment = (paymentMethods[booking.payment] || 'عند المحطة') + ' · ' + (booking.paymentStatus === 'paid' ? 'مدفوع' : 'لم يُدفع بعد');
  const passengerText = passengers.map(function (p) {
    return p.name + ' (مقعد ' + p.seat + ')';
  }).join('، ');

  function timestamp(value) {
    if (!value) return '—';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return String(value);
    return date.toLocaleString('ar-DZ-u-nu-latn', {
      year: 'numeric', month: 'long', day: 'numeric', hour: '2-digit', minute: '2-digit',
      timeZone: 'Africa/Algiers'
    });
  }

  function detail(label, value) {
    return '<div class="e-ticket-detail"><dt>' + App.esc(label) + '</dt><dd>' + App.esc(value) + '</dd></div>';
  }

  const details = [
    ['صاحب الحساب', user.name || passengerText || '—'],
    ['رقم الحجز', booking.ref],
    ['حالة التذكرة', stateLabel],
    ['تاريخ إنشاء الحجز (بتوقيت الجزائر)', timestamp(booking.createdAt)],
    // No separate expiry policy exists in the booking record: validity ends at departure.
    ['تنتهي صلاحية الاستخدام (بتوقيت الجزائر)', App.dateTime(trip.date, trip.depart) + ' (عند انطلاق الرحلة)'],
    ['الوصول المتوقع', App.dateTime(trip.arriveDate || trip.date, trip.arrive)],
    ['الرحلة', trip.operator + ' · ' + App.cityName(trip.from) + ' ← ' + App.cityName(trip.to)],
    ['الدرجة والمدة', (trip.className || '—') + ' · ' + App.duration(trip.duration)],
    ['الركاب والمقاعد', passengerText || '—'],
    ['إجمالي السعر', App.price(booking.total)],
    ['رسوم الخدمة', booking.fee == null ? '—' : App.price(booking.fee)],
    ['الدفع', payment],
    ['بريد الاتصال', contact.email || user.email || '—'],
    ['هاتف الاتصال', contact.phone || user.phone || '—']
  ];

  const usage = state === 'cancelled'
    ? 'هذه التذكرة ملغاة ولا يمكن استخدامها للصعود.'
    : state === 'past'
      ? 'انتهت صلاحية هذه التذكرة عند انطلاق الرحلة.'
      : 'أبرز رمز QR أو رقم الحجز قبل انطلاق الرحلة، وأحضر وثيقة هوية تطابق اسم الراكب.';
  const paymentInstruction = booking.payment === 'cash'
    ? 'استلم مبلغ ' + App.price(booking.total) + ' عند المحطة قبل تأكيد الصعود.'
    : booking.paymentStatus === 'paid'
      ? 'تم تسجيل الدفع ومرجع العملية في حسابك.'
      : 'أتمم الدفع من صفحة التأكيد بإدخال رقم البطاقة.';
  content.innerHTML =
    '<div class="page-head"><h1>التذكرة الإلكترونية</h1><p>جميع تفاصيل رحلتك وحجوزك في صفحة واحدة خاصة بحسابك.</p></div>' +
    '<div class="notice e-ticket-notice">' + App.icon('shield', 18) +
      '<span>هذه الصفحة تتطلب تسجيل دخول صاحب الحساب، ويتحقق الخادم من ملكية الحجز قبل إظهار بياناته.</span></div>' +
    App.ticketHtml(booking, { showOpen: false, showPayment: true }) +
    '<section class="card card--pad e-ticket-details" aria-labelledby="ticketDetailsTitle">' +
      '<h2 id="ticketDetailsTitle">تفاصيل التذكرة وطريقة استخدامها</h2>' +
      '<dl class="e-ticket-grid">' + details.map(function (row) { return detail(row[0], row[1]); }).join('') + '</dl>' +
      '<h3>طريقة الاستخدام</h3>' +
      '<ol class="e-ticket-use">' +
        '<li><strong>قبل الصعود:</strong> اعرض رمز QR أو رقم الحجز لموظف المحطة.</li>' +
        '<li><strong>الهوية:</strong> أحضر وثيقة هوية تطابق اسم الراكب.</li>' +
        '<li><strong>الدفع:</strong> ' + App.esc(paymentInstruction) + '</li>' +
        '<li><strong>الصلاحية:</strong> ' + App.esc(usage) + '</li>' +
      '</ol>' +
    '</section>' +
    '<div class="actions-row">' +
      '<button type="button" class="btn btn--outline" id="printTicket">' + App.icon('print', 18) + ' طباعة التذكرة</button>' +
      '<a class="btn btn--primary" href="' + App.url('customer/bookings.html') + '">' + App.icon('ticket', 18) + ' حجوزاتي</a>' +
    '</div>';

  document.getElementById('printTicket').addEventListener('click', function () { window.print(); });
});
