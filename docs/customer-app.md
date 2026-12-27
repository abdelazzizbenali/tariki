# Customer application

The customer browser application lives under `customer/`. Shared city, operator, and trip helpers are in `shared/js/data.js`; the common customer shell is `customer/assets/js/core/app.js`.

## Pages

Each feature is an ordinary HTML file directly inside `customer/`; there is no separate folder for each page:

| Feature | Public path |
| --- | --- |
| Home | `/customer/home.html` |
| Search | `/customer/search.html` |
| Trip and seat selection | `/customer/trip.html` |
| Checkout | `/customer/checkout.html` |
| Confirmation | `/customer/confirmation.html` |
| My bookings | `/customer/bookings.html` |
| Profile | `/customer/profile.html` |
| Help and contact | `/customer/help.html` |
| Login | `/customer/login.html` |
| Registration | `/customer/register.html` |
| Password recovery | `/customer/forgot-password.html` |
| About | `/customer/about.html` |
| Terms and privacy | `/customer/terms.html` |

The repository-root `index.html` redirects to `/customer/home.html`. `customer/index.html` redirects to the same home page, and `404.html` is the conventional error page.

## Data and booking flow

The browser loads public network data through `api/network.php`. Customer bookings are created through `api/auth.php`; cancellation uses `api/network.php`. PHP reconstructs the trip, reference, price, and payment state. The browser does not collect card numbers or CVV and does not treat browser storage as a booking database.

PHP sessions and MySQL are authoritative. Browser values are only rendering hints, and passenger manifests are removed from legacy browser booking keys. See [the authentication contract](authentication-contract.md) for the complete API and security contract.

## Deployment and local running

Deploy `index.html`, `404.html`, `api/`, `customer/`, `agency/`, `station/`, `admin/`, and `shared/` as the web root. Keep `src/`, `database/`, `scripts/`, and `docs/` outside that web root.

Configure Apache/Nginx or PHP's built-in server with that clean web root after installing the database. Set `TARIQI_APP_ROOT` to the repository root when the public files are copied elsewhere. Do not serve the whole repository with a generic static server or `php -S … -t .`, because that would expose server-only files. See the root README for setup steps.
