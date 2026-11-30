# MarinaX — Repository Engineering Instructions

## Language / اللغة
- Reply in the language used by the user's latest request. Support both Arabic and English; preserve the language selected by the user for follow-up messages.
- أجب بلغة أحدث طلب للمستخدم. ادعم العربية والإنجليزية، واستمر باللغة التي يختارها المستخدم في الرسائل التالية.

## Grounding and Safety
- Inspect repository files, current behavior, Git status, and project documentation before changing anything.
- Treat repository evidence as authoritative; do not invent stack, architecture, APIs, schema, or conventions.
- Preserve existing behavior and user changes. Avoid unrelated edits and dependencies.
- Never reveal secrets, tokens, credentials, or private data. Do not copy sensitive values into reports.
- Never use production data or run destructive operations against production.

## Database Connection and Changes
- The Laravel connection configured through the runtime environment (`DB_CONNECTION`, `DB_HOST`, and `DB_DATABASE`) is the source of truth for application database work. Do not infer the database location from `APP_ENV`; `local` does not prove that the configured database is local.
- اتصال Laravel المحدد في بيئة التشغيل (`DB_CONNECTION` و`DB_HOST` و`DB_DATABASE`) هو المرجع المعتمد للعمل على قاعدة بيانات التطبيق. لا تستنتج مكان قاعدة البيانات من `APP_ENV`؛ فقيمة `local` لا تثبت أن قاعدة البيانات محلية.
- Per project owner confirmation, this project's working database is hosted on a server. Use the Laravel-configured database connection for database work; do not assume the SFTP server is the database server or treat SFTP settings as database details.
- وفقًا لتأكيد مالك المشروع، قاعدة البيانات المستخدمة للمشروع مستضافة على خادم. استخدم اتصال قاعدة البيانات المحدد في Laravel؛ ولا تفترض أن خادم SFTP هو خادم قاعدة البيانات أو أن إعدادات SFTP هي بيانات اتصال قاعدة البيانات.
- The local SFTP profile is at `.vscode/sftp.json` and is excluded from Git by `/.vscode`. Only consult it for an explicitly authorized SFTP file-transfer task; never print, copy, commit, or send its values. It is not database connection information, and SFTP cannot run Artisan migrations.
- ملف إعداد SFTP المحلي موجود في `.vscode/sftp.json` وهو مستثنى من Git عبر `/.vscode`. لا تطّلع عليه إلا لمهمة نقل ملفات عبر SFTP ومصرّح بها صراحةً؛ ولا تطبع أو تنسخ أو ترفع أو ترسل قيمه. هذا الملف ليس بيانات اتصال قاعدة البيانات، ولا يمكن لـ SFTP تشغيل ترحيلات Artisan.
- Before database writes, inspect `php artisan migrate:status` using the intended application environment and confirm the target. Remote or production changes require explicit user approval. Apply only the approved migration/operation, then verify its result; never run destructive production commands.
- قبل الكتابة إلى قاعدة البيانات، افحص `php artisan migrate:status` باستخدام بيئة التطبيق المقصودة وتأكد من الهدف. تتطلب التغييرات على خادم بعيد أو الإنتاج موافقة صريحة من المستخدم. طبّق الترحيل أو العملية الموافق عليها فقط، ثم تحقّق من النتيجة؛ ولا تشغّل أوامر مدمّرة على الإنتاج.
- Avoid queries that expose production/customer rows. Prefer schema and migration metadata for verification.
- تجنّب الاستعلامات التي تكشف سجلات الإنتاج أو العملاء. فضّل التحقق باستخدام المخطط وبيانات الترحيلات.

## Workflow and Coordination
- The Manager is the single user-facing orchestrator. Follow the workflow defined in `.github/agents/manager.agent.md`.
- Architecture and task planning belong to Architect; implementation belongs to assigned specialists; independent review belongs to Reviewer; validation belongs to QA.
- Every task must have a bounded scope, inputs, outputs, ownership, dependencies, and acceptance criteria.
- Use `docs/API_CONTRACTS.md` and other shared docs as coordination artifacts. Record agreed changes before parallel work begins.
- Avoid concurrent edits to the same file. When ownership overlaps, sequence work or assign one integrator.
- Parallelism, delegation, worktrees, branch creation, commits, pull requests, and tool execution are capabilities of the host runtime—not guaranteed by agent prompts. Confirm available tools before claiming actions occurred.

## Git
- Do not commit directly to `main`.
- Do not force-push, merge, delete branches/worktrees, discard changes, or rewrite history without explicit approval.
- Before creating a branch/worktree, inspect status and ensure user changes remain untouched.
- Integrate reviewed branches only after required checks; retain work until integration is verified.
- Prefer PRs or equivalent review records when the host supports them.

## Quality
- Run relevant tests, lint, static analysis, build, and security checks only if the repository supports them and the environment permits.
- Record exact commands, outcomes, and limitations. Never report a check as passed unless it ran successfully.
- Security review is proportionate and required for every feature; specialist escalation is mandatory for security-sensitive changes.
- Performance review is evidence-based when runtime/query/assets/rendering may be affected.
- SEO review applies only to public, indexable pages.
- QA validates acceptance criteria and regression risks; Reviewer independently reviews the code and design.

## Documentation
- Update the relevant shared docs when decisions or contracts change.
- Avoid creating redundant project-context/status documents. If existing `PROJECT_CONTEXT.md` or `DEVELOPMENT_STATUS.md` are present, preserve and update them when appropriate.
- Keep docs concise, specific, and derived from repository evidence.
