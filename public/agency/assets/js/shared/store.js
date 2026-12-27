/* Agency data is loaded and mutated through the authenticated PHP API.
   localStorage is only a non-authoritative UI cache; it is never uploaded. */
const Store = (function () {
  const PUBLIC_BASE_URL = new URL('../../../../', document.currentScript.src);
  const AGENCY_URL = new URL('api/agency.php', PUBLIC_BASE_URL).href;
  const K = { session: 'transport-agency-session', rules: 'transport-trip-rules', blocks: 'transport-trip-blocks', agencies: 'transport-agencies', bookings: 'transport-bookings' };
  const LOGIN_URL = new URL('customer/pages/login/', PUBLIC_BASE_URL).href;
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
  const TYPES = {
    train: { label: 'قطار', cap: 48, classes: ['درجة ثانية', 'درجة أولى'], rate: 3.2, speed: 90 },
    bus: { label: 'حافلة', cap: 40, classes: ['عادية', 'مكيّفة VIP'], rate: 2.6, speed: 65 },
    taxi: { label: 'سيارة أجرة جماعية', cap: 8, classes: ['عادية'], rate: 3.6, speed: 75 }
  };
  const DAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
  const cityName = id => (CITIES.find(c => c.id === id) || { name: id }).name;
  const cityById = id => CITIES.find(c => c.id === id);
  let currentAgency = null, rules = [], blocks = [], bookings = [];

  function cache(key, value) {
    try { if (value == null) localStorage.removeItem(key); else localStorage.setItem(key, JSON.stringify(value)); } catch (e) {}
  }
  function cacheData() {
    cache(K.session, currentAgency ? { email: currentAgency.email, name: currentAgency.name, agencyId: currentAgency.id, at: new Date().toISOString() } : null);
    cache(K.rules, rules); cache(K.blocks, blocks);
    // Do not persist passenger manifests in browser storage.
    cache(K.bookings, null);
  }
  async function api(body) {
    let response;
    try {
      response = await fetch(AGENCY_URL, {
        method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body)
      });
    } catch (e) { throw new Error('تعذر الاتصال بخادم الوكالة.'); }
    let data;
    try { data = await response.json(); } catch (e) { throw new Error('استجابة الخادم غير صالحة.'); }
    if (!response.ok || data.ok === false) {
      const error = new Error(data.message || 'تعذر إتمام العملية.'); error.status = response.status; throw error;
    }
    return data;
  }
  function handleAuth(error) {
    if (error.status === 401) { currentAgency = null; location.replace(LOGIN_URL); }
  }
  async function sync() {
    try {
      const data = await api({ action: 'load' });
      if (!data.agency || !data.agency.agencyId) throw new Error('بيانات الوكالة غير موجودة.');
      currentAgency = Object.assign({}, data.agency, { id: String(data.agency.agencyId) });
      rules = Array.isArray(data.rules) ? data.rules.filter(r => r && r.agencyId === currentAgency.id) : [];
      blocks = Array.isArray(data.blocks) ? data.blocks : [];
      bookings = Array.isArray(data.bookings) ? data.bookings.filter(b => b && b.trip) : [];
      cacheData();
      return true;
    } catch (error) { handleAuth(error); throw error; }
  }
  const session = () => currentAgency;
  const agency = () => currentAgency;
  async function logout() {
    try { await api({ action: 'logout' }); } catch (e) { /* local hint is cleared below */ }
    currentAgency = null; rules = []; blocks = []; bookings = []; cacheData();
    location.replace(LOGIN_URL);
  }

  const allRules = () => rules.slice();
  const myRules = () => rules.slice();
  async function persistRules(next) {
    const data = await api({ action: 'save_rules', rules: next });
    rules = Array.isArray(data.rules) ? data.rules : next;
    cacheData(); return null;
  }
  async function saveRule(rule) {
    if (!currentAgency || !rule) return 'بيانات الوكالة غير مكتملة.';
    const duplicate = rules.find(r => r.id !== rule.id && r.from === rule.from && r.to === rule.to && r.depart === rule.depart && (r.days || []).some(d => (rule.days || []).includes(d)));
    if (duplicate) return 'يوجد جدول مماثل لنفس المسار والوقت في أحد هذه الأيام.';
    const next = rules.slice(), index = next.findIndex(r => r.id === rule.id);
    if (index === -1) next.push(rule); else next[index] = rule;
    try { return await persistRules(next); } catch (error) { handleAuth(error); throw error; }
  }
  async function removeRule(id) {
    try { return await persistRules(rules.filter(r => r.id !== id)); } catch (error) { handleAuth(error); throw error; }
  }
  async function toggleRule(id) {
    const next = rules.map(r => r.id === id ? Object.assign({}, r, { active: !r.active }) : r);
    try { await persistRules(next); return next.find(r => r.id === id); } catch (error) { handleAuth(error); throw error; }
  }
  function newId() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    if (!window.crypto || !crypto.getRandomValues) throw new Error('المتصفح لا يدعم توليد معرّف آمن.');
    const bytes = new Uint8Array(12); crypto.getRandomValues(bytes);
    return Date.now().toString(36) + '-' + Array.from(bytes).map(b => b.toString(16).padStart(2, '0')).join('');
  }

  const toMin = hhmm => { const p = String(hhmm).split(':'); return Number(p[0]) * 60 + Number(p[1]); };
  const hhmm = m => String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0');
  const iso = d => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
  function algiersNow() {
    try {
      const parts = new Intl.DateTimeFormat('en-GB', { timeZone: 'Africa/Algiers', hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }).formatToParts(new Date());
      const get = t => parts.find(p => p.type === t).value;
      return { date: get('year') + '-' + get('month') + '-' + get('day'), minutes: Number(get('hour')) * 60 + Number(get('minute')) };
    } catch (e) { const d = new Date(); return { date: iso(d), minutes: d.getHours() * 60 + d.getMinutes() }; }
  }
  const today = () => algiersNow().date;
  const addDays = (d, n) => { const x = new Date(d + 'T12:00:00'); x.setDate(x.getDate() + n); return iso(x); };
  const isBlocked = t => blocks.some(b => b.date === t.date && b.from === t.from && b.to === t.to && b.id === t.id);

  function myBookings() {
    if (!currentAgency) return [];
    return bookings.filter(b => b && b.trip && ((b.trip.agencyId && b.trip.agencyId === currentAgency.id) || (!b.trip.agencyId && b.trip.operator === currentAgency.name)));
  }
  function soldFor(t, list) {
    return (list || myBookings()).filter(b => b.status !== 'cancelled' && b.trip.id === t.id && b.trip.date === t.date && b.trip.from === t.from && b.trip.to === t.to)
      .reduce((n, b) => n + (b.seats || []).length, 0);
  }
  function upcoming(days) {
    const out = [], list = myBookings(), now = algiersNow();
    myRules().filter(r => r.active).forEach(r => {
      for (let i = 0; i < days; i++) {
        const date = addDays(now.date, i), dow = new Date(date + 'T12:00:00Z').getUTCDay();
        if (!Array.isArray(r.days) || r.days.indexOf(dow) === -1) continue;
        if ((r.validFrom && date < r.validFrom) || (r.validUntil && date > r.validUntil)) continue;
        if (i === 0 && r.depart <= now.minutes + 20) continue;
        const t = { id: 'rule-' + r.id, date: date, from: r.from, to: r.to, depart: r.depart, type: r.type, price: r.price, seats: r.seats, rule: r };
        t.blocked = isBlocked(t); t.sold = soldFor(t, list); out.push(t);
      }
    });
    out.sort((x, y) => x.date === y.date ? x.depart - y.depart : (x.date < y.date ? -1 : 1));
    return out;
  }
  async function cancelTrip(t, reason) {
    try {
      const data = await api({ action: 'cancel_trip', date: t.date, from: t.from, to: t.to, id: t.id, reason: reason || '' });
      await sync(); return Number(data.cancelled || 0);
    } catch (error) { handleAuth(error); throw error; }
  }
  async function restoreTrip(t) {
    try { await api({ action: 'restore_trip', date: t.date, from: t.from, to: t.to, id: t.id, reason: '' }); await sync(); }
    catch (error) { handleAuth(error); throw error; }
  }
  return { K, LOGIN_URL, CITIES, TYPES, DAYS, cityName, cityById, session, logout, agency, sync, myRules, saveRule, removeRule, toggleRule, newId,
    toMin, hhmm, today, addDays, upcoming, cancelTrip, restoreTrip, myBookings, soldFor };
})();
