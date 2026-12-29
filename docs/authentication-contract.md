# Authentication and API contract

The browser applications are `customer/`, `agency/`, `station/`, and `admin/` at the repository root. The root `index.html` is the main entry point. PHP implementations live in `src/api/`, outside the deployed web root. **PHP sessions and MySQL are authoritative.** Browser storage never substitutes for a server session or booking record.

## Public endpoints

| Endpoint | Role |
| --- | --- |
| `api/auth.php` | Registration, unified login, session, profile, passwords, activation/recovery, customer booking creation, and owner-only card payment |
| `api/network.php` | Public schedules and seats, customer bookings, cancellation, complaints, and settings |
| `api/agency.php` | Agency-owned trip rules, cancellation/restoration, and agency booking views |
| `api/management.php` | Administration and station data, account states, staff, settings, complaints, logs, payments, and boarding |

Each public file is a thin wrapper around the corresponding file in `src/api/`. The wrapper resolves the implementation from the repository root by default; `TARIQI_APP_ROOT` can point to a separate implementation directory when the public files are deployed separately. `bootstrap.php` and `booking.php` are internal server files and are not public endpoints. Automatic email delivery is not bundled; activation and recovery tokens remain server-side.

Requests use JSON and `credentials: 'same-origin'`. An invalid or suspended session receives `401`; the browser must not grant access from a localStorage hint.

## Browser storage

- `transport-theme` stores only the display theme.
- `transport-user`, `transport-admin-session`, `transport-agency-session`, and `transport-station-session` are legacy/display hints only.
- `transport-bookings` is not used for customer bookings. Legacy copies containing passenger data are removed.
- Passwords, activation tokens, recovery tokens, and card data are never stored in these keys.

## Booking and ticket fields

Payment fields include `payment` (`cash`, `cib`, or `edahabia`), `paymentStatus` (`paid` or `unpaid`), `paidAt`, `boardedAt`, and `paymentReference` after electronic payment confirmation. The authenticated owner can submit `pay_booking` with a non-empty card number; the server accepts it, saves the payment state, reference, timestamp, and at most the last four digits, and never stores the full card number or security code. The server creates the reference, price, and trusted payment state.

Customer ticket cards encode an absolute `customer/e-ticket.html?ref=...` URL in their QR code and also provide a visible fallback link. The online page requires the customer PHP session; `api/network.php` still restricts the ticket query by both `booking_ref` and `customer_id`, so a reference alone does not authorize disclosure. The displayed end of usability is the trip departure time, matching the existing upcoming/past booking state; there is no separate public expiry token or anonymous expiry policy. Station lookup accepts the URL's `ref` parameter, the legacy `TARIQI:` prefix, or the bare reference. If the QR library is unavailable, the interface falls back to an illustrative code and the visible link; camera scanning still requires browser support.

City identifiers such as `alger` and `oran` are shared by the interfaces. Administration pages load `shared/js/data.js` instead of copying the city/operator definitions.

## Account and ownership rules

- Customer, agency, administrator, and station sessions have distinct server-side roles.
- Agency mutations are restricted to the authenticated agency and its matching bookings.
- Booking capacity and payment/cancellation/boarding transitions are enforced server-side with transactions and row locks.
- Activation and recovery tokens are single-use, expire, and are stored as hashes.
- Cash is collected at the station. Electronic payments are completed by the authenticated booking owner through `pay_booking`; administrative confirmation remains available for existing staff workflows.
