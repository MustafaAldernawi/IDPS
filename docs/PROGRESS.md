# IDPS V1 execution ledger

Approved execution: 2026-11-09, continuous dependency-driven batches. No repeated approval gates for routine local development. Production deployment and engineering signoff are separate.

## Resume instructions

Read this file, `planning/DECISIONS.md`, `TASKS.md`, and `git log -8 --oneline`. Resume the first incomplete batch; do not recreate installed applications or rerun archived training into its original output directory. Never run destructive migrations against an existing database. Local secrets and datasets are git-ignored.

## Batch 1 — RF-001 runtime foundation — VERIFIED LOCALLY

- Existing Laravel 13.40 / PHP 8.4.12; Vue 3 / TS 6; MySQL 8.4.3 installed in Laragon.
- Baseline: backend 2 tests; frontend build/typecheck + 1 test; Python 7 tests; blueprint/static SQL checks pass.
- Initial MySQL process stopped; Laravel uses SQLite. No IDPS business migrations applied.
- Frontend audit: 16 moderate development dependency findings, zero runtime findings. Fix under compatibility checks.
- Branch: `codex/v1`. Existing workspace retained because all source is initially untracked and local Laragon/dependencies already configured.
- MySQL running on loopback 3306; scoped app/migrator/test accounts created, existing schemas/SQLite untouched. Connection timezone UTC, InnoDB and utf8mb4; test asserts exact DECIMAL(20,6), null and DATETIME(6).
- RED: connectivity test failed because driver was SQLite. GREEN: backend 3 tests / 11 assertions on real MySQL. Missing testing APP_KEY fixed using key:generate, no secret output.
- Frontend `npm run check` passes (lint, 1 test, typecheck/build); full npm audit 0. Scoped patched minimatch/glob overrides; no framework major changes.
- Composer Boost installed per local instructions; generated guidelines reviewed. Composer audit no advisories. CI added (not remotely executed).
- HTTP smoke: both backend 8000 and Vue 5173 returned 200. Commit `6434e55` records verified foundation (initial safe source baseline `541658c`).

## Batch 2 — governance / imports / operational modules — IN PROGRESS

- Governance implemented: UUID users, hashed expiring/revocable bearer tokens, explicit role/permission matrix and facility/unit scopes; independent process approval; append audit API. No production self-approval permissions for SYSTEM_ADMIN or ML_OPERATOR.
- Core+initial operations tests GREEN: 8 / 52 assertions (agent); root governance+import+precision GREEN: 6 / 38 assertions, real MySQL. Import tests cover replay, lineage, independent review, stale lock rejection, no invented daily rows. New revision/unique approved-scope safeguards require next run.
- Audit SQL triggers rejected because binary logging requires SUPER; do not weaken global MySQL settings. Use runtime per-table SELECT/INSERT-only audit/approval grants after migrations; migrator remains separate. `scripts/harden_local_mysql.php` pending local verification.
- Parser: 2021,2022,2023 original workbooks each 336 long observations (28 measurements per month). Label/header guards; source locators; raw precision retained and rounding flagged; ambiguous fuel/loss semantics and source disagreements stay in reconciliation.
- Shared test DB concurrency caused transient reset collisions between agents. Central root-owned DB token now serializes all MySQL suites; no results from collided runs counted.
- Python service: new integrity/availability/serialization tests + research regression pass; Laravel queue integration initially GREEN 4/16. Full integrated run pending. Missing historical availability => `not_ready`, never backdated.
- Current work: reports/engineering definitions; full RTL frontend; final async integration, real source staging (unapproved), permissions hardening, backup/restore and cross-service smoke.

## Remaining batches

2. RF-106 + identity/RBAC/audit/approvals/reference catalogs/outbox (RF-002..010).
3. RF-107..109 + source mappings, reconciliation, staging/revisions and authorized monthly import.
4. Planning, production, quality/blending, energy/losses/chemicals, events and engineering KPIs.
5. RF-110..116 Dataset/Training Studio, asynchronous Python jobs, evaluation, registry and monthly forecast.
6. RF-117..119 new data, governed retraining, event reforecast; reporting, RTL UX, security, restore and UAT.

## Engineering gates (do not guess)

Unresolved source totals and 2023 semi-actual conflicts; final product stages; fuel/loss scope and energy factors; model promotion thresholds. Software must expose pending/not-ready and preserve original values. These do not prevent implementing review workflows.

## Checkpoint — 2026-11-10

- Local source staging executed: 12 original hashes verified, 3 workbook batches /1008 long facts over36 months; replay returned existing batches for all3. No engineering approval performed.
- Original-workbook versus provisional-CSV comparison: 956/1008 equal at6 decimals; 52 differences retained for review (precision differences plus2 original missing cells). Never replace originals or fill missing raw cells from CSV.
- Live HTTP smoke: Laravel+MySQL+FastAPI health up. Research snapshot created through authenticated API, public training returned queued, real queue worker persisted not_ready/missing_historical_availability_or_quantity/can_deploy=false. This is expected truthful gating, not failed infrastructure and not evidence of a trained refinery model.
- Runtime grants hardened: audit_logs/approval_actions SELECT+INSERT only, separate migration account. Harden script rerun is idempotent (handles missing broad grants1141).
- Frontend `npm run check` GREEN:6 tests, lint/typecheck/build. Python current synthetic service+parser suite14 passing; prior combined research regression21 passing. Formatting applied; final combined backend run in progress.
- Added durable outbox consumer command `php artisan idps:process-outbox` scheduled every minute; queue worker handles immutable event revisions and retry idempotency. Event-adjusted quantities remain unavailable without signed assumptions.
- Remaining: final integrated backend checks/review, reference catalogs/calendar/unit timeline, automated local start/backup+restore drill, scope completeness/UAT matrix. V1 is NOT declared complete.
- Final checkpoint backend run GREEN:27 tests /187 assertions on real MySQL;40 API routes registered. Includes governance, imports, operations/engineering/report outputs, AI activation/retry and reforecast suites. Local owner UAT and completeness gates remain open.

## Batch 3 in progress — retrospective research and readiness

- Starting point `31870c4`; no application recreation. Readiness matrix now covers all 119 RF tickets conservatively in `docs/V1_READINESS_MATRIX.md` and records pending engineering decisions separately.
- Research-only training now accepts provisional monthly rows with unknown availability without inventing timestamps; chronological prior-month-only features, 2021/2022/2023 split, explicit `retrospective_unknown_not_point_in_time` warning and permanent promotion block. Known late availability remains excluded. Operational training continues to require actual availability and approval.
- Python service/parser `python -B -m pytest -q -p no:cacheprovider services/ai/tests tests/test_monthly_parser.py`: 15 passed. Laravel integration test updated; real-MySQL run pending shared test database release.
- Work underway: scoped quality/unit/shift reference APIs and unified runtime/backup. Do not treat unfinished concurrent files as completed. Next: run AI integration tests after idps_test is free, review these changes and update evidence/commit; then integrate reference module and runtime scripts with their tests.

## Batch 3 — 2026-11-10: retrospective research, references, local recovery

- `docs/V1_READINESS_MATRIX.md` covers 119 tickets; conservative evidence assessment, not UAT.
- Research-only training accepts unknown availability without inventing dates: strictly prior monthly features and 2021/2022/2023 split, explicit unverified availability assumption and permanent promotion block; operational training still requires real availability/approval. Laravel integration 8 tests /48 assertions, Python service/parser 15 tests passed.
- Added scoped shift/calendar/unit-status/quality-specification reference APIs and independent approval; quality conformance returns not_evaluated when missing approved evidence. MySQL migration 150000 applied to local development; access grants refreshed. Full backend suite: 30 tests /206 assertions passed on MySQL after routes added.
- Local runtime start/status/stop checked; stops only processes launched by its own script. MySQL DPAPI-encrypted backup restored to isolated `idps_restore_528f3a49b20446d6`: 50 tables, 1008 monthly facts, zero orphan source references. Restore database retained. Backup does not yet include original files, attachments or model artifacts.
- Remaining: full protected backup of files/artifacts; frontend for new references, time-safe retrospective UI, full E2E/UAT, owner approval, evaluation of all partially implemented/missing tickets. No source facts or models approved.
- Next: inspect readiness matrix and add frontend workflows for reference APIs; exercise cross-service retrospective training, then continue remaining gaps. Use MySQL test schema only for automated tests.

## Research integration smoke — 2026-11-10

- Authenticated Laravel API created/reused a DIESEL research snapshot from the staged 2021–2023 monthly facts. A queued run was retried through a dedicated loopback FastAPI worker using the updated code. Result: `completed`, `availability_policy=retrospective_unknown_not_point_in_time`, `can_deploy=false`; no timestamps fabricated. This is research evidence, not an approved operational accuracy claim.
- The first automatic attempt reached an older still-running worker and was recorded as `AI_WORKER_FAILED`; the explicit retry succeeded with the new service. Unified startup must ensure processes actually run the current release. Do not silently report old process code as updated.

## Batch 4 — protected files backup and actual research run

- Actual local DIESEL research candidate completed via Laravel and loopback Python worker, tagged `retrospective_unknown_not_point_in_time`, `can_deploy=false`. The first retry hit an old service process, then succeeded with the new worker; restart/replace only service processes owned by IDPS startup.
- Added DPAPI-protected backup of raw sources, private attachments and local AI artifacts with per-file SHA256 and source-change detection; isolated restore verified 19/19 hashes without altering originals. Database and file backup are separate: quiesce writes and cross-check references before relying on a combined restore; DPAPI depends on the Windows account and excludes credentials.
- Next: independently check frontend reference workflow and run npm suite, then exercise combined database/file recovery and remaining RF gaps. Keep owner UAT and engineering signoff pending.

## Batch 5 — reference interfaces

- Added Arabic RTL workflows for shift definitions, operating calendar, unit state intervals, quality specifications and approvals, conformance and downtime; permissions, missing data and pending approvals are visible. Training Studio explicitly warns that unknown historical availability makes retrospective research an assumption, never a promotable model.
- `npm run check`: lint, 8 tests, TypeScript and Vite build passed; `npm audit --omit=dev` reported zero vulnerabilities. No refinery UAT or engineering signoff is implied.
- Next: full end-to-end workflow with real local queue and isolated fixtures; close data mapping, monitoring/retraining, full recovery consistency and security gaps documented in `docs/V1_READINESS_MATRIX.md`.

## Batch 6 — end-to-end synthetic integration and service freshness

- Added an interconnected Laravel/MySQL synthetic workflow: actual bearer login, import/review/approval, plan and production approval, KPI, event/outbox scenarios, dataset snapshot and retraining while preserving a synthetic champion. MySQL E2E test: 1 test /37 assertions passed. AI response was mocked `not_ready`; this does not establish a real approved-model retraining or owner UAT.
- Health endpoint now reports the training code hash captured at service startup; startup script checks it against the current local file and rejects stale/unknown AI listeners before starting workers. Python tests 15 passed. Confirmed prior listener stale, safely stopped the specific IDPS process started in the earlier session after PID/command/log verification; restarted managed worker/scheduler with current AI health. PowerShell 7 requirement documented.
- Next: run full backend suite including E2E (previous full suite30/206 preceded new E2E), inspect readiness matrix for remaining gaps, real approved-data retraining after engineering approval, and combined DB/files recovery consistency. V1 still incomplete.
- Full backend regression after E2E integration: `php vendor/bin/phpunit --do-not-cache-result` passed 31 tests /243 assertions on dedicated MySQL test schema.

## Restore consistency drill — 2026-11-10

- `scripts/local-verify-restore.ps1` cross-checked isolated MySQL and isolated file restore: 12/12 actual source hashes matched. No model rows existed in that backup; an isolated synthetic model/artifact/approval fixture then verified 1/1. Empty restore directory negative tests correctly detected missing sources and model and returned failure.
- Restored database paths still refer to original storage paths; the checker does not rewrite them. A usable alternate environment requires explicit, controlled path mapping and a quiesced consistent backup pair. No original files or existing databases deleted.

## Batch 7 — daily readiness, source mapping foundation and AI monitoring

- Daily readiness API/UI reports approved full-day observations, zero versus missing and missing dates; monthly totals and individual shifts are not treated as complete days. Coverage alone remains DAILY_MODEL_NOT_READY.
- Added versioned source mapping review API with scope/unit/granularity, independent approval and unresolved queue. CSV parser rejects unknown headers rather than silently discarding them. Connecting approved mappings and unresolved queue to the importer and UI remains incomplete; do not mark RF-015 done.
- Added forecast-versus-approved-actual evaluations, monthly candidate retraining policies and conservative monitoring. One earliest-as-of forecast per month is counted; mixed engine/model scope returns ambiguous_scope until filtered. A sample minimum of 12 is a configurable technical floor, not an approved scientific threshold; drift remains unclaimed without a signed threshold.
- MySQL migrations 160000/170000 applied locally and scoped grants refreshed. `php vendor/bin/phpunit --do-not-cache-result`: 39 tests /309 assertions; Python service/parser16 tests; frontend npm check10 tests and build. All on local/test only.
- Next: integrate approved source dictionary with CSV/XLSX importer and reviewer interface, expose retraining/monitoring UI, then full real queue/restore/E2E, security and remaining readiness matrix gaps. No engineering or model approval inferred.

## Batch 8 — monitoring UI and regression

- Added Arabic view for evaluation summaries and governed monthly retraining policies; users select facility/product and may filter engine/model. Insufficient samples and ambiguous scopes are explicit; no statistical drift claim is shown. Added evaluation action for completed forecasts against matching approved actuals.
- `npm run check`: 11 tests, lint, TypeScript and Vite build passed. Full MySQL backend regression: 39 tests /309 assertions passed. Current FastAPI health training SHA matches source. Scheduler and worker restarted under managed local runtime after checking process identities.
- Remaining: integrate unknown-source mapping with importer and reviewer UI, verify real approved-data retraining only when owner approvals/adequate data exist, complete operational/safety/security and full UAT gates in readiness matrix. No model promotion performed.

## Batch 9 — reviewed CSV alias integration

- Unknown CSV headers stop import before any observation is created. The uploader explicitly supplies monthly scope, tonne unit and product stage; the source is fingerprinted, unknown mapping enters review, and an independent process engineer approves its version. Re-upload with the same context resolves the approved mapping and records the exact mapping version in raw lineage. Arabic review UI supports contexts, proposals and decisions. Unknown semantics are not guessed.
- Excel workbooks retain the fixed verified adapter; arbitrary XLSX mapping and refinery-owner mapping signoff remain pending. No engineering data was approved during this batch.
- MySQL full backend regression `php vendor/bin/phpunit --do-not-cache-result`: 40 tests /319 assertions passed including new end-to-end synthetic mapping workflow. `npm run check`: 12 tests, lint, TypeScript and Vite build passed.
- Next: arbitrary XLSX field mapping and robust import quality reporting; then remaining dashboard, retraining comparison, UAT and owner decisions per readiness matrix. Keep pending where engineering semantics are unsettled.

## Batch 10 — reviewed flat XLSX source mapping

- Added explicit sheet selection for flat monthly XLSX files with `month` header, bounded workbook expansion and size, unknown-column rejection/review, separate mapping versions and worksheet/cell lineage. The legacy historical adapter remains selected when no flat sheet is specified.
- MySQL synthetic CSV/XLSX mapping tests: 2 tests /18 assertions passed, including independent reviewer and replay idempotency. Python service/parser:17 tests passed; historical source parsing remains336 facts for each 2021–2023 year. `npm run check`:12 frontend tests, typecheck/lint/build passed.
- This is monthly flat-sheet mapping, not arbitrary workbook interpretation, daily/shift dataset profiling, or engineering mapping signoff. Next: complete missing source workflows and daily ingestion, then approved-data evaluation and UAT/security gates.

## Batch 11 — scoped trip alerts

- A reported unplanned trip creates one informational alert in the same transaction as its event/outbox. Replaying the event does not duplicate it. Authorized scoped users can list and acknowledge with a reason and audit entry; other scopes cannot access it. No risk severity or target-risk threshold is invented.
- Added Arabic alert view and OpenAPI descriptions. Local migration 180000 applied and runtime grants refreshed. Full MySQL backend suite: 42 tests /338 assertions; frontend lint/typecheck/build and 13 tests passed; blueprint/OpenAPI verification passed.
- RF-077 remains partial: escalation, notification delivery and target-risk thresholds require approved definitions and further workflow. Next address source-controlled thresholds and other independent tasks in the readiness matrix; no external messages were sent.

## Batch 12 — chemical target and monthly variance

- Added separate monthly planning target drafts, independent approval, scoped permissions, audit, unique approved scopes and immutable revision history. Approved targets and approved full-month actuals are compared by exact facility/unit/month/chemical/measurement unit; missing or multiple actuals yield no variance. No engineering threshold or norm is inferred. Arabic UI supports entry, approval and review. Migration 190000 applied to local MySQL and runtime privileges refreshed.
- MySQL regression before the final additional mismatched-unit assertion: 43 tests /353 assertions passed; focused regression including that assertion: 1 test /19 assertions passed. Frontend `npm run check`: 14 tests, lint, type checking and production build passed. `python scripts/verify_blueprint.py` passed.
- RF-026/RF-048 remain partial: owner-approved norms and versioned alert thresholds, UAT, and approved daily/shift aggregation rules are not supplied. No real data or model was approved.
- Next: continue independent readiness gaps including versioned reviewed thresholds, reports and remaining source ingestion workflows; preserve all blocked engineering choices.

## Batch 13 — scoped catalog access

- Fixed catalog read authorization for facility- and unit-scoped roles. Facilities and operational units are filtered to assigned scopes; shared product, crude and measurement-unit definitions remain readable with catalog permission. Catalog mutations remain globally restricted. Added negative and facility/unit/global scope coverage.
- Full MySQL regression `php vendor/bin/phpunit --do-not-cache-result`: 44 tests /373 assertions passed. No migration or data changes. RF-003/RF-006 remain partial pending broader security testing, catalog lifecycle and owner acceptance.
- Next: continue independent V1 gaps, particularly approved threshold configuration and reports; do not invent engineering limits or approve refinery data.

## Batch 14 — chemical comparison provenance and readiness corrections

- Chemical variance now returns source references and record IDs for unique approved inputs, plus target revision; the Arabic comparison shows both source references. Ambiguous actual groups deliberately expose no selected actual source. Updated stale RF-019/082/085/086/100 readiness entries based on already verified code and drills; none is claimed complete.
- Focused MySQL chemical test: 1 test /22 assertions passed. Frontend `npm run check`: 14 tests, lint, typecheck and build passed. No migration, source change or approval of refinery data.
- Next: implement other independent V1 gaps and maintain owner-dependent engineering thresholds and UAT as pending.

## Batch 15 — daily coverage ambiguity

- Daily coverage now counts a day with multiple approved full-day records as ambiguous, excludes it from observed coverage and zero counts, and reports its date for review. It does not add records together or treat ambiguity as missing. Arabic UI presents ambiguous counts and dates.
- Focused MySQL regression: 1 test /15 assertions passed, including null, zero, shifts and duplicate approved daily records. `npm run check`: 14 frontend tests, lint, typecheck and build passed. No source data changed.
- Next: continue daily/shift data profiling, source ingestion and independent V1 gaps; preserve engineering definition blockers and do not infer records from monthly data.

## Batch 16 — dashboard and shared workspace
Dashboard shows permission-scoped Laravel register totals, explicitly separate from KPI filters. Shared shell typography and production/planning list failure states improved. npm run check passed (14 tests, lint, types, build); visual QA deferred. Next: production/planning editing and approval journeys.

## Batch 17 — operational revisions and search
Draft and rejected revisions preserve lineage and require author permission; approved records stay effective until a replacement is independently approved. Added scoped reference and ID search (plan titles also searchable). MySQL OperationsTest: 10 tests / 99 assertions; frontend npm run check: 14 tests, lint, types and build. Next: revision timeline, planning-specific lifecycle acceptance and dashboard scope.

## Batch 18 — approval history, planning lifecycle and scoped dashboard
Production, crude and plans expose scope-filtered revision and decision history. Planning replacement lifecycle verified through the public API, including retained active predecessor after rejection. Dashboard separates all-time scoped counts from monthly status distribution and shows approved comparisons, six-month product trends and selected-unit approved downtime. No engineering definitions changed. MySQL: 48 tests /438 assertions; frontend: 15 tests, lint, types and build. No visual QA. Next: remaining catalog lifecycle and report acceptance per readiness matrix.

## Batch 19 — scanned report reviewed transcription, batch rejection and runtime environment
- Scanned report transcription workflow (RF-013): created `report_transcriptions` migration (MySQL table with UUID, facility, source_file, created_by, reviewed_by, page, locator, source_text, status, review_reason, timestamps).
- Implemented `ReportTranscriptionController` with facility-scoped index, store with SHA-256 PDF fingerprinting and dedup, download with storage integrity check, and independent review/rejection with audit logging.
- Arabic RTL interface `ReportTranscriptions.vue` added with PDF upload form, paginated transcription register, detailed inspection, and reviewer verification/rejection controls. Nav item registered in `App.vue` with `imports.read` guard.
- Import batch rejection (RF-017): added `reject` endpoint in `ImportController` allowing independent reviewer to reject pending import observations with lock_version check and audit entry; exposed decision history in preview and `ImportsView.vue`.
- Runtime environment: configured `IDPS_PYTHON` to Python 3.14 in phpunit.xml and env files, ensuring openpyxl and AI dependencies are reliably resolved across tests and services.
- Verification: MySQL backend 50 tests / 475 assertions passed; Python service 17 tests passed; frontend 16 tests, lint, typecheck and Vite build passed; blueprint verification passed.

## Batch 20 — user status lifecycle, role revocation, catalog updates and universal operational history
- User management lifecycle (RF-002, RF-003): added user search filtering, audited status activation/deactivation (`POST /users/{id}/status`, self-change forbidden), and audited role assignment revocation (`DELETE /users/{userId}/roles/{assignmentId}`).
- Catalog management (RF-006): added catalog update endpoint (`PUT /catalogs/{catalog}/{id}`) with audit tracking for facilities, units, products, crudes, and measurement units.
- Universal operational history: expanded revision and decision history endpoint to cover all 8 operational measurement resources (production, crude feed, energy, losses, chemicals, quality samples, blend batches, and target plans).
- Frontend improvements: enhanced `AdminView.vue` with user search, status badges and modal toggle, readable assignment names (user, role, facility, unit), and role revocation with reason prompt. Updated `ResourceView.vue` to display `RecordHistory` for all measurement resources and allow editing catalog entries.
- Verification: GovernanceTest 6 tests / 53 assertions passed on MySQL; frontend 10 test files / 17 tests, lint, typecheck and Vite build passed; OpenAPI spec updated; blueprint verification passed.

## Batch 21 — editable departments, roles and permissions

- Departments, roles and employee transfers are managed from the admin screen (RF-003). Role edits are versioned, show added/removed permissions and affected users before saving, and can be restored.
- Fixed a self-escalation gap: a user administrator could assign roles to their own account. Own assignments, own department and permissions of a held role are now blocked by the backend.
- MySQL: migration `2026_12_31_210000_create_departments_and_role_versions` adds `departments`, `role_versions`, `users.department_id` and role metadata. Rerun `scripts/harden_local_mysql.php` after migrating so the runtime account can use the new tables.
- The seeder and `idps:bootstrap-local` no longer undo role edits or removed assignments.
- Verification: all 60 backend tests passed on MySQL 8.4 in GitHub Actions run 52954833737 (59 of 60 locally on MySQL 26.10, where the version check cannot pass). Upgrade, rollback and re-upgrade kept 10 roles and 62 grants. Frontend lint, 22 tests, typecheck and build passed. Edit, restore, transfer and mobile layout were checked in a browser against synthetic accounts.
- CI: removed the Windows-only Python path from `phpunit.xml`; `IDPS_PYTHON` now comes from the environment file (default `python`), and the application job installs Python and openpyxl.
- Not done: splitting energy, losses and chemicals out of `production.write`/`production.approve`.

## Batch 22 — source consistency fixes

- Totals: one total per scope and month. Daily and shift records are detail and are no longer added to an approved monthly record. Repeated or contradictory records return `source_conflict` with no quantity. A second approved record for the same scope and date is refused; corrections must be revisions.
- Imports: `available_at` is set to the approval time when it was unknown. Staged facts keep a null value, so retrospective research training is unchanged.
- Known limit: approved training on 2021–2023 stays `not_ready`. Point-in-time rules exclude values approved after the month they would predict. Changing this needs a scientific decision.
- Form records: an approved facility-level monthly production record in tonnes is published to `monthly_observations` and follows its revisions. Daily, shift and unit records are not rolled up. Imported facts take precedence; a different entered value blocks approved datasets and scheduled retraining.
- `blend_batches.batch_code` is stored and required. Operational lists return catalog names.
- MySQL: migration `2026_12_31_220000_link_production_records_to_monthly_observations`, with backfill. Rollback removes published copies only, and fails if a forecast evaluation already cites one.
- Verification: 75 of 76 backend tests passed locally; the remaining one requires MySQL 8.4. Upgrade, rollback and re-upgrade were checked on synthetic existing data. Frontend lint, 22 tests, typecheck and build passed.
- Not done: a month with only some daily records is still compared with the full monthly target, without a partial-coverage warning.

## Batch 23 — crude receipts and tanks

- Scope: quantities only. The owner approved this exception to the MVP scope; `docs/01_PRODUCT_REQUIREMENTS.md` records it. No prices, sales, instruments or control.
- Tanks are a catalog item (`catalogs.manage`). One crude and one mass or volume unit per tank; facility, crude and unit are fixed once the tank has records.
- Receipts, transfers (to a unit, a utility or another tank) and measurements use the existing draft, independent approval, revision and audit flow. A revision may correct any detail, including the tank and the time.
- Balance = last approved measurement + approved inflow after it − approved outflow after it. It is derived on every read and never stored. Without a measurement it is unknown, not zero. Negative or over-capacity balances are reported, not corrected. A movement at the exact time of a measurement counts as part of that measurement.
- Crude sent to units is shown beside approved form records of processed crude for the month. The two are never added. Imported feed totals are not included in this comparison.
- Permissions: `movement.read`, `movement.write`, `movement.approve`. No existing role receives them automatically; assign them in the roles screen.
- MySQL: migration `2026_12_31_230000_create_crude_movement_tables` adds `tanks`, `crude_receipts`, `tank_transfers` and `tank_measurements`. Rollback drops them with their records.
- Fixed from Batch 22: simultaneous approvals could bypass the refusal of a second approved record. The check now uses a locking read, and approval retries deadlocks.
- Assumptions awaiting operations: tonnes, one crude per tank, and tank measurement as the balance reference. No tonne–barrel conversion.
- Verification: 82 of 83 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 25 tests, typecheck and build passed. Migration upgrade, rollback and re-upgrade passed on a synthetic database. Five simultaneous approvals of one movement, and of one production record, each accepted exactly one. Balances, transfer entry and submission were checked in a browser with synthetic data.

## Batch 24 — browser session and password change

- Refreshing the page keeps the user signed in and on the same page. The token is held in an `HttpOnly`, `SameSite=Strict` cookie limited to `/api`; page code never receives it and nothing is written to browser storage. The cookie ends with the browser session, and the server ends every session after eight hours.
- Cookie requests need the `X-IDPS-Client: web` header, which another site cannot send without a refused preflight. `X-IDPS-User` ends a stale tab when someone else signs in from another tab, so an action is never recorded under the wrong user. Bearer tokens still work for API clients.
- Users change their own password with the current one (12–128 characters). Other sessions end, the current one stays, and the audit log records the change without any password. Five attempts per minute per user.
- Sign-out reports a failure instead of claiming success when the server cannot end the session.
- MySQL: no migration.
- Deployment: serve over HTTPS and set `SESSION_SECURE_COOKIE=true` when TLS ends at a proxy; otherwise the cookie is marked secure only if Laravel itself sees HTTPS.
- Not done: resetting a forgotten password. It needs a decision, because an administrator who sets a password could sign in as that employee.
- Verification: 88 of 89 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 28 tests, typecheck and build passed. Sign-in, refresh, password change and sign-out were checked in a browser with a synthetic user.

## Batch 25 — products, blending, quality release, distribution, utilities and temporary passwords

- Scope: quantities, vessel times and utility production, approved by the owner and recorded in `docs/01_PRODUCT_REQUIREMENTS.md`. No prices, sales, instruments or control.
- Tanks hold one crude, or one product or imported material. Balances use the Batch 23 rule and now include product receipts, blends and shipments.
- Blends deduct each component from its tank and add the result to the output tank, on approval. This needs the blend time and every tank; a blend without them stays a document and moves nothing.
- Quality release: a quantity is released only when every approved specification of the product has a conforming approved sample. Samples must belong to the batch, or to the tank since its last inflow. Missing results or specifications block the release. Released quantities cannot exceed the tank balance or the batch.
- Shipments cite a release, cannot exceed its remaining quantity, and are refused once new material enters the tank after the release. Local: road, pipeline or sea. Export: sea.
- Vessel calls record schedule, arrival, start and departure. They do not need approval; every step is audited.
- Utility production: gas, electricity, steam, distilled, drinking and sea water, each in its own unit. The monthly summary shows the split of crude between units and utilities.
- Forgotten password: an administrator issues a one-day password with a reason. All sessions end, the employee sees who issued it and must replace it before anything else. Remaining risk: until then the administrator could sign in with it; the audit log and the employee notice are the only evidence.
- Permissions: `distribution.read/write/approve`, `marine.read/write`. No existing role receives them automatically.
- MySQL: migration `2026_12_31_240000_create_product_distribution_tables`. Rollback deletes product tanks and their records; back up first. Rerun `scripts/harden_local_mysql.php` after migrating.
- Not done: comparing the utility share of crude with an approved target, regional demand (the 30% figure), crude export quantities, tonne–volume conversion, and a warning when actual blends depart from the planned recipe.
- Fixed from Batch 22: approving an import could leave `available_at` null, depending on the plan MySQL chose, which silently kept approved months out of forecasts. It happens more readily as tables grow. Found by a CI failure and reproduced on MySQL. Imports approved with the Batch 22 code should be checked for approved rows with a null `available_at`.
- Verification: 99 of 100 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 34 tests, typecheck and build passed. Migration upgrade, rollback and re-upgrade passed on synthetic data with product tanks. Of five simultaneous releases of 60 t from 100 t one was accepted; of six simultaneous 25 t shipments from 60 t two were. Vessel, shipment, summary and temporary-password screens were checked in a browser with synthetic data.

## Batch 26 — Zawiya unit operation, asphalt unit and pending approvals

- Scope: Zawiya only, as the owner asked. The Benghazi asphalt plant is not included.
- Unit operation: monthly operating days, stop reason and feed of each unit, plus a monthly feed target. Both use the existing draft, independent approval, revision and audit flow, with one approved record per unit and month.
- Indicators: service factor and productivity factor with the formulas of the refinery's own decks (`docs/08_KPI_METHODOLOGY.md`), product yields, and feed minus products. A missing month leaves the total empty. If a unit operation record and the crude feed records disagree, the month is a conflict.
- Operating days are entered, not derived from events: the absence of a recorded stop does not prove that a unit ran.
- Asphalt: the seeder adds the Zawiya asphalt unit, topped crude, asphalt and vacuum gas oil. Planned yields are documented, not enforced.
- Pending approvals: a page and a sidebar counter list what the user may decide within their scope, never their own records, and their rejected records awaiting correction. There are no e-mail or push notifications.
- Changed: automatic reforecasting after an event now skips products whose stage is `blend_additive` or `other`. Before this, every new catalog product was forecast as a refinery output.
- Permissions: no new ones. `production.write/approve`, `planning.write/approve` and `engineering.read` apply.
- MySQL: migration `2026_12_31_250000_create_unit_operation_tables`. Rollback deletes these records; back up first. Then run `php artisan db:seed`, which adds missing catalog entries and leaves existing roles unchanged, and rerun `scripts/harden_local_mysql.php`.
- Not done: refinery-wide service factor, barrels per operating day, berth occupancy, and warnings when asphalt yields depart from plan.
- Verification: 106 of 107 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 37 tests, typecheck and build passed. Migration upgrade, rollback and re-upgrade passed on the demo database. The indicators, the pending list and an approval from it were checked in a browser with synthetic data.

## Batch 27 — crude exports and berth occupancy

- Crude exports: quantity, barrels as printed, owner, destination, and an optional vessel call, with the existing draft, independent approval, revision and audit flow. The origin is a refinery tank, whose balance falls on approval, or an outside depot such as Akakus, which affects no tank.
- Tonnes and barrels are never converted. Entries outside 6–10 barrels per tonne are refused as a likely swap. A monthly barrel total appears only when every shipment has one.
- Berths are a catalog item; the seeder adds the three Zawiya berths. Vessel calls gain a berthing step between arrival and start, which records the berth and time. A berth holds one vessel at a time.
- Berth closures record weather, emergency or planned maintenance. They cannot overlap on one berth, can be ended once, and a mistake is cancelled with a reason. Like vessel calls they need no approval; every step is audited.
- Occupancy: the method is in `docs/08_KPI_METHODOLOGY.md`. Calls without a berth or berthing time are counted and shown as excluded.
- Changed: `start` now needs `berth` first, and `POST /vessel-calls` takes `berth_id` instead of the free-text `berth`. Old berth text is kept and displayed.
- Permissions: no new ones. `distribution.*` covers crude exports; `marine.read/write` covers berths.
- MySQL: migration `2026_12_31_260000_create_crude_shipments_and_berths`. Rollback deletes these records; back up first. Then run `php artisan db:seed` and `scripts/harden_local_mysql.php`.
- Not done: correcting a wrong vessel time after it is saved, tonne–barrel conversion, and comparing actual blends with the planned recipe.
- Verification: 112 of 113 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 40 tests, typecheck and build passed. Migration upgrade, rollback and re-upgrade passed on the demo database. Of five vessels taking one berth at once, one was accepted; of five simultaneous approvals of one depot export, one was. Occupancy, the summary and the export form were checked in a browser with synthetic data.

## Local trial on macOS — 2026-12-31

- `scripts/local-runtime.sh start|status|stop` runs the database, API, frontend, queue and scheduler on 127.0.0.1 only. Data, secrets, trial accounts and backups are in the git-ignored `.local/`; stopping deletes nothing.
- The local database is MySQL 26.10 from Homebrew, not the 8.4 target. CI covers 8.4. Move data with a dump (`--set-gtid-purged=OFF`), never by copying the data folder.
- First access setup, entered through the audited API and awaiting confirmation: nine departments, six new roles for movement, marine, crude distribution and product distribution, and catalog items for reformate, light naphtha, MTBE, gasoline 95 and Wafa crude. No tanks or quality limits were invented.
- The 2021–2023 monthly files are staged with 437 open review cases. Nothing is approved.
- The AI service runs on 127.0.0.1:8001 with Python 3.13 in `.local/ai-venv`. Six `research_only` models were trained on the unapproved 2021–2023 data: train 2021-04 to 2021-12, validation 2022, test 2023. They cannot be promoted or used for a forecast.
- Test error (WAPE) of the method chosen on validation: diesel 11.1%, heavy fuel oil 12.0%, unprocessed naphtha 15.9% (all last month); gasoline 32.4% (three-month mean); kerosene 36.1% (random forest, against 14.7% for last month); LPG 55.1% (same month last year). ML did not beat the baselines reliably.
- A forecast needs approved actuals for the three months before the target, entered before the target month starts. Approving 2021–2023 today does not make it point-in-time history, so an approved model stays `not_ready` until such history accumulates.
- The training screen now shows a method comparison and hides the datasets tab from users without `dataset.read`.
- Verified: start, stop and restart; backup and restore with matching counts; access of the new roles.

## Batch 28 — correcting vessel times

- A marine operator can correct the times and the berth of steps already recorded, with a written reason. The status does not change, and the audit log keeps the old and new values.
- Refused: times out of order or in the future, clearing a time, a disabled berth, and a stay that overlaps another vessel. Occupancy follows the corrected times at once.
- Calls recorded before berths existed can now be given a berth and berthing time, so they count in occupancy.
- New endpoint `POST /vessel-calls/{id}/correct`. No migration and no new permission.
- Verification: 113 of 114 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 42 tests and build passed. The form was checked in a browser with synthetic data.

## Batch 29 — separate demonstration copy with realistic data

- `scripts/local-runtime.sh demo-reset` recreates the `idps_demo` database and fills it; `demo-start` opens it at http://localhost:5174 beside the working copy, with its own API port, queue and storage. It is marked «بيانات تجريبية» on the login page and the top bar. Accounts are in `.local/demo-accounts.json`.
- `DemoOperationsSeeder` refuses any local database whose name does not start with `idps_demo`, and any database that already has users. Every entry goes through the API with separate entering and approving accounts, in time order.
- Contents: six finished months of plans, production, crude, energy, losses, chemicals and utilities; movements, quality, blending, shipments and vessels for the last two of them and the current month; four records left waiting for approval.
- From the reports: feed rate, 2025 yields, 2026 targets, chemicals, utilities, crude barrels per tonne, asphalt yields and planned stops. From the photographed daily form TEC/TEM/053 of 2026-12-23: two topping units at 386 m³/h, 96% Sharara with 4% Mesla and Sarir, asphalt unit at 20 of 25 m³/h, tank numbers 142, 147, 4-3, 3-6 and 2-2, and seven laboratory readings.
- Assumed, not from any report: tank capacities, other tank numbers, quality limits, energy factors, topped crude density, vessel names and dates, destinations' shares and daily variation. They must not be copied into the working database.
- Fixed: a laboratory sample with an upper limit and no lower limit was refused.
- Known gaps shown by the daily form: no screen for its operating readings (temperatures, pressures, pH, iron), and laboratory results cannot be negative, so the kerosene freezing point (−53 °C) cannot be entered.
- No migration and no new permission. Verification: 116 of 117 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 42 tests and build passed. All pages of the operations manager opened without an error on the demo copy, and row counts of the working database did not change.

## Batch 30 — daily report: data and calculations

- New page «التقرير اليومي» in the order of the refinery's detailed daily form, for one facility and day. Method: `docs/08_KPI_METHODOLOGY.md`, section 3c.
- Read from approved records: crude processed and received, crude shares, production, tank stocks, releases, internal fuel, vessels and shipments. A count shows records of the day that are not approved yet.
- Typed on the page, because nothing else holds them: unit capacity or shutdown, operating days, ullage days, barrels, year-to-date figures from the paper, the Benghazi asphalt plant, oil cans, weather, port state and remarks. No existing measurement is typed twice.
- Benghazi appears only as typed lines of this report. It is still not a facility with its own records.
- Vessel calls gain voyage number, cargo and announced tonnes, which can be edited until the call is cancelled.
- The page is an unsigned draft. Saving overwrites the day's typed values; the audit log keeps the old ones, and a save based on an outdated copy is refused.
- API: `GET/PUT /daily-report`, `POST /vessel-calls/{id}/details`. No new permission: `planning.read` opens the page and `planning.write` saves it. Planning readers therefore see that day's stocks, shipments and vessels here even without the movement, distribution or marine permissions.
- MySQL: migration `2026_12_31_270000_create_daily_sheets`. Rollback deletes the sheets and the cargo details; back up first. Then run `php artisan db:seed`, which adds heavy naphtha (stage `other`, so it is not forecast), and `scripts/harden_local_mysql.php`.
- Not done: the three signatures, locking after the manager signs, sending, and the two PDF forms. Daily production and crude still need one approved record each.
- Verification: 127 of 128 backend tests passed locally; the remaining one requires MySQL 8.4. Frontend lint, 47 tests and build passed. Migration upgrade, rollback and re-upgrade passed on the demo database. Entry, saving, the port list and the phone layout were checked in a browser on the demo copy, which has no daily crude records, so daily processed crude and its shares were checked by tests only.

## Batch 31 — daily report: three-step approval

- The report is approved in the order of the printed form: shift planning supervisor, planning coordinator, manager of products and crude. Each step must be a different person. These are recorded approvals (account, name, time), not electronic signatures.
- Departments still approve their own records first. The report cannot start approval while a quality record of that day waits for a decision; other waiting records are only counted.
- The first approval freezes the figures with a SHA-256 fingerprint, so all three approve the same numbers. The page says when a source record changed afterwards.
- The current approver can return the report with a written reason, and the supervisor who approved it can withdraw it. The manager's approval locks the day. A correction needs a reason and a new version through all three steps; the previous version stays in force until then. Every version can be opened as it was approved.
- Roles added: `DAILY_SUPERVISOR`, `DAILY_COORDINATOR`, `DAILY_MANAGER`, with one permission each (`daily_supervisor.approve`, `daily_coordinator.approve`, `daily_manager.approve`). They are assigned from the users page and can be limited to a facility. The supervisor role also has `planning.write`, which covers plans and targets too.
- The waiting report appears in «بانتظار اعتمادك» for the coordinator and the manager.
- API: `POST /daily-report/approve`, `/return`, `/correct` and `GET /daily-report/versions/{id}`; `GET /daily-report` now returns `approval`.
- MySQL: migration `2026_12_31_280000_create_daily_report_approvals`. Rollback deletes every approved version; back up first. Then run `php artisan db:seed` and `scripts/harden_local_mysql.php`, which gives the application no update or delete on `daily_report_approvals`.
- The PDF forms and the sending log follow in batch 32.

## Batch 32 — daily report: PDF forms and sending log

- Two A4 forms in the order of the paper of 2026-12-28: the detailed Arabic report and the English summary for N.O.C. Both are drawn from the same version, so their figures cannot differ. An approved day prints its frozen figures with the name and time of each approval; a draft, a report under approval, a returned version and a replaced version carry a clear label.
- Unknown figures print as «—», a stopped unit as S/D. The product column says «مفرج عنه ولم يُشحن», not «الجاهز للتصدير», until the refinery confirms they mean the same.
- The summary has the paper's lines only: gasoline 95 and MTBE production appear in the detailed form alone.
- Sending log: recipient, form, method, time and who recorded it, for the version in force. The application does not send anything itself. The time cannot be before the final approval or in the future. A wrong entry is cancelled with a reason and stays visible. The page says when a corrected version has not been recorded as sent yet.
- Access: whoever can open the daily report can print it, without `reports.export`; every print is in the audit log. Recording needs `planning.write` or one of the three daily approval permissions.
- API: `GET /daily-report/pdf`, `POST /daily-report/dispatches`, `POST /daily-report/dispatches/{id}/cancel`.
- MySQL: migration `2026_12_31_290000_create_daily_report_dispatches`. Rollback deletes the log; back up first. Then run `scripts/harden_local_mysql.php`.

## Batch 33 — three states of an export quantity

- A quantity for export passes through three states in order: «جاهز للتصدير» (quality approved it), «مفرج عنه ولم يُشحن» (agreed with a buyer, waiting for the ship), «شُحن». A tonne is in one state only, so ready + agreed + shipped always equals what quality approved.
- New screen «الإفراج للتصدير»: quantity, buyer, document number, quality approval, and the ship if known. No prices. `distribution.write` enters it and `distribution.approve` approves it; no new permission.
- The quality screen is renamed from «إفراج الجودة» to «اعتماد الجودة». Labels only: the table, the API path and the permissions keep their names.
- Every new export shipment names its export release and cannot exceed what is left in it. Local distribution still ships directly from the ready quantity and cannot take an agreed one. A quality approval cannot be withdrawn while an unshipped agreement depends on it.
- Cancelling an export release returns only the unshipped rest to ready. Exports recorded before this batch have no export release and can still be corrected.
- The daily report and the detailed PDF show both columns. This replaces the single column of batch 32; versions approved before keep that single figure as it was approved.
- Unconfirmed: that the agreed quantity leaves the paper's «الجاهز للتصدير». If the refinery says otherwise, only `DailyReport::ready()` changes.
- The daily report page shows an estimated ullage in days beside the typed one, for comparison only. It is not saved, approved or printed until the refinery confirms its formula.
- Also fixed: record tables no longer widen the page on phones.
- API: `/export-allocations` with the same operations as the other records, `allocation_id` on `/product-shipments`, `allocated` per product in `GET /daily-report`, `allocations` in `GET /movement-summary`.
- MySQL: migration `2026_12_31_300000_create_export_allocations`. Rollback deletes the export releases and their links; back up first. Then run `scripts/harden_local_mysql.php`.

## Batch 34 — interface redesign

- Presentation only: no MySQL, API, permission or calculation change. Glass on floating layers, solid data surfaces, larger text, Tajawal typeface from `@fontsource/tajawal` (new dependency, OFL, works offline).
- Easier use: page search (Ctrl/⌘ K), folding menu groups, account menu, bottom bar on phones, and the browser back button now returns to the previous page.
- Record, vessel and berth details open in a side sheet; a click on the whole row opens it. Identifiers are folded under «المعرّفات التقنية». A sheet with typed text closes only from its close button.
- Decimals are shown without trailing zeros (13687.000000 → 13,687); no digit is rounded. Recording and approval times are now shown in Tripoli time instead of raw UTC.
- Evidence: 60 frontend tests, type check, lint and build passed; every page of the planning engineer's menu was opened at desktop and phone width on the demonstration copy. Owner UAT pending.
- Welcome animation for a visitor who arrives signed out, at the owner's request: an oil drop falls and the refinery's own emblem assembles part by part, then «تسجيل الدخول» uncovers the form. The emblem is redrawn as vector shapes from the 150-pixel logo file for this screen only; replace it if the refinery supplies an official vector file. It never covers an error, a running session or a sign-out, Enter or Esc skips it, a click completes it, and reduced motion shows the finished picture. Frontend tests are now 62.
