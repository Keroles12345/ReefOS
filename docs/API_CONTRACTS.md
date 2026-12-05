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

## Accounting chart hierarchy

- **Status: IMPLEMENTED** for the authenticated accounting routes in `routes/web.php`.
- `POST /api/accounts` and `PUT /api/accounts/{id}` accept an optional `parent_account_id` referencing an account in the active tenant. A child inherits the parent's type when no type is supplied; a different type, self-parenting, and cycles are rejected. On create, omitting the parent makes the account a root; on update, omitting it preserves the existing link and explicit `null` makes a custom account a root. Shared/system account parent links remain protected.
- `GET /api/accounts/tree` nests tenant-owned children under their parent. The chart and tree pages expose adding a child from an account row. System/shared account names may be customized for the active tenant, while their account number/type remain protected; tenant provisioning preserves those custom names.
- Authorization remains the existing `accounts.create` / `accounts.update` system permissions and accounting-role middleware. Focused verification: `php artisan test --filter=AccountsTreeTest`.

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

- Status: IMPLEMENTED; supplier operation-cost extension is approved and in progress.
- Methods and paths: `POST /api/backup`, `GET /api/backups`, `GET /api/backups/{name}`, `POST /api/restore/{name}`, `POST /api/restore-file`
- Authentication and authorization: authenticated accounting administrator; each file operation is scoped to the initialized tenant.
- Purpose: create, list, download, and restore the active tenant's accounting backups.
- Compatibility: retain endpoint response shapes and backup names. New snapshots use `smartaccounting-mysql-v2`; restore accepts v1 only when neither the current tenant nor the candidate snapshot contains operation-derived supplier costs. V2 includes self-contained supplier/resource cost snapshots and operation/assignment/accounting-link references. Restore validates these against current tenant operations and assignments; it does not overwrite or delete the operational tables. Missing or changed live references reject restore before a safety backup or database mutation. Snapshot rows that identify another tenant are rejected. Existing files in the former shared root directory remain untouched and are not exposed through tenant endpoints because their ownership cannot be verified.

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
- Schema: staff bookings require a hotel name even when transfer is disabled. The hotel association/custom name is retained for hotel reports, while `operations.without_transfer` records the transfer choice; its additive migration must be applied before the no-transfer option can be saved.

## Supplier financial accounts, operation costs, and statements

**Status: Supplier subledger and operation-cost behavior are implemented in the working tree. No deployment or migration status is implied.**

- `GET /operation-resources/suppliers` remains the supplier directory. New suppliers are linked atomically to a tenant-owned subsidiary liability account. `POST /operation-resources/suppliers/{supplier}/account` links an existing unlinked supplier; `suppliers:link-accounts` previews by default and requires `--apply` to write.
- `GET /operation-resources/suppliers/balances` renders the Arabic **كشف أرصدة الموردين** dashboard. Optional `search`, `status`, `from`, and `to` filters are tenant-scoped; dates are inclusive `journal_entries.entry_date` values and must satisfy `from <= to`. Opening is the posted payable balance before `from`; period liabilities/payments are shown separately; closing is the posted balance through `to` (today when omitted). The dashboard includes supplier/account identifiers, last transaction date, payable/advance/settled status, pagination, summary cards, and statement links. Balances derive from posted journal lines only.
- `GET /operation-resources/suppliers/balances/export.xlsx` exports the same validated and filtered dashboard data.
- `GET /operation-resources/suppliers/booking-statements` is an admin-only, tenant-scoped server-rendered report modeled on the company booking statement. It always lists completed bookings assigned to the selected supplier's external boats or vehicles; this operational list does not create or imply a payable. When the supplier-accounting schema and linked account are ready, the report shows the supplier ledger's posted credits, posted debits, and net payable independently of the operation-cost schema; paying from a cashbox debits the supplier liability and reduces the payable, without directly changing revenue. When the operation-cost schema is also available, the report shows posted operation-cost entries by booking/resource, booking and cost-entry counts, and total posted booking costs; reversed or unposted operation liabilities are excluded. Supplier payments are not assigned to individual bookings, so the booking-cost rows show costs only; do not imply per-booking paid or remaining amounts. The booking and cost tables paginate independently with `assigned_page` and `cost_page`. Until the operation-cost schema is available, the report displays an explicit notice while retaining the operational booking list.
- The supplier booking statement includes a general-payment panel and posted-payment history when the supplier-accounting schema and linked supplier account are ready; this readiness is independent of operation-cost snapshot columns. The panel reuses `POST /operation-resources/suppliers/{supplier}/transactions/payment` and the existing `supplier_payments.create` permission. A payment debits the supplier liability subaccount and credits an explicitly selected active tenant-owned cashbox/bank asset, in EGP. Payments may exceed the current payable; the excess remains a supplier debit balance/advance. History is supplier-wide and never allocates payments to individual bookings. Reversed payments remain visible with their reversal status. Successful inline submissions may return to this report through the fixed `return_to=booking_statement` target; requests without that target retain the supplier-ledger redirect.
- `GET /operation-resources/suppliers/{supplier}/statement` displays the posted supplier ledger using the same inclusive entry-date semantics: opening before `from`, period debit/credit, and closing through `to` (default today). It reuses the existing ledger calculation; no separate balance engine is introduced. Payables are credit minus debit, and debit/advance balances remain visible. Operation-derived liability rows show their linked booking number, trip name, and trip date when the tenant-scoped operation record is available; manual transactions have no booking association.
- `GET /operation-resources/suppliers/{supplier}/statement/export.xlsx` exports the tenant-bound statement and operation-cost snapshot details.
- Existing manual transaction forms and `POST /operation-resources/suppliers/{supplier}/transactions/{type}` continue to support `liability`, `payment`, `opening`, and `adjustment`; they require a positive amount, `currency_code=EGP`, active eligible tenant-owned counterpart and region, ISO date, UUID `request_key`, and appropriate reference/notes. Adjustments require `direction=increase|decrease`. Operation-derived liabilities are created only by operation financial posting, never by assignment or this manual endpoint.
- `POST /operation-resources/suppliers/{supplier}/transactions/{transaction}/reverse` requires a date, reason, and UUID request key; it creates an inverse posted journal and does not edit the original.
- Admin-only supplier directory/resource management remains the baseline. Accountants may use balances, statements, reports, and explicitly permitted transaction actions only with per-user `system.*` permissions. The permission names are `supplier_balances.view`, `supplier_statements.view`, `supplier_reports.export`, `supplier_transactions.create`, `supplier_payments.create`, `supplier_adjustments.create`, and `supplier_reversals.reverse`. Unmanaged-accountant defaults do not implicitly grant supplier permissions; no accountant receives permissions automatically.
- The only payable parent is each tenant’s existing account `2101` named exactly `الموردون (الدائنون)`, active and a root liability account. Missing or conflicting configuration fails closed; no substitute is created and chart data is not silently repaired.
- For each external boat or vehicle assignment, actual operation financial posting creates one supplier liability entry: debit the tenant's active `مصروف تشغيل المراكب الخارجية` or `مصروف تشغيل السيارات الخارجية` account, selected by resource type, and credit the linked supplier subaccount. Missing accounts are created on the first cost posting with the first unused tenant-scoped account number beginning at 5201; existing same-name accounts must pass expense eligibility checks and are never silently repaired. Account creation is tenant-locked, audited, and part of the posting transaction. Required supplier-accounting schema columns are checked first; incomplete schema returns an actionable 503 and rolls back posting rather than causing an undefined-column failure. Assignment alone creates no accounts or liability. Fixed cost uses `supplier_price`; per-participant cost uses `supplier_price × (adults + children + infants)`, including infants and applying the full passenger count separately to each assigned external vehicle. External vehicle setup in both admin resource management and staff daily-ops requires a positive supplier price and a cost basis; internal vehicles do not require supplier pricing. Existing vehicle cost basis defaults to `fixed`. Resource, supplier, participant, rate, cost, operation, assignment, and operation-journal references are snapshotted. The operation revenue entry, cost entries, supplier transaction rows, audit rows, and operation accounting link share one database transaction. Revenue is allocated to unique assigned boats when present, with deterministic cent remainder handling; when an operation has vehicles but no boat, revenue is allocated to those vehicles instead. Vehicles receive no revenue when boats are present. Historical entries are unchanged.
- Generic journal mutation/import, account edit/delete/import/budget, bulk-delete, account-wipe, and backup-restore paths continue to protect supplier-linked accounts and posted supplier journals. V2 backups preserve operation-cost snapshots and references; restore validates their complete supplier/journal invariants and live operation/assignment relationships before replacing data. V1 restore is rejected when it would lose operation-cost data.
- An additive migration adds resource cost basis and nullable operation-source/snapshot columns to supplier transactions. Rollback refuses to remove linked supplier accounts, posted supplier transactions, operation-cost snapshots, or non-default cost-basis data. No production database access, migration, deployment, or commit is authorized by this contract.

## Inventory page and stock accounting

**Status: IMPLEMENTED locally; migration and deployment are not verified.**

- `GET /inventory` renders the authenticated tenant’s active stock items, quantity, moving-average unit cost, carrying value, and recent posted movements.
- `POST /inventory/items` creates a named item and unit with a zero opening balance. `PUT /inventory/items/{item}` updates only its name and unit; items and posted movements are not deletable.
- `POST /inventory/purchases` accepts an item, positive quantity (up to three decimal places), unit cost, `payment_method` (`cash` or `credit`), date, active region, optional reference/notes, and UUID request key. Cash purchases require an active tenant cashbox/bank account and post debit to `1301`, credit to that account; arbitrary supplier counteraccounts are rejected. Credit purchases require an active tenant supplier with a linked account and post debit to `1301`, credit to the supplier subaccount through `SupplierAccountingService`, creating a linked supplier transaction. The movement records the selected supplier/payment method.
- `POST /inventory/withdrawals` accepts an item, quantity, active expense account, date, active region, optional reference/notes, and UUID request key. It posts debit to the selected expense and credit to `1301` at moving weighted-average cost. It rejects insufficient stock.
- **Authorization:** the `inventory` system-permission module exposes `view`, `create`, and `update`. The superadmin can assign these per tenant admin/accountant; accountants receive no access unless explicitly granted. All write routes also require the admin/accountant role. Navigation is permission-gated.
- **Accounting precondition:** each tenant must already have active asset account `1301`. The feature never creates or reclassifies it. Journal amounts use the existing accounting amount convention (no currency conversion); every movement requires an active tenant region.
- **Atomicity/tenant isolation:** stock movement, item balance, posted balanced journal, and audit log are updated in one transaction with an item row lock. Tenant-owned IDs are checked server-side. The request key is tenant-unique and a retry with a different payload is rejected.
- **Restore concurrency:** every tenant-scoped web write request and backup restore locks the tenant row for the request/restore transaction, serializing changes to backup-covered data for that tenant. Reads remain unlocked. Out-of-band scripts or database writers must not mutate tenant backup data during a restore.
- **Backup compatibility:** backups created with the inventory schema use `smartaccounting-mysql-v3`. Restore accepts inventory data only when current inventory and linked journal/account history exactly matches the snapshot; old v1/v2 snapshots cannot be restored after inventory records exist.
- **Ownership:** one administrative inventory page; no warehouse/bin/lot management, supplier invoice-line capture, or negative-stock support is included.

## Regional staff bookings

**Status: implementation contract. No database migration or deployment is included.**

- `GET /staff/bookings` renders a distinct staff page; `GET /staff/bookings/feed` returns the shared audit-page infinite-scroll contract (`html`, `nextPageUrl`, `hasMore`, `summary`) and uses the existing `public_html/js/infinite-scroll.js` loader. Filters are `q` (booking number, customer name, linked/custom hotel), `region_id` (active assigned regions only), inclusive `trip_date_from`/`trip_date_to`, and `booking_status`. Results use stable 10-item pagination, scoped before searching or pagination.
- `GET /staff/bookings/{operation}` displays a booking; `GET /staff/bookings/{operation}/edit` and `PUT /staff/bookings/{operation}` manage edits. All booking lookups must begin with `StaffRegionAccess::operationQuery()`; inaccessible IDs return 404. The dashboard’s booking preview/count must not expose booking data without `staff_bookings.view`.
- The editable booking data includes customer/company/trip/hotel/transfer details, trip date/time, passenger counts, room number, notes, extras, currency, prices, discount, tax, payment method, and manually recorded paid amount. Booking lifecycle status, booking number, ticket token, and recorded payment rows (including cash collections and gateway payments) are not editable through this form. Financial changes must be rejected when they would invalidate recorded payments or posted accounting entries. While those records lock financial editing, changes to company, trip, or passenger counts that could invalidate posted accounting context must also be rejected. Edits must preserve existing booking lifecycle/payment-state invariants; do not make a booking paid or unpaid by silently changing `booking_status`. Use the existing payment/accounting workflows where a lifecycle transition or ledger adjustment is needed.
- `staff_bookings.view` and `staff_bookings.update` are explicit staff permissions. Super Admin grants them to a tenant admin; the admin may delegate only granted actions to staff. Reprinting additionally requires `tickets.view`; only staff with that permission receive ticket IDs/URLs or reprint actions, and both authenticated ticket download and PDF routes must verify the ticket’s operation is region-accessible. The public `/ticket/{token}` contract remains unchanged.
- No migration is required. Do not query or modify production data as part of implementation or verification.
