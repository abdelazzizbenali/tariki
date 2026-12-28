/* Server-backed account API. Browser storage is only a UI hint, never a credential. */
window.Access = (function () {
  const CFG = window.ACCESS_CONFIG || { routes: {}, keys: {} };
  const script = document.currentScript || Array.from(document.scripts).find(s => /\/shared\/auth\/access\.js(?:$|\?)/.test(s.src));
  const scriptUrl = script && script.src ? script.src : new URL('shared/auth/access.js', window.location.href).href;
  const PUBLIC_BASE_URL = new URL('../../', scriptUrl);
  const AUTH_URL = new URL('api/auth.php', PUBLIC_BASE_URL).href;
  const AGENCY_URL = new URL('api/agency.php', PUBLIC_BASE_URL).href;
  const MANAGEMENT_URL = new URL('api/management.php', PUBLIC_BASE_URL).href;
  const LOGIN_URL = new URL('customer/login.html', PUBLIC_BASE_URL);
  let currentKind = new URLSearchParams(window.location.search).get('type');
  if (!['user', 'admin', 'agency', 'station'].includes(currentKind)) currentKind = null;

  function norm(email) { return String(email || '').trim().toLowerCase(); }
  function readHint(key) {
    try { const raw = localStorage.getItem(key); return raw ? JSON.parse(raw) : null; } catch (e) { return null; }
  }
  function writeHint(key, value) {
    try { if (value) localStorage.setItem(key, JSON.stringify(value)); else localStorage.removeItem(key); } catch (e) {}
  }
  async function request(url, body) {
    let response;
    try {
      response = await fetch(url, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body || {})
      });
    } catch (e) { throw new Error('تعذر الاتصال بالخادم.'); }
    let data;
    try { data = await response.json(); } catch (e) { throw new Error('استجابة الخادم غير صالحة.'); }
    if (!response.ok || data.ok === false) {
      const error = new Error(data.message || 'تعذر إتمام العملية.');
      error.status = response.status;
      error.code = data.code || '';
      throw error;
    }
    return data;
  }
  function auth(body) { return request(AUTH_URL, body); }
  function session() { return auth({ action: 'session' }); }
  async function login(email, password) { return auth({ action: 'login', email: norm(email), password: password }); }
  async function recoveryRequest(email, newRequest) {
    return auth({ action: 'recovery_request', email: norm(email), ...(newRequest ? { newRequest: true } : {}) });
  }
  async function recoveryStatus(email) {
    return auth({ action: 'recovery_status', email: norm(email) });
  }
  async function activate(email, password, token) {
    return auth({ action: 'activate_account', email: norm(email), password: password, token: token || '' });
  }
  async function reset(email, code, newPassword) {
    return auth({ action: 'reset_password', email: norm(email), token: code || '', password: newPassword });
  }
  async function changePassword(email, current, next) {
    return auth({ action: 'change_password', current: current, next: next });
  }
  async function verify(email, password) {
    try { await login(email, password); return true; } catch (e) { return false; }
  }
  function routeFor(kind) {
    const route = (CFG.routes || {})[kind] || CFG.routes.user;
    return new URL(route, PUBLIC_BASE_URL).href;
  }
  function cacheSession(data) {
    // Login responses contain ok/kind; session responses also contain
    // authenticated. Both are valid server responses.
    if (!data || data.ok === false || !data.kind) return null;
    const kind = data.kind;
    if (kind === 'user' && data.user) writeHint(CFG.keys.user, data.user);
    if (kind === 'agency' && data.agency) writeHint(CFG.keys.agency, Object.assign({ id: data.agency.agencyId, at: new Date().toISOString() }, data.agency));
    if ((kind === 'admin' || kind === 'station') && data.staff) {
      const key = kind === 'admin' ? CFG.keys.admin : CFG.keys.station;
      writeHint(key, Object.assign({ role: kind === 'admin' ? 'super' : 'station', at: new Date().toISOString() }, data.staff));
    }
    return data;
  }
  /* Kept for older callers: it verifies the PHP session and never creates one. */
  async function startSession(kind, email) {
    const data = await session();
    if (!data.authenticated) throw new Error('انتهت الجلسة. سجّل الدخول من جديد.');
    if (kind && data.kind !== kind) throw new Error('نوع الحساب لا يطابق هذه الواجهة.');
    cacheSession(data);
    return data;
  }
  async function endSession() {
    Object.values(CFG.keys).forEach(function (key) {
      if (['transport-user', 'transport-admin-session', 'transport-agency-session', 'transport-station-session'].includes(key)) writeHint(key, null);
    });
    try { return await auth({ action: 'logout' }); } catch (e) { return null; }
  }
  async function guard(kind, loginUrl) {
    const data = await session();
    if (data.authenticated && (!kind || data.kind === kind || (kind === 'admin' && data.kind === 'admin'))) {
      cacheSession(data);
      return true;
    }
    location.replace(loginUrl || LOGIN_URL.href);
    return false;
  }
  function getSession(kind) { return readHint((CFG.keys || {})[kind]); }
  function classify() { return currentKind || 'user'; }
  function displayName(email) {
    const data = getSession(classify());
    return (data && (data.name || data.staff && data.staff.name)) || String(email || '');
  }
  function isActivated() { return false; }
  function isBanned() { return false; }
  async function staffStatus() {
    const data = await session();
    return { activated: Boolean(data.authenticated), status: data.authenticated ? 'active' : 'unknown' };
  }
  async function agencyStatus() { return staffStatus(); }
  async function resolveKind() { return currentKind || 'user'; }

  return {
    classify, resolveKind, displayName, isActivated, activate, verify, reset, changePassword,
    agencyStatus, staffStatus, startSession, endSession, getSession, routeFor, guard,
    isBanned, norm, login, session, recoveryRequest, recoveryStatus, cacheSession, request,
    urls: {
      auth: AUTH_URL,
      agency: AGENCY_URL,
      management: MANAGEMENT_URL,
      login: LOGIN_URL.href,
      base: PUBLIC_BASE_URL.href,
      customer: new URL('customer/', PUBLIC_BASE_URL).href,
      home: new URL('customer/home.html', PUBLIC_BASE_URL).href,
      recovery: new URL('customer/forgot-password.html', PUBLIC_BASE_URL).href,
      register: new URL('customer/register.html', PUBLIC_BASE_URL).href
    }
  };
})();
