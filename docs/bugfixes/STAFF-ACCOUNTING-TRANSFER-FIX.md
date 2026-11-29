# Staff-to-accounting transfer: fix and handover

**Status: LOCAL SOURCE FIX VERIFIED; Hostinger deployment and production behavior remain unverified.**

## Change

Updated `DashboardTemplateTranslator` so protected Blade-expression placeholders cannot be mistaken for HTML tag boundaries by the text-node translation pass. Dynamic text remains independently translatable, while HTML attributes remain intact. Added a regression test that renders a numeric operation ID beside an Arabic `aria-label` and confirms the value is still numeric and the accessible label is preserved.

Removed the temporary local diagnostic logging added during the investigation. The accounting controller's validation and posting logic were not relaxed or coerced:

- `operation_ids` remains a required array, 1–100 elements.
- Each item remains required, integer, distinct, and tenant-existence checked.
- Staff/region authorization, transaction boundaries, duplicate-posting checks, and journal logic are unchanged.

## Verification

- The new regression test failed before the fix: the rendered value contained escaped `&quot; aria-label=...` text.
- `php artisan test tests/Feature/DashboardLocaleTest.php --filter='dynamic_checkbox_id|dashboard_templates_compile|dashboard_blade_text_and_javascript_literals|blade_expression_string_literals'` — passed, 4 tests and 16 assertions.
- `php artisan test tests/Unit/OperationAssignmentControllerTest.php` — passed, 3 tests and 9 assertions.
- `php artisan test tests/Feature/StaffRegionAccessTest.php` — passed, 1 test and 8 assertions.
- `php artisan test tests/Feature/TenantIsolationTest.php` — passed, 2 tests and 13 assertions.
- `php artisan view:cache` — passed.
- Pint, PHP syntax checks for the changed PHP files, and `git diff --check` — passed.
- Actual local database-backed partial render — 3/3 eligible checkboxes numeric, with the expected form association.
- Local database inspection was read-only; schema and aggregate consistency results are recorded in `STAFF-ACCOUNTING-TRANSFER-ROOT-CAUSE.md`.
- The full `DashboardLocaleTest` run currently has 2 failures (`arabic_is_the_default_dashboard_locale` and `standalone_superadmin_login_page_is_translated_and_has_a_language_switcher`) alongside 8 passing tests. These broader locale expectations are not part of this targeted fix and require separate baseline investigation.

## Deployment and verification

No migration or database change is needed. After deploying the source change to Hostinger, from the Laravel application directory:

```text
php artisan view:clear
```

If the deployment process precompiles views, run `php artisan view:cache` after the source update and confirm it completes. Then verify in the browser that a selected checkbox has a numeric `value` matching its `operation_id`, and that the POST's `operation_ids[0]` matches it. Confirm the deployed commit and test one valid transfer and one invalid nonnumeric request. Do not remove strict validation.

No production connection, database modification, migration, or deployment was performed. Hostinger verification remains required before declaring the issue resolved in production.
