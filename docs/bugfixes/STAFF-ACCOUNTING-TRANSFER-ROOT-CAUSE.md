# Staff-to-accounting transfer: root-cause investigation

**Status: ROOT CAUSE REPRODUCED AND FIXED LOCALLY; Hostinger deployment parity remains unverified.**

## Local database inspection

The current `.env` configures Laravel's `mysql` driver to `127.0.0.1:3307`, database `myapp`. The existing Laravel connection succeeded and reported server version `26.7.0`. No username, password, or other credentials were displayed. This differs from the remote host recorded in the earlier investigation checkpoint; the current local configuration was not used to access production.
The local checkout is branch `feature/extra-fun-platform` at `a3fda1164e25c18e5bb25178f3f3693295860164`; this does not establish Hostinger's deployed revision.

Read-only schema inspection found:

- `operations.id` and `operation_assignments.operation_id` are both `BIGINT UNSIGNED`; the assignment column is `NOT NULL` and has a foreign key to `operations.id`.
- `operations.accounting_entry_id` is nullable, unique, and references `journal_entries.id`.
- `journal_entries` and `journal_lines` have tenant foreign keys; journal lines also reference their entry and account.
- The applied migration records include the operation-assignment, accounting-entry, and tenant migrations. Relevant live column types and constraints match those migrations.
- `staff_region_assignments` references `users.id` and `regions.id`, and is tenant-scoped; `staff_profiles` references `users.id`, `departments.id`, and `tenants.id`.
- Local counts: 39 operations and 21 assignments. Aggregate checks found no orphan operation references, assignment/operation tenant mismatches, duplicate same-resource assignments, orphan accounting links, accounting-link tenant mismatches, journal entries without lines, unbalanced journal entries, or journal-line/entry tenant mismatches.
- Staff-region aggregate checks found no orphan user/region references or tenant mismatches.

Only schema metadata and aggregate counts were reported; no personal or financial row values were displayed.

## Confirmed request/data-flow root cause

Database mapping was not the source. The controller selects `operation_assignments.*`, Eloquent returns integer `operation_id` attributes, and the rendered rows use those attributes. The controller's strict `integer`, `distinct`, and tenant-aware existence rules are correct.

The malformed value was introduced while Blade compiled the checkbox markup. In `DashboardTemplateTranslator::compile`, Blade expressions were replaced with HTML-comment placeholders such as `<!--DASHBOARD_EXPRESSION_0-->`. The later text-node matcher `>([^<>]+)<` treated the `>` and `<` inside those placeholders as HTML text-node boundaries. For the checkbox:

```html
value="{{ $assignment->operation_id }}" aria-label="تحديد العملية {{ $assignment->booking_id }}"
```

the static fragment between the two Blade expressions (`" aria-label="تحديد العملية`) was mistaken for visible text and wrapped in a translation echo. HTML escaping then converted its quotation marks to `&quot;`, leaving the label fragment inside the browser's checkbox `value`. The browser consequently submitted a nonnumeric string in `operation_ids[]`.

Evidence:

- Before the fix, compiling and rendering the actual local assignment partial produced 3 eligible checkboxes and all 3 had nonnumeric values, although their backing Eloquent attributes were integers.
- The earlier failed request diagnostic recorded a single 51-character nonnumeric string at `operation_ids.0`. The exact value was intentionally not logged, so its bytes cannot be compared to the reproduced local value. The malformed value shape is reproduced by the same markup/compiler path.
- After the fix and recompiling the local views, all 3 eligible checkboxes had numeric values and remained associated with `accounting-form`.
- The request method/content type and infinite-scroll implementation do not mutate checkbox values; the AJAX path renders the same partial.

## Fix and remaining limits

`DashboardTemplateTranslator` now uses placeholders without HTML angle brackets and treats those placeholders as protected dynamic expressions while translating text nodes. This prevents tag boundaries from being fabricated inside HTML attributes while retaining translation around dynamic text.

The local database, source code, and local rendered output are verified. No production connection was made. Hostinger's deployed commit, served HTML/JavaScript, database schema, and post-deployment behavior remain unverified. If Hostinger runs this source, it can exhibit the same compiler defect; production verification is still required after a safe deployment and compiled-view cache refresh.
