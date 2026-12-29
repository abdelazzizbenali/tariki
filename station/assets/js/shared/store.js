/* Station data and identity come from management.php, never localStorage. */
const Store = (function () {
  const PUBLIC_BASE_URL = new URL('../../../../', document.currentScript.src);
  const MANAGEMENT_URL = new URL('api/management.php', PUBLIC_BASE_URL).href;
  const K = { session: 'transport-station-session', bookings: 'transport-bookings' };
  const LOGIN_URL = new URL('customer/login.html', PUBLIC_BASE_URL).href;
  const CITIES = [
    { id: 'alger', name: 'الجزائر العاصمة', rail: true }, { id: 'oran', name: 'وهران', rail: true },
    { id: 'constantine', name: 'قسنطينة', rail: true }, { id: 'annaba', name: 'عنابة', rail: true },
    { id: 'setif', name: 'سطيف', rail: true }, { id: 'bejaia', name: 'بجاية', rail: true },
    { id: 'tlemcen', name: 'تلمسان', rail: true }, { id: 'sba', name: 'سيدي بلعباس', rail: true },
    { id: 'blida', name: 'البليدة', rail: true }, { id: 'tizi', name: 'تيزي وزو', rail: true },
    { id: 'biskra', name: 'بسكرة', rail: true }, { id: 'skikda', name: 'سكيكدة', rail: true },
    { id: 'batna', name: 'باتنة', rail: true }, { id: 'chlef', name: 'الشلف', rail: true },
    { id: 'mostaganem', name: 'مستغانم', rail: false }, { id: 'jijel', name: 'جيجل', rail: false },
    { id: 'bouira', name: 'البويرة', rail: false }, { id: 'medea', name: 'المدية', rail: false },
    { id: 'tebessa', name: 'تبسة', rail: false }, { id: 'djelfa', name: 'الجلفة', rail: false },
    { id: 'laghouat', name: 'الأغواط', rail: false }, { id: 'ghardaia', name: 'غرداية', rail: false },
    { id: 'ouargla', name: 'ورقلة', rail: false }
  ];
  const cityName = id => (CITIES.find(c => c.id === id) || { name: id }).name;
  let currentStaff = null, bookings = [];
  async function api(body) {
    let response;
    try {
      response = await fetch(MANAGEMENT_URL, {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
      });
    } catch (e) { throw new Error('تعذر الاتصال بخادم المحطة.'); }
    let data; try { data = await response.json(); } catch (e) { throw new Error('استجابة الخادم غير صالحة.'); }
    if (!response.ok || !data.ok) { const error = new Error(data.message || 'تعذر الاتصال بالخادم.'); error.status = response.status; throw error; }
    return data;
  }
  async function load() {
    try {
      const data = await api({ action: 'load' });
      currentStaff = data.staff || null; bookings = Array.isArray(data.bookings) ? data.bookings : [];
      if (!currentStaff) throw new Error('بيانات الموظف غير موجودة.');
      try { localStorage.removeItem(K.bookings); localStorage.removeItem(K.session); } catch (e) {}
      return true;
    } catch (error) {
      if (error.status === 401) location.replace(LOGIN_URL);
      throw error;
    }
  }
  const session = () => currentStaff;
  async function logout() {
    try { await api({ action: 'logout' }); } catch (e) {}
    currentStaff = null; bookings = [];
    try { localStorage.removeItem(K.session); localStorage.removeItem(K.bookings); } catch (e) {}
    location.replace(LOGIN_URL);
  }
  const hhmm = m => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
  function today() {
    try {
      const p = new Intl.DateTimeFormat('en-GB', { timeZone: 'Africa/Algiers', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
      const g = t => p.find(x => x.type === t).value; return g('year') + '-' + g('month') + '-' + g('day');
    } catch (e) { return new Date().toISOString().slice(0, 10); }
  }
  const allBookings = () => bookings;
  const parseRef = text => {
    let value = String(text || '').trim().replace(/^TARIQI:/i, '');
    // New ticket QRs contain an absolute owner-only e-ticket URL. The station
    // still authorizes the extracted reference through management.php.
    if (/^https?:\/\//i.test(value)) {
      try {
        const parsed = new URL(value);
        const ref = parsed.searchParams.get('ref');
        if (ref) value = ref;
      } catch (e) { /* leave the original value for the normal not-found path */ }
    }
    return value.trim().toUpperCase();
  };
  const find = ref => allBookings().find(b => b && String(b.ref).toUpperCase() === ref) || null;
  async function update(ref, patch) {
    const data = await api({ action: 'update_booking', ref: ref, patch: patch });
    const index = bookings.findIndex(b => b && b.ref === ref);
    if (index >= 0 && data.booking) bookings[index] = data.booking;
    else if (data.booking) bookings.push(data.booking);
    return data.booking;
  }
  function check(b) {
    const me = session();
    if (!b) return { ok: false, level: 'bad', message: 'لا يوجد حجز بهذا المرجع.' };
    if (b.status === 'cancelled') return { ok: false, level: 'bad', message: 'هذا الحجز ملغى.' };
    if (b.status !== 'confirmed') return { ok: false, level: 'warn', message: 'حالة الحجز لا تسمح بالتحقق.' };
    if (!me || !b.trip || b.trip.date !== today()) return { ok: false, level: 'warn', message: 'الرحلة ليست بتاريخ اليوم.' };
    if (b.trip.from !== me.city) return { ok: false, level: 'warn', message: 'هذه الرحلة تنطلق من محطة أخرى.' };
    if (b.boardedAt) return { ok: false, level: 'warn', message: 'سبق تأكيد صعود هذا الحجز.' };
    return { ok: true, level: 'good', message: 'تذكرة صالحة.' };
  }
  function todays() {
    const me = session();
    if (!me) return [];
    return allBookings().filter(b => b && b.trip && b.status !== 'cancelled' && b.trip.date === today() && b.trip.from === me.city);
  }
  return { load, K, LOGIN_URL, CITIES, cityName, session, logout, hhmm, today, parseRef, find, update, check, todays };
})();
