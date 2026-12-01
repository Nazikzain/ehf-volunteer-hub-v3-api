# Phase 7 decisions: task reports, files and decision notes (approved)

**Status: approved by the project owner** (approval record below). No approved specification is
changed by this document. Sections 1–7 keep the analysis as presented; "Recommendation" means
"approved rule" unless the approval record says otherwise. **A9-6 was replaced by the owner's
decision on virus scanning.**

## Approval record

| Item | Decision | Rationale recorded with the approval |
|---|---|---|
| W4-1 – W4-9 | Approved as recommended: lifecycle, validation, `reported_minutes` informational, versioning, review rules, feedback required for corrections, G1, independence from task status | Matches the approved API and keeps hours counted only through manual entries |
| A9-1 | Approved: **PDF, DOCX, XLSX, JPG and PNG only** | — |
| A9-2 | Approved: **10 MB per file, 5 files per version** | — |
| A9-3, A9-4 | Approved: carry-forward between versions; private storage outside the web root, random names, restrictive permissions | — |
| A9-5 | Approved: **immediate deletion of unused draft files only when no submitted version references them**; submitted-version attachments are never deleted before an approved retention policy | Data minimisation without losing evidence |
| **A9-6 (replaced)** | **Virus scanning is required for production.** Implement a scanner interface and a quarantine workflow. If scanning is unavailable, files must not be treated as production-safe. Local development may use a clearly identified testing mode, which must not imply production readiness | Owner decision; supersedes the "accept the risk" proposal |
| R17-1 – R17-4 | Approved: Full Admin by role; **Monitoring Admin only through explicit, auditable grants**; visibility, immutability and audit as proposed; review notes deferred to Phase 9 | Follows API §6.7 "Always [A]" |
| W9-1, W9-2 | Approved: one open report per task per volunteer (draft, submitted, under_review, changes_requested), with the proposed concurrency protection | — |
| FA-1 – FA-3 | Approved: drafts frozen on reassignment (author may read, not edit or submit; staff never see them); reports already returned for correction may still be corrected and resubmitted by their author; reports stay linked to their authors | — |
| SEC-1 – SEC-4, AUD-1 – AUD-3 | Approved as recommended | — |

Still pending and unaffected: AC-5, A11, R4/R5/W5 (review notes), R10, R14, S4, A12.

**Sources** (folder `EHF_V3_Architecture_V1.4_Final`):

| Short name | Document |
|---|---|
| API | Backend API Architecture V1.3.1 (approved) |
| DB | MySQL Database Architecture V1.4 |
| WF | Workflow & Business Rules V1.4 |
| DP | Final Architecture Decision Package |
| W2 doc | docs/phase-6-w2-decisions.md (approved 2026-12-01) |

**Labels**, as in the sources: **[A]** approved; **[R]** recommended, not approved; **[IFC]**
interim fail-closed rule; **[NEW]** not in any source, proposed here for the first time.

## Approved rules this phase must keep (not reopened)

| Rule | Source |
|---|---|
| A volunteer's unsubmitted draft is never visible to staff; staff see only submitted, frozen versions | API §7.8 "Drafts [R]" (approved with REC); WF-08 |
| Decision fields: `feedback` visible to the volunteer; `internal_note` in field set `confidential.decision_notes` | API §7.8 [A] |
| `internal_note` needs `confidential.decision_notes.create`, otherwise `403 field_not_permitted` | API §7.8 |
| G1: the decider is not the person who submitted (account or linked volunteer record) → `403 self_decision_forbidden` | API §6.8 [A] |
| Every file download checks access to the owning record; private storage; no public URLs; uploads validated | API §10 [A]; §7.8 `GET /files/{id}/download` [A] |
| Volunteer-facing responses never contain a confidential field | API §6.7 "Always [A]" |
| **Monitoring Admin gets sensitive and confidential field sets only by explicit authorisation** | API §6.7 "Always [A]"; Appendix B (decision notes: Monitoring Admin 🔒) |
| Permission codes and bundles: volunteers hold `self.reports.*`; Full Admin and Monitoring Admin hold `task_reports.view` and `task_reports.decide`; the Technical Manager only through an exception (none eligible, R19) | API Appendix A.1, A.4; seeded bundles |
| Audit events | API Appendix A.1, A.4; WF-08 Audit |
| Versions, decisions and notes are immutable | WF-08 History |
| Version-bound attachments are never removed | DB §5.7.2 CHECK |
| No automatic deletion while retention is empty | DB §5.12 `retention_policies` [A]; S4 pending |
| Approved before: W1, W2 (incl. W2-16 "former assignee"), R6, R13 (Monitoring Admin contact fields in a decision context), REC (`version` on every edit and action; `Idempotency-Key` on creates) | Earlier phases |

**Still pending and not decided here:**
- AC-5: automatic task status changes. While it is pending, a report never changes its task's status.
- A11: notifications. The approved "task report submitted" and "correction requested" events are not sent until Phase 11.
- R10, R14, S4, A12; and the review-notes half of R17 (see R17-3).

---

## Summary of the decisions requested

| ID | Topic | Recommendation in one line |
|---|---|---|
| W4-1 | Report statuses and transitions | Approve WF §3.5 as is: draft → submitted → (under_review) → accepted or changes_requested → resubmitted. Accepted is final |
| W4-2 | "Rejection" | No outright rejection; the API has no reject endpoint. Not adding one now (gap noted) |
| W4-3 | Who may create and edit a report, and on which tasks | The task's current assignee; the task is open (not completed or cancelled) and its project is not final |
| W4-4 | Required content | Drafts may be partial. At submission `title` and `work_summary` are required; the rest is optional within the API lengths |
| W4-5 | `reported_minutes` | Informational only, as DP recommends; 1–100,000 whole minutes; never summed, never counted as hours |
| W4-6 | `progress_percent` in a report | Stored in the version only; does not change the task's progress (AC-5 pending) |
| W4-7 | Submission and resubmission | Each submission freezes a new version, with its attachments. `version` is required; `Idempotency-Key` makes retries safe |
| W4-8 | Review, acceptance and correction | Full Admin or Monitoring Admin, G1, `version` required; start-review optional; feedback required for corrections; decisions bound to the version |
| W4-9 | Task status changes while a report is in progress | Deciding continues whatever the task status; new reports and edits need an open task. No cascade |
| A9-1 | File types | PDF, DOCX, XLSX, JPG, PNG, checked by extension **and** content; macro-enabled, executable, archive and SVG files rejected |
| A9-2 | Sizes and counts | 10 MB per file; 5 attachments per report version |
| A9-3 | Attachments across versions | Each version's attachments are frozen with it; on a correction request the previous version's files are carried into the new draft and may be dropped from it |
| A9-4 | Storage | Outside the web root, random 256-bit key, SHA-256, restrictive permissions; no public path |
| A9-5 | Removing and deleting files | Draft attachments can be removed. The file is deleted only if no submitted version uses it; version files are never deleted (S4 pending) |
| A9-6 | Virus scanning and image metadata | Not available on shared hosting: accept the documented risk with mitigations; no EXIF stripping (owner to confirm) |
| R17-1 | Task report and hours decision notes: Full Admin | Full Admin bundle gains `confidential.decision_notes.view` and `.create` |
| R17-2 | Decision notes: Monitoring Admin | **Explicit grant only**, as API §6.7 [A] requires. The DP wording "deciders (Full Admin, Monitoring Admin)" conflicts with the approved API and is not followed |
| R17-3 | Review internal notes | Defer to Phase 9 with R4, R5 and W5; codes stay with no role |
| R17-4 | Note behaviour | One note per decision, written with it, immutable, never shown to volunteers or in notifications; reads audited |
| W9-1 | One open report per task per volunteer | Approve. Open = draft, submitted, under_review, changes_requested |
| W9-2 | Preventing duplicates | Task row lock plus check, `409 duplicate` naming the caller's existing report; `Idempotency-Key`. No schema change |
| FA-1 | Former assignee's draft | Frozen: the former assignee keeps read-only access; it can't be edited or submitted; staff never see it |
| FA-2 | Former assignee's returned report (changes_requested) | The former assignee may still correct and resubmit it, because it is their past work. Alternative: freeze it too |
| FA-3 | Ownership of historical reports | A report always belongs to its author volunteer; reassignment never moves or hides submitted reports |
| SEC-1 | Volunteer access | Own reports only; another volunteer's report or file returns `404`. Feedback is shown, decider identity and notes are not |
| SEC-2 | Staff access | Submitted versions only; never draft content, including a draft being corrected |
| SEC-3 | File download rule | Author volunteer: own files. Staff with `task_reports.view`: files of submitted versions only. Everyone else: `404` |
| SEC-4 | Direct file access | Impossible by design (outside web root, no URL); also tested |
| AUD-1 | Audit events | Appendix A events, plus `note.viewed` when a response includes decision notes |
| AUD-2 | Privacy-safe details | Ids, version numbers, counts, sizes and types only. Never report text, feedback, notes or original file names |
| AUD-3 | History | Versions, decisions, notes and version-bound attachments immutable and kept; draft edits audited by field name |

---

## 1. W4 — Task report lifecycle

### W4-1 Report statuses and transitions
- **Sources:**
  - WF §3.5 [R]
  - DB §5.1.1: `task_report` = draft, submitted, under_review, changes_requested, accepted (recommended)
  - API §7.3 and §7.8 endpoints
  - DB §5.1.1 `task_report_decision`: start_review, accept, request_correction (approved)
- **Approved rule:** the decision *actions* (start review, accept, request correction) are approved. The status names and transitions are recommended only.
- **Gaps:** none in the transitions themselves.
- **Recommendation:** approve the table below. Every other move returns `409 invalid_transition`.

  | From | To | Endpoint |
  |---|---|---|
  | — | draft | `POST /me/task-reports` |
  | draft, changes_requested | (edited) | `PATCH /me/task-reports/{id}`; attachments |
  | draft, changes_requested | submitted (new version) | `POST /me/task-reports/{id}/submit` |
  | submitted | under_review (optional) | `POST /task-reports/{id}/start-review` |
  | submitted, under_review | accepted | `POST /task-reports/{id}/accept` |
  | submitted, under_review | changes_requested | `POST /task-reports/{id}/request-correction` |

  - `accepted` is final.
  - The volunteer cannot edit while the report is submitted or under review.
  - The volunteer cannot withdraw a submitted report: there is no endpoint.
- **Consequences:** no new values; they are already seeded.

### W4-2 "Rejection"
- **Sources:**
  - WF-08 "Approval / rejection: Accept or request correction (no outright reject) [R]"
  - API §7.8 has no reject endpoint
- **Approved rule:** the API's endpoints, which include no reject.
- **Gap:** a report that will never be accepted (for example, the volunteer has left) has no closing state. It stays `changes_requested` indefinitely.
- **Recommendation:** no outright rejection; do not add an endpoint (that would change the approved API).
  - A report that can't be accepted stays `changes_requested`. Its last feedback explains why.
  - If a closing state is wanted later, it needs a separate API change request (a new AC number) and approval.
- **Consequences:** review queues filter on `submitted` and `under_review`, so dormant `changes_requested` reports don't clutter them.

### W4-3 Who may create and edit a report, and on which tasks
- **Sources:**
  - WF-08 Preconditions: "Own task, not cancelled"
  - API §7.3 `POST /me/task-reports`: "`409` (not own task, or closed)"
  - G9 [A]
  - W2-16 (approved): a former assignee can no longer start reports
  - W2-4 (approved): matrix of what each project status allows
- **Approved rule:**
  - Own task.
  - W2-16: only the current assignee starts reports.
- **Gaps:** "closed" is not defined; editing after a task closes is not covered.
- **Recommendation:**
  - **Create:** only the task's current assignee, on an open task (`not_started`, `in_progress` or `submitted`) whose project is not completed or cancelled. Otherwise `409 invalid_transition`. A task the caller isn't assigned to returns `404` (API §4.4).
  - **Edit, add or remove attachments, submit:** the author, on their own report in `draft` or `changes_requested`, while the task is not `cancelled` (WF-08). Former assignees: see FA-1 and FA-2.
  - On an on-hold project, reports continue (W2-4: work in hand continues).
- **Consequences:** a volunteer can finish a report on a task that Full Admin marked completed in the meantime, but cannot start a new one on it.

### W4-4 Required content
- **Sources:**
  - API §7.8 report fields: `title (1–200)`, `work_summary (≤5000)`, `activities (≤5000)`, `progress_percent (0–100)`, `results (≤5000)`, `challenges (≤5000)`, `reported_minutes?`, `comments (≤2000)`
  - DB §5.7.1: all draft columns nullable
- **Approved rule:** the lengths. Which fields are required is not stated: only `title` has a minimum.
- **Gap:** what must be present at submission.
- **Recommendation:**
  - **Drafts:** may be empty or partial. Every field is optional and nullable, within the lengths.
  - **Submission:** requires `title` (1–200) and `work_summary` (1–5,000). Otherwise `422 validation_failed` listing the missing fields.
  - Text is trimmed; empty strings count as missing.
- **Consequences:** volunteers can save work in progress, and staff always receive a title and a summary.

### W4-5 `reported_minutes`
- **Sources:**
  - API §7.8: "`reported_minutes?` (informational only, W4)"
  - API §17 W4 "Treated as informational"
  - DB §5.7.1 "Informational only (W4)"; DB §14 "Never summed"
  - DP W4 row: "Informational only | Counted → conflicts with manual hours rule [A]"
- **Approved rule:** hours are recorded only through manual hours entries [A] (Phase 8).
- **Gap:** the value range.
- **Recommendation:**
  - Informational only. Optional whole minutes, 1–100,000. The upper bound only stops nonsense values.
  - Never summed, never used in hours, periods, certificates or dashboards.
  - Shown to staff labelled "time reported by the volunteer (not recorded hours)".
- **Consequences:**
  - No double counting with Phase 8 hours.
  - The alternative (counting it) conflicts with the approved manual-hours rule.

### W4-6 `progress_percent` in a report
- **Sources:**
  - API §7.8 report field
  - WF §3.4 (AC-5 pending: automatic task changes proposed only)
  - W2-13 (approved: the task's progress is changed only by `POST /me/tasks/{id}/progress`)
- **Approved rule:** while AC-5 is pending, nothing changes a task's status automatically. W2-13 defines how task progress changes.
- **Gap:** whether a report's progress updates the task.
- **Recommendation:** stored in the report version only. It never changes the task's `progress_percent` or status.
- **Consequences:** volunteers update task progress separately. If AC-5 is approved later, this can be revisited.

### W4-7 Submission and resubmission
- **Sources:**
  - WF-08 Steps "submit (version frozen; attachments bound)" and Exceptions "`409 stale_version`; idempotent submission"
  - DB §5.7.2 `task_report_versions` (UNIQUE (task_report_id, version_no))
  - REC (version, Idempotency-Key)
- **Approved rule:** frozen versions; `version` on actions (REC).
- **Gap:** how "idempotent submission" works.
- **Recommendation:**
  - `POST /me/task-reports/{id}/submit` requires `version`, and validates W4-4 and A9-2.
  - In one transaction:
    - it copies the working fields into a new `task_report_versions` row (`version_no` + 1, `submitted_at`, `submitted_by`);
    - it binds the draft attachments to that version;
    - it sets the status to `submitted`.
  - The route accepts `Idempotency-Key`: a retry with the same key returns the first response. A second submit without it fails with `409 stale_version` or `409 invalid_transition`, so nothing is submitted twice.
  - The task's status is not changed (AC-5).
- **Consequences:** every submission, including each resubmission, is a separate, immutable version.

### W4-8 Review, acceptance and correction
- **Sources:**
  - API §7.8 endpoints and decision fields
  - Appendix A.4 (`task_reports.decide`, Full Admin and Monitoring Admin; G1)
  - WF §3.5 "[R: start-review is optional]"
  - WF-19 (concurrent deciders `409`)
  - DB §5.7.2 `task_report_decisions` (bound to `version_id`; feedback required for request_correction)
- **Approved rule:**
  - Who decides.
  - G1.
  - Feedback is visible to the volunteer.
  - Feedback is required for corrections (DB CHECK).
- **Gaps:**
  - Lengths.
  - Whether `version` is required.
  - Whether start-review blocks other deciders.
- **Recommendation:**
  - **All three actions** require `version`. Concurrent decisions get `409 stale_version` (WF-19).
  - **G1** is checked on all three (`403 self_decision_forbidden`, audited as refused).
  - **start-review** is optional. It records a `start_review` decision row and the `under_review` status. It does not lock other deciders out.
  - **accept:**
    - `feedback` is optional, up to 2,000 characters;
    - `internal_note` is optional, up to 5,000 characters, and follows R17.
  - **request-correction:**
    - `feedback` is required, 1–2,000 characters;
    - `internal_note` follows the same rule.
  - **Every decision** is bound to the current version.
  - **The decider's view** includes the decision context (API §6.6): volunteer basic fields plus the contact fields the decider may read there (R13 for Monitoring Admin), project and task, and whether the volunteer was actively assigned.
- **Consequences:** a correction request always tells the volunteer what to change, and the decided version is always identifiable.

### W4-9 Task status changes while a report is in progress
- **Sources:**
  - W2-12, W2-19 (approved: no automatic side effects)
  - WF-08 Preconditions
- **Gap:** what happens to reports when a task is completed or cancelled.
- **Recommendation:**
  - **No automatic changes** to reports in either direction.
  - **Decisions** on submitted reports stay possible whatever the task's status: the work was done.
  - **New reports** need an open task (W4-3).
  - **Editing and resubmitting** need the task not to be `cancelled`.
  - A cancelled task's reports in draft or `changes_requested` stay as they are, read-only for the volunteer.
- **Consequences:** this is consistent with the approved preference for blocking over cascading.

---

## 2. A9 — File uploads

### A9-1 Permitted file types
- **Sources:**
  - API §10 [R]: "checked by extension **and** by the type detected from the content. Recommended: PDF, DOCX, XLSX, JPG, PNG … Rejected: macro-enabled, executable and archive files"
  - DP A9 row
  - API Appendix E item 5
- **Approved rule:** uploads are validated [A]. The types themselves are recommended only.
- **Gaps:**
  - DOCX and XLSX are technically ZIP archives, so "archive files rejected" must not reject them.
  - Content detection on shared hosting may report them as `application/zip`.
- **Recommendation:**

  | Type | Extensions | Content check |
  |---|---|---|
  | PDF | `.pdf` | Detected `application/pdf` |
  | Word | `.docx` | Office Open XML package containing `word/document.xml`; no `vbaProject.bin` |
  | Excel | `.xlsx` | Office Open XML package containing `xl/workbook.xml`; no `vbaProject.bin` |
  | Image | `.jpg`, `.jpeg`, `.png` | Detected `image/jpeg` / `image/png`, and readable as an image |

  - The extension and the content must agree.
  - Everything else is refused with `415 unsupported_media_type`, including:
    - macro-enabled Office files (`.docm`, `.xlsm`) and old binary Office files (`.doc`, `.xls`);
    - other archives (`.zip`, `.rar`, `.7z`);
    - executables and scripts;
    - HTML and **SVG** (SVG can carry scripts);
    - empty files.
- **Consequences:**
  - Matches what the frontend accepts now.
  - Needs PHP's `fileinfo` and `zip` extensions on the host (hosting check).

### A9-2 Sizes and counts
- **Sources:**
  - API §10 [R] "10 MB per file; 5 per report (A9)"
  - API §7.3: `413`, `415`, `422 too_many_files (A9)`, `409` when the report is not editable
- **Gap:** whether "5 per report" means per version or over the report's whole life.
- **Recommendation:**
  - At most **10 MB** (10,485,760 bytes) per file. Larger files return `413 payload_too_large`.
  - At most **5 attachments in one version**: the draft set plus carried-forward files (A9-3). A sixth returns `422 too_many_files`.
  - A report with three versions may therefore reference up to 15 files over its life.
  - Both limits are application settings, so a later change needs no code.
- **Consequences:**
  - Hosting must allow `upload_max_filesize` and `post_max_size` above 10 MB (hosting check).
  - Up to 50 MB of uploads per report version.

### A9-3 Attachments across versions
- **Sources:**
  - DB §5.7.2 `task_report_attachments`: `version_id NULL` while a draft attachment; "version-bound attachments are never removed"
  - WF-08 "attachments bound" at submission
- **Gap:** how a resubmission (version 2) gets the files of version 1. An attachment row belongs to one version only.
- **Recommendation:**
  - At submission, the draft attachment rows are bound to the new version.
  - When staff request corrections, the previous version's files are **carried forward**: new draft rows referencing the same `file_id`, with no copy of the bytes.
  - The volunteer may remove a carried-forward file from the new draft. That affects only the next version; the earlier version keeps it.
- **Consequences:**
  - Each version shows exactly what was submitted with it.
  - The volunteer does not re-upload unchanged files.
  - No schema change.

### A9-4 Private storage
- **Sources:**
  - API §10 [A] private storage, no public URLs
  - API §10 [R] "outside the web root, under a random key, with a SHA-256 recorded; original filenames cleaned and used only in `Content-Disposition`"
  - DB §5.2.9 `files` (`storage_key CHAR(64)` unique random; `sha256`; `mime_detected`; no URL column [A])
- **Gaps:**
  - Where the directory is.
  - Permissions.
  - How original names are cleaned.
- **Recommendation:**
  - **Location:** a directory set by a new setting `FILE_STORAGE_PATH`. Start-up is refused if the path is inside `public/`.
  - **Storage key:** 32 random bytes as 64 hex characters, in two-level subfolders (`ab/cd/<key>`).
  - **Writing:** files are written to a temporary name and then moved into place. The SHA-256 is recorded. Folders are `0700` and files `0600`. A deny-all `.htaccess` is placed in the root as an extra safeguard.
  - **Original names:**
    - reduced to a safe file name (path parts, control characters and leading dots removed; at most 255 characters);
    - kept only for `Content-Disposition` (RFC 6266/5987 encoding);
    - never used for storage.
  - **Downloads:** streamed by the API only.
- **Consequences:**
  - One new setting.
  - The hosting checklist gains "a writable directory outside the web root".

### A9-5 Removing, retaining and deleting files
- **Sources:**
  - API §7.3 `DELETE /me/task-reports/{id}/attachments/{fileId}` ("editable reports only")
  - DB §5.2.9 `files.deleted_at` (soft)
  - DB §5.12: no hard deletes of business data (P6); retention empty until EHF approves; no automatic deletion [A]
  - S4 pending
- **Approved rule:** no automatic deletion while retention is empty.
- **Gaps:**
  - What happens to the stored bytes when a volunteer removes a draft attachment.
  - Abandoned uploads.
- **Recommendation:**
  - **Removing a draft attachment** sets the attachment row's `removed_at`. If no version-bound row uses that file, the file row gets `deleted_at` and the stored bytes are deleted immediately. Only the volunteer ever saw that file, so this is data minimisation.
  - **A file used by any submitted version** is never deleted (DB CHECK) until an approved S4 policy says otherwise.
  - **Failed or partial uploads** leave no file row; temporary files are removed at once.
  - **No scheduled clean-up** in Phase 7.
- **Alternative:** keep removed draft files until S4 decides.
- **Consequences:** storage holds only submitted evidence and current drafts; nothing that staff relied on is ever removed.

### A9-6 Virus scanning and image metadata (superseded — see the approval record and "Scanning as implemented" below)
- **Sources:**
  - API §10 [R] "Virus scanning isn't available on shared hosting (known risk)"
- **Approved rule:** none. The risk is documented.
- **Gaps:**
  - Whether to accept that risk.
  - Photos may contain location data (EXIF).
- **Recommendation:**
  - Accept the documented risk, with these mitigations:
    - strict type allowlist (A9-1);
    - downloads always as `attachment`, with `nosniff` and `no-store`;
    - no inline display;
    - no macro-enabled files.
  - Do not strip image metadata in Phase 7: it needs image libraries the host may lack (hosting check). Volunteer guidance should advise against location-tagged photos.
  - If the host offers ClamAV, scanning can be added later without an API change.
- **Consequences:**
  - Residual risk: a malicious but valid PDF or Office file could reach staff computers. Staff devices' own protection remains the last line.
  - The owner needs to confirm acceptance of this risk.

---

## 3. R17 — Decision notes and review notes

### R17-1 Decision notes: Full Admin
- **Sources:**
  - API §6.5 table (`confidential.decision_notes.*`: Full Admin "R6/R17 (IFC: none)")
  - Appendix B (task report and hours internal decision notes: Full Admin "R6/R17")
  - DP R17 row: "Deciders (Full Admin, Monitoring Admin) create and view decision notes"
  - R6 as approved in Phase 5 (volunteer notes only; R17 explicitly left out)
- **Approved rule:** the codes exist; no role holds them [IFC].
- **Gap:** the decision itself.
- **Recommendation:** add `confidential.decision_notes.view` and `.create` to the **Full Admin** bundle (a reference-data migration; no schema change).
- **Consequences:**
  - The same codes cover hours decision notes (Phase 8), so this decides both.
  - Full Admins can record and read staff-only reasons behind decisions.

### R17-2 Decision notes: Monitoring Admin — conflict found
- **Sources:**
  - **API §6.7 "Always [A]: Sensitive and confidential sets for Monitoring Admin need explicit authorisation."**
  - Appendix B: Monitoring Admin "🔒 (R17)"
  - API §7.2: field codes are granted through `POST /users/{id}/grants`, "how Monitoring Admin's explicit authorisation … is given [A]"
  - DP R17 row: "Deciders (Full Admin, Monitoring Admin) create and view"
- **Conflict:** the DP recommendation would put the codes in the Monitoring Admin bundle, which contradicts the approved API rule.
- **Recommendation:** follow the approved API.
  - Monitoring Admin gets decision-note codes **only by explicit, audited grant** from a Technical Manager (`POST /users/{id}/grants`, `permission.granted`), per person.
  - Without the grant, a Monitoring Admin who sends `internal_note` gets `403 field_not_permitted` (approved API behaviour), and notes are left out of what they see.
- **Alternative:** bundle the codes for Monitoring Admin. This needs an API amendment, which is not proposed.
- **Consequences:**
  - Monitoring Admins can decide reports without notes by default.
  - Each one who needs notes is authorised individually, with a reason and an optional expiry.

### R17-3 Review internal notes
- **Sources:**
  - DP R17 row ("review notes: author writes, author and approver view")
  - WF-11 (authors R4, held by no role [IFC])
  - Appendix B (review internal notes: Monitoring Admin 🔒 [A])
  - API §18 (reviews are Phase 9)
- **Gap:** review authors are undecided (R4), and the approver is Monitoring Admin, which is again "explicit authorisation only".
- **Recommendation:**
  - Defer the review-notes half of R17 to Phase 9, together with R4, R5 and W5.
  - `confidential.review_notes.*` stays held by no role.
- **Consequences:** nothing is lost: reviews don't exist until Phase 9.

### R17-4 How decision notes behave
- **Sources:**
  - DB §5.7.2 `task_report_decision_notes` (one row per decision: PK decision_id; CRE)
  - WF-08 History "notes immutable"
  - API §6.7 (never in volunteer responses)
  - WF-14 (notifications carry no confidential values)
  - API §10 export pipeline (confidential only when permitted)
- **Gaps:** length, visibility details, auditing of reads.
- **Recommendation:**
  - **Authorship and storage:**
    - at most one note per decision, 1–5,000 characters;
    - written in the same transaction as the decision; the author is the decider;
    - never edited or deleted.
  - **Visibility:**
    - shown in `GET /task-reports/{id}` only to holders of `.view`, next to their decision;
    - never in `/me` responses, notifications, the list view or exports, unless a later approved export rule includes it.
  - **Audit:**
    - each decision's audit record notes `internal_note: true/false`, never the text;
    - a report detail that returns at least one note is audited as `note.viewed` (resource `task_report`), as for volunteer notes in Phase 5.
- **Consequences:** a full, immutable trail of who wrote and who read staff-only notes.

---

## 4. W9 — One open report per task per volunteer

### W9-1 The rule
- **Sources:**
  - WF-08 Preconditions "W9 (proposed): one open report per task per volunteer [IFC]"
  - WF §7 "W9 (proposed, not approved)"
  - DB §5.7.1 "No uniqueness on (task_id, volunteer_id) (W9, proposed)"
  - DB §14 "application rule [IFC]"
  - DP W9 row
- **Approved rule:** none. W9 is proposed only.
- **Gap:** what "open" means; whether a new report may follow an accepted one.
- **Recommendation:**
  - Approve one **open** report per task per volunteer.
  - **Open** = `draft`, `submitted`, `under_review` or `changes_requested`. **Closed** = `accepted`.
  - After acceptance, the same volunteer may start another report on the same task while the task is still open (W4-3), for example for ongoing work reported in stages.
- **Consequences:**
  - No parallel drafts competing for review.
  - Several volunteers (successive assignees) can each have their own report on one task.

### W9-2 Preventing duplicates
- **Sources:**
  - WF-19 (Idempotency-Key)
  - DB §5.7.1 (no unique key, on purpose)
  - API §7.3 `POST /me/task-reports` `409`
- **Gap:** enforcement under simultaneous requests.
- **Recommendation:**
  - `POST /me/task-reports` locks the task row, checks for an open report by the caller on that task, and refuses with `409 duplicate`. The detail gives the caller's existing report id, which is their own record.
  - The route accepts `Idempotency-Key`, so a double-click returns the same draft.
  - No database change.
- **Alternative:** enforce at database level with a generated "open key" column. This is a schema change to DB V1.4 and is not proposed.
- **Consequences:** the existing Phase 6 locking pattern serialises the check, so duplicates can't slip through.

---

## 5. Former assignee reports (deferred by W2-16)

### FA-1 Drafts of a former assignee
- **Sources:**
  - W2-16 (approved): "what happens to an unsubmitted draft is decided in Phase 7 (W4/W9). Until then it cannot be submitted"
  - API §7.8 drafts never visible to staff
  - W2-19 (no automatic changes)
- **Gap:** the final rule.
- **Recommendation:**
  - The draft is **frozen**, not deleted:
    - the former assignee keeps read-only access through `/me/task-reports`;
    - they can't edit it, add or remove attachments, or submit it (`409 invalid_transition`, "you are no longer assigned to this task");
    - staff never see it.
  - If the task is later reassigned back to the same volunteer, the draft becomes editable again.
  - A frozen draft does not count against the new assignee: W9 is per volunteer.
- **Consequences:**
  - Nothing is lost or exposed.
  - The new assignee starts their own report.
  - Frozen drafts stay in storage (A9-5) until S4 decides retention.

### FA-2 A former assignee's report returned for correction
- **Sources:**
  - W2-16 (approved): "their own submitted reports … stay visible to them"
  - WF-08 Steps (corrections and resubmission)
- **Gap:** whether corrections may continue after reassignment.
- **Recommendation:** **allow.** The former assignee may still edit and resubmit a report already in `changes_requested`, because it describes work they did. They cannot start new reports on the task (W2-16).
- **Alternative:** freeze it like a draft. The report would then stay `changes_requested` permanently (see W4-2).
- **Consequences:**
  - Past work can still be completed and accepted.
  - The owner to choose between allow and freeze.

### FA-3 Ownership of historical reports
- **Sources:**
  - DB §5.7.1 `task_reports.volunteer_id` (the author)
  - WF-07 "Reassignment retains the earlier assignee's reports and hours"
- **Recommendation:**
  - A report belongs permanently to its author volunteer.
  - Reassignment never moves, hides or deletes submitted reports. Staff see the author on every report.
  - The author always sees their own reports and decisions (feedback only).
- **Consequences:** contributions stay attributable to the person who did the work.

---

## 6. Report and attachment security

### SEC-1 Volunteer access
- **Sources:**
  - API §7.3 (`/me/*` record from the session only; no confidential fields)
  - Appendix A.1 ("Own; feedback only")
  - API §4.4 (404 for records outside scope)
- **Recommendation:**
  - Volunteers reach only their own reports (`task_reports.volunteer_id` is their record). Any other id returns `404`, which doesn't reveal whether it exists.
  - **Decisions:** responses show the decision type, time and `feedback`. They never show internal notes, and never the decider's identity (as in W2-20).
  - **Staff endpoints:** volunteers can't use them (route permission, `403`).

### SEC-2 Staff access
- **Sources:**
  - API §7.8 (staff see only submitted, frozen versions)
  - Appendix A.4 (`task_reports.view`: Full Admin, Monitoring Admin)
  - Appendix B (drafts ⛔ to staff [R])
- **Gap:** a report in `changes_requested` has both frozen versions and a working copy being edited.
- **Recommendation:**
  - Staff responses are built **only from `task_report_versions`, decisions and version-bound attachments**, never from the working columns of `task_reports`.
  - A report that has never been submitted (version 0) is invisible to staff: it is absent from lists and returns `404` on detail.
  - The Technical Manager and System Owner have no access (🛡 means an exception only, and none is eligible).
- **Consequences:** a draft can never reach staff through any endpoint, including the queue, detail, downloads and exports.

### SEC-3 File download rule (`GET /files/{id}/download`)
- **Sources:**
  - API §7.8 [A] ("Access to the record that owns the file is checked every time"; `404` otherwise)
  - API §10 (report attachments follow the report version)
  - Appendix A.4 (`file.downloaded`)
- **Recommendation:** the route is signed-in only; the service decides from the record that owns the file. For a report attachment:

  | Caller | May download |
  |---|---|
  | The author volunteer | Their own files: drafts, carried-forward files and versions, including a frozen draft |
  | Holder of `task_reports.view` | Files bound to a **submitted version** only |
  | Anyone else (other volunteers, Technical Manager, owners) | Nothing |

  - A deleted file, or a file the caller may not see, returns `404`.
  - Responses are streamed with `Content-Disposition: attachment`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, and the stored detected type. They are never shown inline.
  - Every successful download is audited.
- **Consequences:** a file's visibility always matches its report's.

### SEC-4 Direct file access
- **Sources:** API §10 [A] (no public URLs); DB §5.2.9 (no URL column [A]).
- **Recommendation:**
  - Files are never under `public/`, and no URL, path or storage key is ever returned to a client (responses carry the file id only).
  - Start-up refuses a storage path inside the web root (A9-4).
  - Tests prove that:
    - storage keys never appear in responses;
    - the storage directory is not inside `public/`;
    - every role outside SEC-3 gets `404`.
- **Consequences:** the only way to a file is the checked download endpoint.

---

## 7. Audit and history

### AUD-1 Events
- **Sources:**
  - Appendix A.1, A.4
  - WF-08 Audit
  - API §11 [A] ("approval decisions (hours, task reports, reviews)")
  - Phase 5 precedent (`note.viewed`, REC)
- **Recommendation:**

  | Event | When |
  |---|---|
  | `task_report.created` | Volunteer creates a draft |
  | `task_report.updated` | Draft or correction edited |
  | `task_report.submitted` | Each submission or resubmission |
  | `file.uploaded` / `file.removed` | Draft attachment added or removed |
  | `task_report.review_started` | Optional start of review |
  | `task_report.accepted` / `task_report.correction_requested` | Decisions |
  | `file.downloaded` | Every download |
  | `note.viewed` | A report detail that returns at least one decision note (R17-4) |

  - Refusals are audited separately as `denied`:
    - G1 (`self_decision_forbidden`);
    - `field_not_permitted` for `internal_note` (API §11 [R]);
    - route refusals.
- **Consequences:** every approval decision is traceable (API §11 [A]).

### AUD-2 Privacy-safe details
- **Sources:** API §11 [R] ("minimal redacted details"); WF-18 ("Details redacted [A]"); Phase 5 and 6 practice.
- **Recommendation:**
  - **Details may hold:** report id, task id, version number, decision type, `internal_note: true/false`, attachment count, file id, size and detected type, and changed field names.
  - **Details never hold:** report text, feedback, note text, or original file names (these can contain personal information).
  - Draft content is never written to the audit log (drafts are private).
- **Consequences:** the audit log can be shown to the Technical Manager (security events) without exposing report content.

### AUD-3 History
- **Sources:** WF-08 History ("Versions, decisions and notes immutable"); DB §5.7.2 (P4 tables; attachment CHECK).
- **Recommendation:**
  - **Never edited or deleted:** versions, decisions, notes and version-bound attachments.
  - **Draft edits:** not versioned, only audited by field name. The working copy is private and is replaced on each edit.
  - **Staff history:** `GET /task-reports/{id}` lists every version with its decisions, in order.
  - **Volunteer history:** `GET /me/task-reports/{id}` lists their versions and the feedback.
- **Consequences:** a complete review trail per version, without keeping private draft history.

---

## Scanning as implemented (owner decision on A9-6)

- **Scanner interface** (`Files\FileScanner`) with three implementations, chosen by `FILE_SCANNER`:
  - `clamav` (ClamAV daemon over its INSTREAM protocol, `CLAMAV_ADDRESS`): the production scanner;
  - `testing`: a clearly labelled development scanner. It is refused at start-up outside
    `APP_ENV=local` or `testing`. It treats the standard EICAR test string as infected and everything
    else as **unverified**;
  - unset: no scanner, so every upload waits in quarantine.
- **Quarantine workflow.** Every upload lands in a quarantine area first and is scanned
  immediately.
  - *Clean* (ClamAV) moves the file to the clean area.
  - *Infected*: the file is deleted, nothing is recorded as an attachment, the upload is refused, and
    the refusal is audited.
  - *Scanner unavailable*: the file stays in quarantine as **pending**. It cannot be downloaded or
    submitted, and a re-scan command retries it.
  - *Testing mode*: the file goes to a separate "unverified" area and is reported as
    `testing_unverified`, never as clean.
- **No schema change.** The approved `files` table has no scan column, so the scan state is the
  storage area the file is in. Every response reports it as `scan_status`.
- `GET /system/health` reports the scanner mode, so a deployment without a real scanner is visible.

## Implementation (Phase 7)

Implemented on branch `phase-7-task-reports`; see CHANGELOG.md.

- **Migration:** S03 (reference data only) adds `confidential.decision_notes.view` and `.create` to
  the Full Admin bundle. No schema change.
- **New settings:** `FILE_STORAGE_PATH`, `FILE_SCANNER`, `CLAMAV_ADDRESS`, `UPLOAD_MAX_FILE_BYTES`,
  `UPLOAD_MAX_FILES_PER_VERSION`.
- **Command:** `bin/rescan-quarantine` (shipped in the release package).
- **Implementation choices** (existing API §4.3 codes only):

  | Situation | Response |
  |---|---|
  | Infected upload | `422 validation_failed` (detail `malware_detected`); nothing stored; audited as refused |
  | Submit while an attachment is pending a scan | `409 invalid_transition` (detail `scan_pending`) |
  | Download of a file still in quarantine | `503 maintenance` |
  | Uploads with no storage configured | `503 maintenance` |
  | Second open report for the same task | `409 duplicate` (detail names the caller's own open report) |

- **Scan state in testing mode.** Files that passed only the testing scanner may be submitted and
  downloaded so the workflow can be exercised locally. They are always labelled
  `testing_unverified` in responses and in the `X-EHF-Scan-Status` download header, and that mode is
  refused at start-up outside local and testing environments.

## Implementation impact once approved (for information)

- **One reference-data migration** (R17-1): two Full Admin bundle entries. No schema change.
- **One new setting:** `FILE_STORAGE_PATH`, plus configurable limits for A9-2.
- **13 endpoints:**
  - `/me/task-reports` (list, detail, create, edit, submit, add and remove attachment)
  - `/task-reports` (queue, detail, start-review, accept, request-correction)
  - `GET /files/{id}/download`
- **Contract:** OpenAPI 0.7.0.
- **Hosting checks** to add:
  - PHP `fileinfo` and `zip`;
  - upload limits ≥ 10 MB;
  - a writable directory outside the web root;
  - image library and ClamAV availability (optional).

**Approval form:**
- Approve all as recommended ☐, or item by item:
  - W4-1 ☐ · W4-2 ☐ · W4-3 ☐ · W4-4 ☐ · W4-5 ☐ · W4-6 ☐ · W4-7 ☐ · W4-8 ☐ · W4-9 ☐
  - A9-1 ☐ · A9-2 ☐ · A9-3 ☐ · A9-4 ☐ · A9-5 ☐ (delete unused draft files / keep until S4) · A9-6 ☐ (accept the scanning risk)
  - R17-1 ☐ · R17-2 ☐ (explicit grant for Monitoring Admin, per API §6.7) · R17-3 ☐ (defer review notes) · R17-4 ☐
  - W9-1 ☐ · W9-2 ☐
  - FA-1 ☐ · FA-2 ☐ (allow corrections / freeze) · FA-3 ☐
  - SEC-1 ☐ · SEC-2 ☐ · SEC-3 ☐ · SEC-4 ☐
  - AUD-1 ☐ · AUD-2 ☐ · AUD-3 ☐
