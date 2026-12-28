/* Server-backed administration state. Browser storage is never authoritative. */
(function () {
  const TYPES = { train: 'قطار', bus: 'حافلة', taxi: 'سيارة أجرة جماعية' };
  let state = { users: [], agencies: [], rules: [], trips: [], bookings: [], routes: [], complaints: [], settings: {}, log: [], staffAccounts: [], recoveryRequests: [], staff: null, 'transport-admin-cities': [] };
  let raw = {};
  const PUBLIC_BASE_URL = new URL('../../../../', document.currentScript.src);
  const LOGIN_URL = new URL('customer/login.html', PUBLIC_BASE_URL).href;
  const MANAGEMENT_URL = new URL('api/management.php', PUBLIC_BASE_URL).href;

  async function request(body) {
    let response;
    try {
      response = await fetch(MANAGEMENT_URL, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
      });
    } catch (error) {
      throw new Error('تعذر الاتصال بالخادم. تحقق من الشبكة.');
    }
    let data;
    try { data = await response.json(); } catch (error) { throw new Error('استجابة الخادم غير صالحة.'); }
    if (!response.ok || !data.ok) {
      const error = new Error(data.message || 'تعذر تنفيذ العملية.');
      error.status = response.status;
      throw error;
    }
    return data;
  }

  const cities = () => typeof Data !== 'undefined' ? Data.CITIES : [];
  const city = id => (cities().find(c => c.id === id) || {}).name || id;
  const hh = m => String(Math.floor(Number(m) / 60)).padStart(2, '0') + ':' + String(Number(m) % 60).padStart(2, '0');
  function today() {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'Africa/Algiers', year: 'numeric', month: '2-digit', day: '2-digit' })
      .formatToParts(new Date()).reduce((a, p) => (a[p.type] = p.value, a), {});
  }
  function dateAt(n) {
    const d = today(), x = new Date(d.year + '-' + d.month + '-' + d.day + 'T12:00:00Z');
    x.setUTCDate(x.getUTCDate() + n); return x.toISOString().slice(0, 10);
  }
  const array = value => Array.isArray(value) ? value : [];
  const object = value => value && typeof value === 'object' && !Array.isArray(value) ? value : {};

  function apply(d) {
    raw = d || {}; const rec = object(raw.records);
    state.users = array(raw.users).map(u => ({
      id: String(u.customer_id), name: ((u.first_name || '') + ' ' + (u.last_name || '')).trim(),
      email: u.email || '', phone: u.phone || '', wilaya: u.wilaya || '—',
      status: u.status === 'suspended' ? 'banned' : (u.status || 'active'), createdAt: u.created_at || ''
    }));
    state.agencies = array(raw.agencies).map(a => ({
      id: a.agency_id, name: a.name || '', email: a.email || '', type: a.transport_type || 'bus', status: a.status || 'pending',
      phone: a.phone || '', wilayas: [], registry: '—', createdAt: a.created_at || '', rejectReason: a.rejectReason || '',
      accountExists: Boolean(Number(a.account_exists)), accountActive: Boolean(Number(a.account_active))
    }));
    state.rules = array(raw.rules).filter(r => r && typeof r === 'object');
    state.staff = raw.staff || null;
    state.staffAccounts = array(raw.staffAccounts).map(s => ({
      id: s.staff_id, email: s.email || '', name: s.name || '', role: s.role || 'station', city: s.city || '',
      active: Boolean(Number(s.active)), accountActive: Boolean(Number(s.account_active))
    }));
    state.routes = array(rec.routes);
    state.trips = []; state.bookings = [];

    function route(from, to, type, price) {
      let r = state.routes.find(x => (x.from === from || x.from === city(from)) && (x.to === to || x.to === city(to)));
      if (!r) {
        r = { id: 'route-' + from + '-' + to, from: city(from), to: city(to), km: 0, active: true, prices: { train: null, bus: null, taxi: null } };
        state.routes.push(r);
      }
      if (!r.prices || typeof r.prices !== 'object') r.prices = { train: null, bus: null, taxi: null };
      r.prices[type] = price; return r;
    }
    const blocks = array(raw.blocks);
    state.rules.forEach(r => {
      if (!r.active) return;
      const ruleId = String(r.id || r.ruleId || '').replace(/^rule-/, '');
      if (!ruleId || !Array.isArray(r.days)) return;
      const rt = route(r.from, r.to, r.type, r.price);
      for (let i = 0; i < 90; i++) {
        const date = dateAt(i), dow = new Date(date + 'T12:00:00Z').getUTCDay();
        if (!r.days.map(Number).includes(dow) || (r.validFrom && date < r.validFrom) || (r.validUntil && date > r.validUntil)) continue;
        const id = 'rule-' + ruleId + '@' + date;
        const blocked = blocks.some(b => b.trip_date === date && b.trip_key === 'rule-' + ruleId);
        state.trips.push({ id, tripKey: 'rule-' + ruleId, ruleId, agencyId: r.agencyId, routeId: rt.id, type: r.type, date, time: hh(r.depart), seats: Number(r.seats) || 0, sold: 0, price: Number(r.price) || 0, status: blocked ? 'cancelled' : 'scheduled', blocked, from: r.from, to: r.to });
      }
    });
    array(raw.bookings).forEach(b => {
      if (!b || !b.trip) return; const t = b.trip;
      const rt = route(t.from, t.to, t.type, t.price);
      const agency = state.agencies.find(a => a.id === t.agencyId) || state.agencies.find(a => a.name === t.operator);
      const tripKey = String(t.id || ''); if (!tripKey || !t.date) return;
      const id = tripKey + '@' + t.date;
      let trip = state.trips.find(x => x.id === id);
      if (!trip) {
        trip = { id, tripKey, ruleId: t.ruleId || (tripKey.startsWith('builtin-') ? tripKey : ''), agencyId: agency ? agency.id : (t.agencyId || ''), routeId: rt.id, type: t.type, date: t.date, time: hh(t.depart), seats: Number(t.allocatedSeats || t.total) || 0, sold: 0, price: Number(t.price) || 0, status: 'scheduled', from: t.from, to: t.to };
        state.trips.push(trip);
      }
      const n = array(b.seats).length; if (b.status !== 'cancelled') trip.sold += n;
      state.bookings.push({ ref: b.ref, userId: String(b.customerId || ''), tripId: id, seats: n, amount: Number(b.total) || 0, status: b.status || 'confirmed', cancelReason: b.cancelReason || '', createdAt: b.createdAt || b.created_at || '', payment: b.payment || 'cash', paymentStatus: b.paymentStatus || 'unpaid', fromTraveler: true });
    });
    state.settings = Object.keys(object(rec.settings)).length ? object(rec.settings) : { serviceFee: 3, cancelPolicy: 'flexible', cancelWindowHours: 24, payments: { cib: true, edahabia: true, cash: true } };
    state.recoveryRequests = array(raw.recoveryRequests).filter(r => r && typeof r === 'object');
    state['transport-admin-cities'] = array(rec.cities); state.complaints = array(rec.complaints); state.log = array(rec.log);
  }

  async function load() {
    try { apply(await request({ action: 'load' })); }
    catch (error) {
      if (error.status === 401) location.replace(LOGIN_URL);
      else document.body.textContent = 'تعذر تحميل بيانات الإدارة. تحقق من تشغيل MySQL واستيراد ملفات SQL.';
      throw error;
    }
  }
  function get(k) { return state[k] || []; }

  async function set(k, v) {
    if (k === 'users') {
      const old = get('users');
      for (const x of v) {
        const y = old.find(z => z.id === String(x.id));
        if (y && y.status !== x.status) await request({ action: 'user_status', id: x.id, status: x.status });
      }
    } else if (k === 'agencies') {
      for (const x of v) {
        const y = (raw.agencies || []).find(z => String(z.agency_id) === String(x.id));
        if (y && (y.status !== x.status || (y.rejectReason || '') !== (x.rejectReason || ''))) {
          await request({ action: 'agency_status', id: x.id, status: x.status, reason: x.rejectReason || '' });
          y.status = x.status; y.rejectReason = x.rejectReason || '';
        }
      }
    } else {
      const keys = { routes: 'routes', settings: 'settings', complaints: 'complaints', 'transport-admin-cities': 'cities' };
      if (!keys[k]) throw new Error('هذا الحقل لا يُعدَّل مباشرة.');
      await request({ action: 'save_record', key: keys[k], value: v });
    }
    state[k] = v; return true;
  }

  async function log(text) {
    const data = await request({ action: 'log_event', text });
    state.log = [data.entry, ...get('log')].slice(0, 100); return data.entry;
  }
  async function cancelBooking(ref, reason) {
    const b = get('bookings').find(x => x.ref === ref); if (!b || b.status === 'cancelled') return false;
    const data = await request({ action: 'update_booking', ref, patch: { status: 'cancelled', cancelReason: reason } });
    b.status = 'cancelled'; b.cancelReason = reason;
    const t = get('trips').find(x => x.id === b.tripId); if (t) t.sold = Math.max(0, t.sold - b.seats);
    return Boolean(data.ok);
  }
  async function setUserStatus(id, status) {
    await request({ action: 'user_status', id, status });
    state.users = get('users').map(x => x.id === String(id) ? Object.assign({}, x, { status }) : x); return true;
  }
  async function blockTrip(t, reason) {
    if (!t || !t.tripKey && !t.ruleId) return false;
    const tripKey = t.tripKey || ('rule-' + t.ruleId);
    const data = await request({ action: 'block_trip', block: { agencyId: t.agencyId, date: t.date, from: t.from, to: t.to, id: tripKey, reason } });
    const trip = get('trips').find(x => x.id === t.id); if (trip) { trip.status = 'cancelled'; trip.blocked = true; }
    return Boolean(data.ok);
  }
  async function staffAccount(input) { return request(Object.assign({ action: 'staff_account' }, input)); }
  async function issueActivation(input) { return request(Object.assign({ action: 'issue_activation' }, input)); }
  async function reviewRecovery(requestId, decision, note) {
    const data = await request({ action: 'recovery_request_review', requestId, decision, note: note || '' });
    if (data.request) {
      state.recoveryRequests = get('recoveryRequests').map(r => r.id === data.request.id ? data.request : r);
    }
    return data;
  }
  async function confirmPayment(ref, reference) {
    const data = await request({ action: 'confirm_payment', ref, reference });
    const b = get('bookings').find(x => x.ref === ref);
    if (b && data.booking) Object.assign(b, { paymentStatus: 'paid', paidAt: data.booking.paidAt, paymentReference: reference });
    return data.booking;
  }

  window.DB = {
    TYPES, load, init() {}, reset() { return load(); }, get, set, session() { return state.staff; }, log,
    cancelBooking, setUserStatus, blockTrip, staffAccount, confirmPayment,
    sync: load, syncComplaints() { return load(); }, userBookings: id => get('bookings').filter(b => b.userId === String(id)),
    agencyAccount: (id, email) => request({ action: 'agency_account', id, email }),
    removeAgencyAccount: id => request({ action: 'remove_agency_account', id }),
    issueActivation, reviewRecovery
  };
})();
