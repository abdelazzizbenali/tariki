# Authentication and API contract

The browser applications are `public/customer/`, `public/agency/`, `public/station/`, and `public/admin/`. They are served from the `public/` document root, while PHP implementations live in `src/api/`. **PHP sessions and MySQL are authoritative.** Browser storage never substitutes for a server session or booking record.

## Public endpoints

| Endpoint | Role |
| --- | --- |
| `public/api/auth.php` | Registration, unified login, session, profile, passwords, activation/recovery, and customer booking creation |
| `public/api/network.php` | Public schedules and seats, customer bookings, cancellation, complaints, and settings |
| `public/api/agency.php` | Agency-owned trip rules, cancellation/restoration, and agency booking views |
| `public/api/management.php` | Administration and station data, account states, staff, settings, complaints, logs, payments, and boarding |

Each public file is a thin wrapper around the corresponding file in `src/api/`. `bootstrap.php`, `booking.php`, and `mailer.php` are internal server files and are not public endpoints.

Requests use JSON and `credentials: 'same-origin'`. An invalid or suspended session receives `401`; the browser must not grant access from a localStorage hint.

## Browser storage

- `transport-theme` stores only the display theme.
- `transport-user`, `transport-admin-session`, `transport-agency-session`, and `transport-station-session` are legacy/display hints only.
- `transport-bookings` is not used for customer bookings. Legacy copies containing passenger data are removed.
- Passwords, activation tokens, recovery tokens, and card data are never stored in these keys.

## Booking and ticket fields

Payment fields include `payment` (`cash`, `cib`, or `edahabia`), `paymentStatus` (`paid` or `unpaid`), `paidAt`, `boardedAt`, and `paymentReference` after electronic payment confirmation. The server creates the reference, price, and trusted payment state.

The illustrated ticket code is not necessarily a scannable QR code. Station lookup also accepts the written reference with the `TARIQI:` prefix or without it. A production scanner needs a real QR library and camera integration.

City identifiers such as `alger` and `oran` are shared by the interfaces. Administration pages load `public/shared/js/data.js` instead of copying the city/operator definitions.

## Account and ownership rules

- Customer, agency, administrator, and station sessions have distinct server-side roles.
- Agency mutations are restricted to the authenticated agency and its matching bookings.
- Booking capacity and payment/cancellation/boarding transitions are enforced server-side with transactions and row locks.
- Activation and recovery tokens are single-use, expire, and are stored as hashes.
- No real payment gateway is included. Cash is collected at the station; electronic payments require administrative confirmation.
