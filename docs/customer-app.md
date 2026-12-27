# Customer application

The customer browser application lives under `public/customer/`. Shared city, operator, and trip helpers are in `public/shared/js/data.js`; the common customer shell is `public/customer/assets/js/core/app.js`.

## Pages

Every page is a folder with an `index.html` entry point:

| Feature | Public path |
| --- | --- |
| Home | `/customer/pages/home/` |
| Search | `/customer/pages/search/` |
| Trip and seat selection | `/customer/pages/trip/` |
| Checkout | `/customer/pages/checkout/` |
| Confirmation | `/customer/pages/confirmation/` |
| My bookings | `/customer/pages/bookings/` |
| Profile | `/customer/pages/profile/` |
| Help and contact | `/customer/pages/help/` |
| Login | `/customer/pages/login/` |
| Registration | `/customer/pages/register/` |
| Password recovery | `/customer/pages/forgot-password/` |
| About | `/customer/pages/about/` |
| Terms and privacy | `/customer/pages/terms/` |

`public/customer/index.html` redirects to the home page. `public/404.html` is the conventional error page.

## Data and booking flow

The browser loads public network data through `public/api/network.php`. Customer bookings are created through `public/api/auth.php`; cancellation uses `public/api/network.php`. PHP reconstructs the trip, reference, price, and payment state. The browser does not collect card numbers or CVV and does not treat browser storage as a booking database.

PHP sessions and MySQL are authoritative. Browser values are only rendering hints, and passenger manifests are removed from legacy browser booking keys. See [the authentication contract](authentication-contract.md) for the complete API and security contract.

Run the project with `php -S 0.0.0.0:8000 -t public` after installing the database; see the root README for all setup steps.
