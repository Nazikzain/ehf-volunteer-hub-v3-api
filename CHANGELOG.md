# Changelog

## Phase 8 — Volunteer hours and approved-hours corrections (awaiting approval)

Implements API V1.3.1 §7.3 (hours) and §7.9 with W3 and R9 as approved by the project owner
(docs/phase-8-decisions.md).

### Added
- Migration S04 (reference data): activates `hours.withdrawn`, `hours.voided`,
  `hours_revision_kind.staff_correction` and `hours_decision.void`. No schema change; no role
  bundle change.
- 12 endpoints: `/me/hours` (list with totals, submit, show, edit, withdraw) and `/hours` (queue with
  totals and `status=pending_change`, detail, approve, reject, request-correction, correct, void).
- W3 rules:
  - Minutes only (no start or end times).
  - 1–1,440 minutes per entry and per volunteer per UK day across live entries.
  - No future dates; at most 90 days back (checked when the date is set or changed).
  - Assigned to the project on the date; the task must be the volunteer's.
  - Exact duplicates of live entries refused; checks serialised per volunteer.
  - Withdraw only while submitted; edit only when a correction is requested.
  - Every change is an immutable revision; reasons only for volunteers.
- R9 rules:
  - `hours.approved.correct` / `.void` granted only to named Full Admin or Monitoring Admin users,
    with an expiry of at most 90 days (new grant guard).
  - Corrections and voids are pending until a second person — neither the initiator nor the
    volunteer — approves; declining leaves the entry approved; one pending change at a time.
  - Counted hours unchanged while pending.
  - `409 locked_by_certificate` / `period_completed` guards.
- Audit: hours events with revision numbers and minutes before and after; refusals (G1, four-eyes,
  notes) logged; no free text.
- OpenAPI 0.8.0 (108 operations); `meta.totals` added to the Meta schema (API §7.9).
- Tests: hours lifecycle and R9 suites; permission matrix extended to 108 endpoints.

### Still pending
W6, W7, S2 (periods and certificates — the R9 locks are in place but inert until Phase 10), A11
(hours notifications), R10, R14, R16, S1, S4.

### Remaining blockers for Phase 9
1. Project-owner approval of Phase 8.
2. Phase 9 decisions: R4 (who authors reviews), R5 (who approves and publishes), R20 (review
   history), W5 (review workflow), S3 (criteria settings), and the review-notes half of R17.
3. Still open for real use: A3–A7, RS4, R7, A5, A11, ClamAV on the host; read-only hosting checks.

## Phase 7 — Task reports, attachments and decision notes (awaiting approval)

Implements API V1.3.1 §7.3 (task reports), §7.8 and §10 with W4, A9, R17, W9 and the
former-assignee rules approved, and the owner's decision that virus scanning is required for
production (docs/phase-7-decisions.md).

### Added
- Migration S03 (reference data): `confidential.decision_notes.view`/`.create` for Full Admin
  (R17-1). Monitoring Admin only through explicit grants (R17-2). No schema change.
- 13 endpoints: `/me/task-reports` (list, create, show, edit, submit, add and remove attachment),
  `/task-reports` (queue, detail, start-review, accept, request-correction), and
  `GET /files/{id}/download`.
- Report rules:
  - W4: lifecycle; title and work summary required at submission; reported minutes informational
    (1–100,000) and never hours; no effect on the task.
  - Frozen versions on each submission; G1; feedback required for corrections.
  - W9: one open report per task per volunteer, under a task lock.
  - FA-1/FA-2: frozen drafts for former assignees; returned reports can still be corrected by their author.
- Files:
  - Allowlist checked by extension and content (OOXML structure; no macros, archives, SVG or executables).
  - 10 MB per file and 5 per version.
  - Carry-forward of the decided version's files on correction.
  - Private storage outside the web root (random keys, 0700/0600, deny-all .htaccess).
  - Unused draft files deleted immediately; submitted files never deleted.
- Virus scanning (A9-6 as decided):
  - `Files\FileScanner` with ClamAV (clamd INSTREAM), testing (local only, never "clean") and none.
  - Quarantine areas; pending files cannot be submitted or downloaded.
  - `bin/rescan-quarantine`.
  - `file_scanning` in `GET /system/health`.
- Downloads checked against the owning record on every request: author, or staff for submitted
  versions; otherwise `404`. Always `attachment`, `nosniff`, `no-store`.
- Audit: report, decision, upload, removal and download events; `note.viewed` when notes are shown.
  Details hold ids, counts, sizes and types only.
- OpenAPI 0.7.0 (96 operations), `AttachmentResult` schema, multipart upload.
- Tests:
  - unit tests for type detection, the scanners (with a fake clamd) and file settings;
  - integration suites for reports and attachments;
  - permission matrix extended to 96 endpoints.

### Still pending
AC-5, A11 (report notifications), R4/R5/W5 (review notes, Phase 9), R10, R14, S4 (retention).

### Remaining blockers for Phase 8
1. Project-owner approval of Phase 7.
2. Phase 8 decisions: W3 (hours validation, backdating, overlap, start/end times, withdrawal) and
   R9 (who may correct or void approved hours).
3. For production uploads: a ClamAV daemon on the host (hosting checklist item 24) — without it
   every upload stays in quarantine.
4. Still open for real use: A3–A7, RS4, R7, A5, A11; read-only hosting checks (items 21–25 added).

## Phase 6 — Projects, assignments and tasks (awaiting approval)

Implements API V1.3.1 §7.5, §7.6, §7.7 and the `/me` projects, assignments and tasks of §7.3,
with W2 approved (W2-1 – W2-20; W2-8 active projects only; blocking rules, no cascades).
See docs/phase-6-w2-decisions.md.

### Added
- 28 endpoints: projects (list, create, show, edit, status changes), activities (list, add,
  rename, deactivate), staff (list, add, remove), assignments (list, create, edit, end), tasks
  (list with `overdue` filter, create, show, edit, events, assign, status changes), and
  `GET /me/projects`, `/me/assignments`, `/me/tasks`, `/me/tasks/{id}`, `POST /me/tasks/{id}/progress`.
- Rules: W2-2/W2-12 transition tables (completed and cancelled final); W2-3 and W2-10 blocking
  (`409 invalid_transition` with counts; nothing ends, cancels or reassigns automatically); W2-4
  per-status permissions; W2-5 staff eligibility; W2-8 active projects only; W2-9 dates inside the
  project; W2-11 overdue with the Europe/London date; W2-13 progress by the current assignee only;
  W2-14 `project_id` fixed; W2-15/16 one active assignee with recorded reassignment; W2-18 no
  assigning one's own linked volunteer record (`403`, audited).
- Task events for create, edit, assign, unassign, progress and status changes; the volunteer's view
  hides staff identities and staff notes (W2-20). Audit events of API Appendix A.
- OpenAPI 0.6.0 (83 operations) with `Project`, `Assignment`, `Task`, `VolunteerTask` schemas.
- Tests: permission matrix extended to 83 endpoints; project, assignment, task and self-service
  suites (205 database and integration tests per engine).

### No migration
All statuses, tables and permission codes already existed (Phases 3 and 5).

### Still pending
AC-5 (automatic task status changes), R14 (Monitoring Admin browsing), R10 (operational audit
view, so project and assignment status history is in the audit log but not viewable), W9, A11
(the "task assigned" notification is not sent).

### Remaining blockers for Phase 7
1. Project-owner approval of Phase 6.
2. Phase 7 decisions: W4 (task report rules and `reported_minutes`), A9 (file types, sizes, count,
   storage), R17 (review and decision notes), W9 (one open report per task per volunteer), and
   what happens to a former assignee's unsubmitted draft (W2-16 deferred it to Phase 7).
3. Still open for real use: A3–A7, RS4, R7, A5, A11; read-only hosting checks (including private
   file storage for A9).

## Phase 5 — Volunteer records, portal provisioning, own profile (awaiting approval)

Implements API V1.3.1 §7.4, the provisioning part of §7.2 and `/me/profile` (§7.3) with the
approved decisions W1, R6, R12, R13, R18 and AC-6 Option 1 (docs/phase-5-decisions.md).

### Added
- Migration S02 (reference data only): eight `fields.sensitive.*` codes and catalogue rows (R6);
  Full Admin gains them and `confidential.volunteer_notes.view`/`.create` (R6); Monitoring Admin
  gains `fields.contact.email`/`.phone` (R13). 156 permissions, 132 bundle entries.
- `Authorisation\FieldPolicy`: central field visibility from `field_catalogue`, R12 self-edit
  list, R13 decision-context-only rule (with context-only codes tracked by `PermissionResolver`
  and reported under `field_access.decision_context`).
- 13 endpoints: volunteers (list, create, show, edit, accept, status changes, status history,
  notes, add note), provisioning candidates and provisioning, `GET`/`PATCH /me/profile`.
- Audit events `volunteer.created`, `.updated`, `.accepted`, `.status_changed`, `.self_updated`,
  `note.viewed`, `note.created`, `account.provisioned` (field names only, never values).
- OpenAPI 0.5.0 (55 operations) with `Volunteer`, `ProvisioningCandidate` (AC-6 clarification)
  and `PortalAccountResult`.
- Tests: permission matrix extended to 55 endpoints; volunteer lifecycle, provisioning, profile and
  privacy suites, including a field-leak sweep with sentinel values across roles and endpoints.

### Off until decided
Sending invitations (A5, A11); assigning the volunteer role at provisioning (AC-2); Monitoring
Admin browsing (R14); the Technical Manager flag for ended volunteers (Phase 11).

### Remaining blockers for Phase 6
1. Project-owner approval of Phase 5.
2. W2 (project, assignment and task statuses and rules; one assignee per task).
3. Still open from earlier phases for real use: A3, A4, A6, A7, RS4, R7 (sign-in and first owner),
   A5, A11 (invitations); R14 if Monitoring Admin should browse.
4. Read-only hosting checks (docs/hosting-compatibility-checklist.md).

## Phase 4 — Authentication, permissions, governance and audit (awaiting approval)

Implements API V1.3.1 §5, §6 and §7.1, §7.2 (accounts, roles, grants, sessions), §7.17, §7.18,
§7.19. No Phase 4 decision is approved; see docs/phase-4-decisions.md for how each is handled.

### Added
- Pipeline steps 5–8: session, Origin/CSRF, authentication with per-route permission, rate
  limiting; plus Idempotency-Key repeat protection for creates.
- Sign-in (Argon2id; identical failures; per-account and per-IP limits), sign-out, password
  change, invitation activation and password reset by token; server-side sessions with idle and
  absolute limits and `session_version` sign-out-everywhere.
- Permission engine (union of bundles, grants, exceptions, owner membership; no caching;
  no implied codes) and `GET /auth/session` with roles, permissions, field access, CSRF token.
- Accounts (create, list, show, edit display name, suspend, reactivate, deactivate, cancel
  invitation), ordinary roles, grants, role/permission catalogues, session administration.
- Governance: list/remove System Owners (G7), grant/revoke `technical_manager` through owner
  authorisations (G3, G4, G10, R7-C interim, password re-entry), operational exceptions
  (owners only; none eligible until R19; recipient never authorises; expiry immediate).
- Audit logger with SHA-256 hash chain, denied-attempt records, security/operational/entry/verify
  endpoints; `GET /system/health`.
- OpenAPI 0.4.0: 42 operations with x-permission etc.; contract test checks each route's declared
  permission equals the contract.
- Tests: permission matrix (42 endpoints × 6 personas vs Appendix A), authentication, account and
  access, governance, audit — end to end on MySQL and MariaDB.

### Off until decided
Sign-in (A3, A4, A6, A7 values); sending invitations and reset emails (A5, A11); adding owners
(R7); bootstrap of the first owner (RS4, R7); creating exceptions (R19); operational audit view
(R10); changing a sign-in email (re-verification not approved).

### Remaining blockers for Phase 5
1. Project-owner approval of Phase 4.
2. Decisions for real sign-in: A3, A4, A6, A7 (values), RS4 and R7 (first owner), A5 and A11
   (invitations); and R7-C, R2/R3, R8, R19 to replace their interims if wanted.
3. Phase 5 decisions: W1, R6 (or confirm the interim), R12, R13, R18, and AC-6 (provisioning).
4. Read-only hosting checks (docs/hosting-compatibility-checklist.md).

## Phase 3 — Database migrations (awaiting approval)

Implements MySQL Database Architecture V1.4 with approved decisions REC, D1–D5 and AC-4
(and A1, A2, H1 from Phase 2).

### Added
- Phinx 0.16 (A1) as a runtime dependency; `phinx.php` with a `target` environment for the
  separate migration user (`MIGRATION_DB_*`) and a `test` environment (`DB_TEST_*`).
  Migrations run through the application's connection factory (utf8mb4, UTC, strict mode).
- 18 schema migrations (M01–M18, Database V1.4 §6.3) building all 56 tables plus the
  `schema_migrations` log: 57 tables, 607 columns, 273 indexes, 177 foreign keys (all RESTRICT),
  99 named CHECK constraints. Every `down()` is implemented.
- S01 reference-data migration: 94 status values (interim/proposed values inactive), 4 roles,
  148 permissions (API §6.4 + AC-4), 120 role-bundle entries ([A] only), 15 field-catalogue rows,
  review scale and criteria from the frontend, and one empty pending setting (W7).
- D2 formats enforced by CHECK (`V-` + 6 digits; `EHF-YYYY-` + 5 digits).
- Database tests: migration lifecycle (empty → 57 tables, idempotent re-run, full and stepwise
  rollback, identical rebuild, committed schema snapshot), reference data, and 17 integrity tests
  that must be refused with a genuine integrity error.
- CI: on MySQL 8.0 / 8.4 and MariaDB 10.6 / 11.4, migrate → status → full rollback → migrate via
  the `phinx` command line, then the full database suite. Releases now include `database/`,
  `phinx.php` and `vendor/bin/phinx`.
- docs/database.md: database creation (placeholders only), the two users, migrations, rollback
  rules, reference data and tests.

### Not included (pending or out of scope)
Sensitive field codes (R6/D3), [R] bundle entries of API §6.5, retention policies (S4), the
bootstrap System Owner and Technical Manager grant (RS4/R7), and all Phase 4 work
(authentication, sessions, permission engine).

### Remaining blockers for Phase 4
1. Project-owner approval of Phase 3.
2. Phase 4 decisions still open: RS4, R7, R7-C, R2/R3 (or confirm the interim G10), R8, R19,
   A3–A7, and AC-6 for the provisioning contract.
3. Read-only hosting checks (docs/hosting-compatibility-checklist.md), at least items 4–6
   (engine and version, separate users, CHECK support) before any real database is created.

## Phase 2 — Backend foundation (awaiting approval)

Implements the Phase 2 scope of Backend API Architecture V1.3.1 §18, using approved decisions
A1, A2 and H1.

### Added
- Slim 4 + php-di application with the layered structure of API §2.5 / §2.11.
- Request pipeline in the order of API §2.12: request ID (ULID), security headers (§15.2),
  CORS with an exact allowlist, central JSON error handling, JSON body parsing, routing.
- Standard success and error formats (§4.2–4.3); `ErrorCode` covering exactly the §4.3 table.
- `GET /api/v3/health` (public, Appendix A.1).
- Environment-based settings that fail closed; private `.env`; secret redaction in logs.
- Database connection factory (utf8mb4, UTC, strict mode, native prepared statements) and
  engine detection for MySQL 8.0.16+ / MariaDB 10.6+ (A2). No connection is opened in Phase 2.
- OpenAPI 3.1 contract skeleton with contract tests (route coverage, required `x-*`
  annotations, response schemas, error-code enum).
- PHPUnit, PHPStan (max level, strict rules), PHP-CS-Fixer and `composer audit`.
- CI: quality job, database compatibility matrix (MySQL 8.0, 8.4; MariaDB 10.6, 11.4) and a
  release build with production dependencies (H1).
- Documentation: README, architecture notes, deployment preparation, hosting checklist.

### Not included (by instruction)
Database tables and migrations, role bundles and permission seeds, sessions, authentication,
CSRF, rate limiting, and all business workflows.

### Remaining blockers for Phase 3
1. Project-owner approval of Phase 2.
2. Decisions D1–D5 and AC-4 (field-code seeds), and approval of the bundled recommendations
   (REC) in the decision package.
3. Read-only hosting checks, at least the database engine and version, database user
   privileges and CHECK-constraint support (docs/hosting-compatibility-checklist.md items 4–6).
4. Phinx (approved under A1) to be added when migrations begin.
