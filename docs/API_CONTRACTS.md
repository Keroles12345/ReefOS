# API Contracts

Use this document as a coordination source of truth for API changes. Do not document guessed endpoints. Update the contract before parallel frontend/backend work begins; mark proposals versus implemented/verified contracts.

## Contract template

For each endpoint, record:
- Status: PROPOSED / IMPLEMENTED / VERIFIED
- Method and path:
- Purpose:
- Authentication and authorization:
- Request: headers, params, body, validation and examples (no secrets)
- Success response: status and schema/example
- Error responses: status, code/message and validation shape
- Side effects/idempotency:
- Pagination/filtering:
- Compatibility/versioning:
- Owner and tests:

## Existing API inventory

**Status: VERIFIED from current working-tree routes/controllers/tests; not a live-deployment probe.** Routes are in `routes/api.php`; handlers are primarily in `app/Http/Controllers/Api/WebsiteController.php`.

The `/api/v1` route group uses tenant API-key authentication, route scopes, and a 60/minute throttle; booking creation has a separate named 10/minute limiter keyed by route domain and IP, preserving the prior request partition without sharing the group's counter. The legacy booking limiter is verified to allow ten requests through validation and reject the eleventh; API-client rate limiting remains future work. The key remains stored on the tenant and is not persistently bound to a company or sales channel. The legacy company-binding guard is committed in `574e19f57b7dc8e49ca1ef33d317ac46942eb878`: company-sensitive endpoints require exactly one active company and constrain related data/lookups to it. Zero, multiple, or inactive-only configurations return `403 legacy_api_company_binding_required`. Booking input must match the resolved company. Shared/global currencies remain available under their existing scope. This is code-level containment, not API-client/channel authorization; deployment state is not verified. Authorization is evaluated at request start: changes committed before a later request's check deny that request, while an already-authorized in-flight request may complete. Existing booking requests accept `company_id` and `currency_id`.

| Method and path | Current authorization | Current behavior |
|---|---|---|
| `GET /api/documentation`, `GET /api/openapi.yaml` | Public | Serve API documentation/OpenAPI files. |
| `POST /api/webhooks/payments/{provider}` | Throttle plus provider-signature verification | Payment webhook; separate from tenant-key routes. |
| `GET /api/v1/trips`, `GET /api/v1/trips/{trip}` | Tenant key + `trips:read` + exactly-one-company guard | Tenant trip catalog; prices are limited to the single resolved company. |
| `GET /api/v1/companies` | Tenant key + `companies:read` + exactly-one-company guard | The single active company resolved for this legacy key. |
| `GET /api/v1/currencies` | Tenant key + `currencies:read` | Active shared/global currencies. |
| `POST /api/v1/bookings` | Tenant key + `bookings:create` + exactly-one-company guard; optional `Idempotency-Key` | Creates a customer and existing `operations` row; the supplied company must match the resolved company. No capacity reservation exists in the inspected flow. |
| `GET /api/v1/bookings/{booking}` | Tenant key + `bookings:read` + exactly-one-company guard | Reads only a booking belonging to the resolved company. |
| `PATCH /api/v1/bookings/{booking}/status` | Tenant key + `bookings:manage` + exactly-one-company guard | Uses the existing booking lifecycle service after company-scoped lookup. |
| `POST /api/v1/bookings/{booking}/payments` | Tenant key + `payments:create` + exactly-one-company guard | Payment intent lookup is company-scoped; current provider is not configured. |
| `POST /api/v1/payments/{payment}/refund` | Tenant key + `payments:refund` + exactly-one-company guard | Refund lookup verifies the payment's operation belongs to the resolved company; provider behavior remains unconfigured. |

`tests/Feature/WebsiteApiTest.php` contains API key, scope, booking, idempotency, lifecycle, payment, company-binding, and rate-limit regression cases. The focused suite was run for the current feature-branch increment: **22 tests and 258 assertions passed** using the test suite's in-memory SQLite configuration. This is not a test of the active local database, production, target-engine concurrency, or a deployed build. Existing legacy keys still lack persistent company/channel identity; API-client authorization and channel-scoped idempotency remain future work.

## Admin trip and hotel report page

**Status: IMPLEMENTED in the working tree; deployment is not verified. This is a server-rendered admin page, not a JSON API.**

- Method/path/name: `GET /trips/hotels/reports`, `accounting.trip-hotel-reports`.
- Purpose: summarize existing operations by trip and hotel; display total bookings, passengers (adults + children + infants), and booking-status breakdowns. Selecting a status shows its booking details on the same page. Include all statuses in totals and make status counts visible. Staff-entered per-booking hotel names appear in hotel totals/details, while bookings with neither a linked nor custom hotel name are counted separately as unassigned. Revenue is excluded because operations can use different currencies and no conversion policy was approved.
- Filters: `from` and `to` in `Y-m-d`; default to the current calendar month; reject reversed ranges and ranges longer than 366 days. Filter by operation `trip_date`. Optional `status` selects a detail list and is limited to 20 characters; optional `page` is a positive integer.
- Authorization: existing accounting admin role plus `trip_hotels.view`; use the existing system-permission middleware and route-to-module mapping.
- Tenant isolation: constrain tenant ownership on every joined tenant-owned table, not only the query's base model. Do not fetch raw production/customer rows.
- Detail behavior: selecting a status loads only that status' records, with a fixed page size of 25; pagination retains the date and status filters. Status comparisons are case-insensitive and trimmed; normalize null, empty/whitespace, and case-insensitive `unknown` values into the `unknown` group. Hotel display prefers a custom per-booking name, then the tenant-valid linked hotel. Show only booking reference, trip name, optional hotel name, trip date, passenger counts, and status—no customer contact or other PII.
- View contract: pass normalized `$from` / `$to`; `$summary` (`bookings`, `passengers`, `trips`, `hotels`, `unassigned_bookings`); `$tripReports` rows (`trip_id`, `trip_name`, `bookings`, `passengers`); `$hotelReports` rows (`hotel_id`, nullable for custom names, `hotel_name`, `bookings`, `passengers`); `$statusReports` rows (`status`, `bookings`, `passengers`); `$selectedStatus`; and a nullable paginated `$bookingDetails` list with `booking_id`, `trip_name`, `hotel_name`, `trip_date`, `adults`, `children`, `infants`, and `booking_status`. Include all statuses in aggregate totals. Use SQL aggregation and bounded pagination; the staff custom hotel name is stored on the existing operation row.
- Ownership: backend owns controller/query; frontend owns the Blade page, navigation link, and translations; QA owns report, validation, details, access-control, and tenant-isolation feature tests.
- Acceptance: correct aggregates and detail rows for selected statuses; validated date/status/page filtering; permission and cross-tenant isolation; bilingual Arabic RTL / English LTR rendering; no N+1 queries, PII exposure, or writes.

## Admin company booking statement

**Status: IMPLEMENTED IN THE WORKING TREE; migrations have not been run and deployment is not verified.**

- GET remains `GET /operation-resources/companies/statements` (`accounting.company-statements`), with booking filtering on `operations.id_company` and original-currency summaries. Collection eligibility is separately calculated from EGP posted journal entries linked through `operations.accounting_entry_id`.
- POST is `POST /operation-resources/companies/statements/transfers` (`accounting.company-statements.transfer`). It accepts the statement-bound company ID/token, amount, tenant-owned destination account ID, date, optional reference/notes, and UUID request key. Currency is resolved server-side as EGP; the browser does not choose it.
- Only balanced, posted, tenant-consistent entries for confirmed/paid EGP operations with an actual debit to account `1201` contribute. Cancelled, refunded, refund-pending/partial-refund, unposted, unsupported-currency, and inconsistent entries are excluded. COM balances and `operations.amount_remaining` are not used. Unattributed posted credits to 1201 or invalid prior collection journals block collection instead of being guessed.
- Collection accounting is debit the explicitly designated active asset cashbox/bank account and credit tenant account `1201` for the same amount. The collection record stores company, EGP currency, source/destination account IDs, date, reference, receiver, journal ID and notes. Revenue, historical COM balances, and existing booking entries are unchanged.
- Authorization is the existing accounting-admin role plus `companies.view` for GET and `companies.create` for POST, with CSRF protection. A user/company/tenant-bound HMAC token prevents changing the company ID after opening the statement. All IDs are revalidated server-side.
- Processing locks the tenant-owned company row, recalculates the balance inside a database transaction, and writes the deposit, balanced posted journal and audit row atomically. Tenant-scoped request-key uniqueness prevents duplicate posting; posted collection journals are excluded from ordinary edit/delete/unpost/bulk-delete/account-wipe paths.
- Schema support is additive: the pending create migration adopts an existing collection table without recreating it; the later reconciliation migration adds missing collection fields, explicit `accounts.is_cashbox` (default false) and `accounts.is_active` (default true), and missing idempotency/history indexes. Existing accounts are not automatically designated as cashboxes.
- Until the migrations are applied to an approved environment, the feature remains unavailable. Do not run hosted/production migrations or deploy without separate human approval. SQLite tests do not establish MariaDB row-lock behavior.

## Extra Fun P0 API proposal

**Status: PROPOSED, not implemented or client-approved.** Existing `/api/v1` legacy routes remain separate. The committed implementation applies the temporary exactly-one-company guard described above; new client-bound endpoints and channel authorization are not implemented.

### Ownership and authorization

- Each `api_client` belongs to exactly one tenant and one company.
- Each `sales_channel` belongs to exactly one tenant and company and resolves exactly one active currency from the existing global `currencies` table.
- One API client may access one or more channels only when they have the same tenant and company as the client. A multi-company integration uses separate clients.
- New routes authenticate an API-client credential, then resolve the authorized channel/company/currency server-side. `company_id` and `currency_id` are not authority selectors; an inconsistent supplied value is rejected.
- Legacy tenant keys continue to authenticate only existing routes during migration, subject to the temporary company guard. Do not copy one legacy key hash to multiple clients. A single mapped integration may retain the existing secret only after explicit owner mapping; otherwise issue a distinct key, overlap for an observed transition, then revoke the old key after owner sign-off.
- Scopes are proposed as `catalog:read`, `availability:read`, `quotes:create/read`, `reservations:create/read`, and `bookings:create/read/manage`. Final scope names require contract approval. Rate limits should key on API client, with optional IP limits.

### Proposed endpoints and lifecycle

| Method and path | Proposed contract |
|---|---|
| `GET /api/v1/catalog/products` | Read visible `trips` and configured variants/categories for the authorized channel. |
| `GET /api/v1/availability` | Read published slots and calculated availability. No hold. |
| `POST /api/v1/booking-quotes` | Calculate and persist an immutable server-side price snapshot. No slot/resource lock or capacity allocation. |
| `GET /api/v1/booking-quotes/{public_id}` | Read only a quote owned by the authenticated client/channel. |
| `POST /api/v1/booking-reservations` | Require an unexpired quote and `Idempotency-Key`; atomically create temporary slot/resource holds. |
| `GET /api/v1/booking-reservations/{public_id}` | Read only the caller's reservation state, expiry, and allocation summary. |
| `POST /api/v1/booking-reservations/{public_id}/booking` | Require a valid unexpired hold and `Idempotency-Key`; create one existing `operations` booking and convert the hold atomically. |

Quotes and reservations have separate persisted expirations; the numeric TTLs require owner/client approval. Expiry is evaluated using server UTC time. Same scoped idempotency key and canonical body replays the same response and original expiry; reuse with a different body returns `409`; replay does not extend an expired hold. One quote may create at most one successful reservation, and a reservation may convert to at most one operation.

The existing `POST /api/v1/bookings` remains unchanged for legacy-only trips. Once a trip is capacity-managed, requests that bypass reservations must return `409 availability_required`. Every staff/API writer must use the same allocation service before such a trip is enabled.

All endpoint details remain proposals until the client/owner decisions and sanitized schema/engine evidence in the blueprint are resolved. No test or implementation status is implied by this contract draft.

## Tenant backup and public ticket contracts

### Tenant backup endpoints

- Status: VERIFIED
- Methods and paths: `POST /api/backup`, `GET /api/backups`, `GET /api/backups/{name}`, `POST /api/restore/{name}`, `POST /api/restore-file`
- Authentication and authorization: authenticated accounting administrator; each file operation is scoped to the initialized tenant.
- Purpose: create, list, download, and restore the active tenant's accounting backups.
- Compatibility: response shapes, snapshot format, and backup names remain unchanged. Backups are stored under a tenant-specific local directory. Snapshot rows that identify another tenant are rejected before creating a safety backup or changing data. Existing files in the former shared root directory remain untouched and are not exposed through tenant endpoints because their ownership cannot be verified.

### Public ticket verification

- Status: VERIFIED
- Method and path: `GET /ticket/{token}`
- Purpose: display a ticket to a bearer of its existing unique, unguessable token.
- Authentication and authorization: anonymous access remains available only through the ticket token; ticket and operation queries use the token's tenant context.
- Compatibility: public links using numeric ticket IDs are no longer supported and return not found. Newly generated ticket QR codes use the token. Authenticated staff PDF and download routes keep their existing paths and tenant-scoped model binding.

### Staff customer ticket delivery

- Status: IMPLEMENTED
- Routes: `GET /staff/operation/createOperations`, `POST /staff/operation/save`, and `GET /ticket/{ticket}/download`
- Customer selection: the booking form may submit an optional `customer_id`; the ID must belong to the current tenant. The existing customer-creation modal remains available and attaches the new customer to the draft operation.
- Delivery: each successful booking save with an associated customer who has a valid email address synchronously sends an email containing the existing token-based public ticket URL. A queue worker is not required, and resubmitting a booking can send the link again. The email link is a bearer credential; anyone who receives it can view the ticket.
- Fallback: if no customer is selected or the selected customer has no valid email, the staff member is sent to the ticket-download page. The PDF download control becomes available after a five-second countdown and requires an explicit click. The page never starts a download or redirects automatically.
- Failure behavior: mail transport errors do not undo a saved booking; the staff member returns to the operations dashboard with an explicit error. A real, explicitly supported delivery transport (such as configured SMTP) is required; SMTP must use implicit TLS (`smtps`) or enforce STARTTLS (`require_tls`). Unknown transports and `log`, `array`, or `null` transports anywhere in a failover/round-robin chain are rejected so bearer ticket URLs are not written to logs.
- Schema: no database changes are required.

## Supplier financial accounts and statements

**Status: IMPLEMENTED in the working tree; the migration has not been run, and deployment is not verified.**

- `GET /operation-resources/suppliers` remains the supplier directory. New suppliers are linked atomically to a tenant-owned subsidiary liability account. `POST /operation-resources/suppliers/{supplier}/account` safely creates the account for an existing unlinked supplier; the Artisan backfill command previews by default and requires `--apply` to write.
- `GET /operation-resources/suppliers/{supplier}/statement` displays the supplier account ledger with `from` / `to` date filters, opening and closing payable balances, debit/credit totals, and posted history. It calls the existing `AccountingController::ledger` calculation; it does not maintain a second balance or ledger. Payables are displayed as credit minus debit.
- `GET /operation-resources/suppliers/{supplier}/statement/export.xlsx` is supplier-bound and reuses the existing general-ledger Excel export. The account/date filters are resolved server-side from the tenant-owned supplier.
- `GET /operation-resources/suppliers/{supplier}/transactions/create/{type}` renders a form. `POST /operation-resources/suppliers/{supplier}/transactions/{type}` accepts `liability`, `payment`, `opening`, or `adjustment`; it requires a positive amount, `currency_code=EGP`, tenant-owned counter-account and region, ISO date, UUID `request_key`, and appropriate reference/notes. Adjustments additionally require `direction=increase|decrease`.
- `POST /operation-resources/suppliers/{supplier}/transactions/{transaction}/reverse` requires a date, reason, and UUID request key. It creates a new inverse posted journal and never edits the original.
- Authorization: existing accounting-admin role plus `supplier_accounts.update`, `supplier_statements.view`, and `supplier_transactions.create/update` as appropriate. All supplier and account references are tenant-scoped and revalidated.
- Accounting: liability/opening/adjustment increases debit the selected expense/asset/equity account and credit the supplier subsidiary; payments debit the subsidiary and credit an explicitly designated active cashbox/bank asset. The journal and supplier-transaction metadata are written atomically, balanced, posted, EGP-only, and request-key idempotent. Payments and liability-reducing adjustments cannot exceed the posted payable balance.
- Generic journal mutation/import, account edit/delete/import/budget, bulk-delete, account-wipe, and backup-restore paths protect supplier-linked accounts and posted supplier journals. Legacy backups without supplier data are rejected when supplier financial history exists.
- The new additive migration creates parent-account metadata, supplier account links, and the supplier transaction ledger. Its rollback refuses to remove linked accounts or posted supplier transactions. No migration or hosted database operation has been run. SQLite tests do not establish hosted-engine lock behavior; migration and deployment require separate approval.
