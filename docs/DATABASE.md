# Database Design and Migration Safety

## Evidence boundary

The inventory below is **verified from checked-in migrations, models, query code, and tests**, not from live database introspection. Local PHP exposes PDO `mysql` and `sqlite`; an in-memory SQLite connection reports version `3.53.4`. PHPUnit is configured for SQLite `:memory:`. The active local development database engine/version, Hostinger production engine/version, live schema, storage engine, isolation, migration ledger, and staging parity remain **UNVERIFIED — REQUIRES CONFIRMATION**. No live database was connected to for this preparation.

## Verified existing schema relevant to Extra Fun

| Existing table | Verified shape and relationships |
|---|---|
| `tenants` | Tenant identity/status and existing tenant API key prefix/hash, expiry, last-used, and scopes. Existing API credentials are tenant-bound, not company/channel-bound. |
| `companies` | Tenant-owned company records. The tenant migration adds nullable `tenant_id` FK with `nullOnDelete` and backfills existing rows. |
| `currencies` | Shared/global currency table with unique `code`, symbol, exchange rate, default and active flags; it has no tenant ownership in the inspected creation migration. |
| `trips` | Canonical catalog entity; existing fields include name, time, description, status and later region/content fields. `tenant_id` is added by the tenant migration. `operations.id_trip` references `trips`. |
| `prices_company` | Creation migration uses `id_company`, `id_trip`, `id_currency`, `price_adult`, `price_child`, `price_infant`, and `created_at`, with restrictive FKs to companies/trips/currencies. Tenant migration adds nullable `tenant_id` and backfills rows. No company/trip/currency composite unique constraint is shown. |
| `Prices_company` model | `$fillable` lists `company_id`, `trip_id`, `currency_id`, `adult_price`, `child_price`, and related names; default relation keys also differ from the physical migration columns. Direct query-builder callers and the API test fixture use the physical migration names. Repository search found no direct use of this model. This is a verified repository-level mismatch; live schema remains unverified. |
| `extras` | Existing tenant-owned catalog with name, price, tax rate and status. No verified inventory quantity is present in the creation migration. |
| `operation_extras` | Existing operation/extra FKs, price/quantity/amount snapshot, unique `(operation_id, extra_id)`; operation delete cascades, extra delete is restricted. Tenant migration adds nullable `tenant_id`. |
| `operations` | Existing booking record references trip, company, customer, optional trip/hotel, currency and creator; stores trip date/time/pickup, adult/child/infant counts, price/totals/payment and status fields. The customer FK name changes during migration history; the model and current API use `customer_id`. `booking_status` and tenant ownership are additive. The checked-in `2026_11_30_000002_add_custom_hotel_name_to_operations_table` migration adds nullable `custom_hotel_name` for staff-entered per-booking hotel names; the migration has not been run against the hosted database. |
| `vehicles` | Existing tenant-owned fleet resources require a vehicle type, region, status and code. The additive `capacity` column is an unsigned integer defaulting to `20`; existing vehicles receive 20 seats when the column is added, and new vehicles default to 20 when capacity is omitted. A supplied positive capacity overrides the default; the planner warns above capacity without blocking assignments. |

| `tenant_api_idempotency_keys` | Existing tenant-scoped key hash, request hash, response/status, optional operation FK, and timestamps; unique `(tenant_id, key_hash)`. |
| `operation_status_history` | Existing tenant/operation lifecycle history with actor, reason, and timestamps. |
| `operation_assignments` | Existing operation, boat/vehicle type, untyped `resource_id`, optional driver, and date; uniqueness is per operation/type/resource/date. It is not a time-interval reservation ledger. |

**Database location and vehicle capacity migration (2026-11-30):** The project owner confirms that the working database is hosted on a server. `2026_11_07_000001_add_capacity_to_vehicles_table` was applied with the scoped Artisan migration command and verified as `Ran` on the Laravel-configured database connection. The exact server endpoint and environment are intentionally not recorded here; agents must use the authorized Laravel runtime connection and confirm the intended target before future database writes. Do not use or copy SFTP credentials as database connection details.

**موقع قاعدة البيانات وترحيل سعة المركبات (2026-11-30):** أكد مالك المشروع أن قاعدة البيانات المستخدمة مستضافة على خادم. تم تطبيق الترحيل `2026_11_07_000001_add_capacity_to_vehicles_table` بأمر Artisan محدد، والتحقق من ظهوره بحالة `Ran` عبر اتصال Laravel بقاعدة البيانات. لم يُسجّل عنوان الخادم أو بيئته هنا؛ على الوكلاء استخدام اتصال Laravel المصرّح به والتحقق من الهدف قبل أي كتابة لاحقة على قاعدة البيانات. لا تستخدم بيانات SFTP أو تنسخها كبيانات اتصال بقاعدة البيانات.

The existing tenant migration adds nullable tenant FKs with `nullOnDelete`, then backfills current rows. That historical pattern is **not** the recommendation for new P0 tables: new tenant-owned rows should require `tenant_id`. Existing tenant columns are not tightened without sanitized data checks. Tenant consistency across new references must be validated transactionally and constrained with composite FKs where existing indexes and the confirmed engine safely permit.

## Proposed P0 migration dependency order

**Proposed only — no migrations have been created or run.** M0 is an evidence gate, not a schema migration.

| Order | Proposed schema group | Key design and dependencies |
|---|---|---|
| **M0** | Sanitized schema baseline | Confirm active local and target/staging engine/version, final columns/FKs/indexes/nullability, migration ledger, tenant integrity counts, and duplicate `prices_company` keys. Do not send credentials or row-level customer data. |
| **M1** | `sales_channels`, `api_clients`, `api_client_sales_channels` | Each client has one non-null tenant and company; each channel has one tenant/company and one required FK to global currency; unique tenant/channel code, API prefix, and client/channel pair. Deactivate/revoke rather than delete referenced records. |
| **M2** | `product_categories`, `trip_variants`, additive `trips` fields | `trips` remains the only product identity. Tenant-scoped public IDs/codes are unique. Category, trip, and variant references restrict deletion when used by bookings. |
| **M3** | Conditional `prices_company` extension; participant tables; `trip_extras` if required | Extend existing pricing only after schema/model and duplicate audit; add no unique price key until existing duplicates are resolved. Add per-person attributes only to the client-approved extent. Reuse `extras` and `operation_extras`. |
| **M4** | `availability_slots`, `slot_resources` | Depends on trip/variant and approved schedules/capacities. New rows require non-null tenant IDs, typed resource FKs, positive capacity, valid half-open time intervals, and tenant/time/resource indexes. Do not store `remaining_capacity`. |
| **M5** | `booking_quotes` and immutable quote lines/snapshots | Depends on API client, channel, pricing, catalog, and slot contract. Tenant/client/channel/company/currency/trip references are required; variant/slot nullable only where contract allows. Quotes create no inventory allocations. |
| **M6** | `booking_reservations`, reservation items, resource allocation items; nullable unique reservation FK on `operations` | Depends on quotes and slots. Unique quote-to-reservation and operation-to-reservation relationships; expiry/status indexes. Keep history and do not cascade-delete business records. |
| **M7** | New API route/auth and legacy compatibility behavior | No new idempotency table by default. Reuse the existing store with a tenant/client/endpoint-scoped derived hash. Keep legacy routes and tenant-key columns until mapped integrations cut over and an owner approves deprecation. |

**Current implementation note:** commit `574e19f57b7dc8e49ca1ef33d317ac46942eb878` contains the migration-free guard for company-sensitive legacy API paths. It requires exactly one company row per tenant and that company must be active, then constrains related reads/writes to it. The existing `tenant_api_idempotency_keys` schema remains unique by `(tenant_id, key_hash)`; the route additionally validates replay ownership against the bound company. Authorization is checked at request start; already-authorized in-flight requests may complete, while requests checked after a company/key change commits are denied. This does not provide database-enforced client/channel scope or strict mid-request cancellation. No migration has been created or run, and no target-engine concurrency guarantee is claimed.

New business/historical FKs should normally use `RESTRICT` and configuration records should be deactivated rather than deleted. Cascades are appropriate only for pure pivots or dependent records when the approved retention policy permits. Do not add a parallel products, extras, currencies, operations, payments, or idempotency system. Do not alter production or run destructive `down()` migrations.

## Change checklist

- Confirm sanitized live schema, engine/version, migration history, and data assumptions before implementation.
- Reconcile the `prices_company` physical/model discrepancy and audit duplicate/null/cross-tenant rows before touching its schema or adding uniqueness.
- Define exact columns, types, nullability/defaults, foreign keys, deletion behavior, constraints, and indexes for every proposed table.
- Check current data before adding uniqueness, `NOT NULL`, or composite constraints.
- Assess locks, table size, backfill strategy, and compatibility with old/new application versions.
- Use additive, staged migrations; document which rollback paths are safe before and after durable quote/reservation/booking data exists.
- Rehearse on a disposable environment matching the verified target engine/version; SQLite-only tests do not establish production lock behavior.
- Never run production migrations or data operations without explicit human approval.

## General company collections (EGP-only, implemented locally)

**Status: implementation and additive migrations exist in the working tree; no migrations or hosted database operations have been run. Deployment is not verified.**

- `CompanyCollectionBalanceService` derives company-attributed collectible EGP from balanced, posted journal entries linked by `operations.accounting_entry_id`, summing actual debit lines on the tenant's asset account `1201`. It does not use `operations.amount_remaining`, does not include `COM-{company_id}`, and excludes cancelled, refunded, refund-pending/partial-refund, non-EGP, unposted, and inconsistent bookings.
- When an EGP company booking is posted, its paid amount is debited to the custody account of the user who created the booking (`EMP-{by_created}`); any unpaid balance is debited to `1201`. Booking payments do not use `COM-{company_id}` or the user posting the journal.
- Previous collections reduce the subledger only when the deposit record and posted journal reconcile exactly: debit the recorded destination and credit 1201 for the recorded EGP amount. Legacy collection rows without verified 1201 source attribution are retained but are not subtracted. Unattributed 1201 credits or invalid attributed collection entries block further collection.
- New collections write a tenant-owned record and a balanced posted entry (debit selected cashbox/bank asset, credit 1201) in one transaction. A company-row lock, tenant/request-key uniqueness, per-request replay validation, company-bound statement token, server-side account/company checks, and audit row are used. Ordinary journal edit/delete/unpost/bulk-delete and account-wipe paths protect collection history.
- Cashbox eligibility is explicit: `accounts.is_cashbox` defaults false; `accounts.is_active` defaults true for compatibility. Only active tenant-owned asset accounts deliberately designated as cashbox/bank are selectable. Existing accounts are not automatically designated.
- The pending `2026_11_30_000001_create_company_collection_deposits_table` now skips creation when the existing table is present and has a non-destructive rollback. `2026_11_30_000003_add_company_collection_and_account_designations` adds missing nullable `currency_id`, `source_account_id`, `destination_account_id`, and `reference_number`, adds missing account flags, and checks for missing idempotency/history indexes before adding them. The `000003` suffix intentionally follows the user-owned, untracked `2026_11_30_000002_add_custom_hotel_name_to_operations_table.php`; that file remains untouched.
- The actual hosted table definition and migration ledger have not been re-inspected as part of this local implementation. The additive migration introspects columns/indexes at execution time and leaves existing rows and fields in place. If existing data violates a missing unique constraint, migration application should fail visibly; investigate duplicates before any retry. The migration is not authorized to run on a hosted or production connection.
- No historical journal, COM balance, 125 EGP discrepancy, 2,800 EGP missing posting, or 300 EGP missing posting is changed or backfilled. SQLite tests do not prove row-locking behavior on the hosted engine. Keep deployment and migration approval separate.

## Supplier financial subledger

**Status: additive implementation is in the working tree; `2026_12_01_000001_add_supplier_accounting` has not been run.**

- Each supplier is linked to one tenant-owned liability account through `suppliers.account_id`; the subsidiary account is a child of a dedicated `accounts.parent_account_id` payables parent. Existing unrelated accounts are not reclassified. A parent is reused only when its exact recognized name and liabilities type match; otherwise an unused four-digit code in current-liability group `21` is allocated. Account codes and IDs are tenant-scoped.
- `supplier_transactions` is tenant-owned metadata referencing the supplier, EGP currency, counter-account, and immutable journal entry. Amounts and balances are not duplicated in this table; balances derive from posted journal lines. Unique request keys, journal IDs, opening-balance suppliers, reversals, and supplier reference numbers guard duplicate actions.
- Supplier liabilities debit an eligible expense/asset counter-account and credit the subsidiary. Payments debit the subsidiary and credit an active tenant cashbox/bank asset explicitly designated by `accounts.is_cashbox`. Opening balances are posted through a journal entry, not `accounts.opening_balance`; only EGP is supported by this workflow.
- Statement display and Excel export reuse the existing general-ledger calculation by account number. Supplier payable presentation is credit minus debit; the shared ledger remains debit minus credit.
- Generic journals, imports, account mutations, and backup restore protect supplier accounts and supplier-posted entries. Backfill is available through `php artisan suppliers:link-accounts` (preview only) and `--apply`; no backfill was executed. Restore accepts only tenant-consistent supplier snapshots and refuses to discard or alter current supplier transaction history. Migration rollback refuses while supplier links or posted supplier transactions exist.
- The code uses tenant-row locking for account allocation and transaction posting. This has not been validated against the hosted database engine; SQLite tests alone do not prove production concurrency. Do not run migration or backfill against the hosted database without explicit approval.
