/* Public routes and UI-hint keys. Account identities and credentials live in MySQL. */
window.ACCESS_CONFIG = {
  routes: {
    user: 'customer/pages/home/',
    admin: 'admin/pages/dashboard/',
    agency: 'agency/pages/dashboard/',
    station: 'station/pages/scan/',
    login: 'customer/pages/login/',
    recovery: 'customer/pages/forgot-password/',
    register: 'customer/pages/register/',
    terms: 'customer/pages/terms/'
  },
  keys: {
    user: 'transport-user',
    admin: 'transport-admin-session',
    agency: 'transport-agency-session',
    station: 'transport-station-session',
    theme: 'transport-theme'
  }
};
