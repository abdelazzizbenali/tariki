/* Public routes and UI-hint keys. Account identities and credentials live in MySQL. */
window.ACCESS_CONFIG = {
  routes: {
    user: 'customer/home.html',
    admin: 'admin/dashboard.html',
    agency: 'agency/dashboard.html',
    station: 'station/scan.html',
    login: 'customer/login.html',
    recovery: 'customer/forgot-password.html',
    register: 'customer/register.html',
    terms: 'customer/terms.html'
  },
  keys: {
    user: 'transport-user',
    admin: 'transport-admin-session',
    agency: 'transport-agency-session',
    station: 'transport-station-session',
    theme: 'transport-theme'
  }
};
