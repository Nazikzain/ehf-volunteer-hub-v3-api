# Phase 8 decisions: volunteer hours (W3) and approved-hours corrections (R9) — approved

**Status: approved by the project owner** (approval record below). No approved specification is
changed by this document. Sections W3 and R9 keep the analysis as presented; "Recommendation" means
"approved rule" **unless the approval record says otherwise — R9-1/2/3 and R9-5/R9-7 were
changed by the owner.**

## Approval record

| Item | Decision | Rationale recorded with the approval |
|---|---|---|
| W3-1, W3-2 | Approved: lifecycle and transitions; required fields and validation | — |
| W3-3 | **Minutes only**; no start or end times | Simpler; no daylight-saving ambiguity |
| W3-4 | Maximum 1,440 minutes per entry **and** per volunteer per UK calendar day across live entries | — |
| W3-5 | Maximum backdating 90 days; no future dates | — |
| W3-6 | Exact duplicate live entries refused; daily limit enforced with concurrency protection | — |
| W3-7, W3-8 | Volunteers enter minutes (frontend calculation is convenience only); edit only when a correction is requested, withdraw only while submitted, both with the current version and a revision history | — |
| W3-9 – W3-11 | Own entries, totals and decision reasons for volunteers (no internal notes, no decider identity); Full Admin and Monitoring Admin review under the conflict-of-interest rule; hours and task reports independent | — |
| W3-12 | Reported minutes are **never converted, copied or pre-filled** into hours | — |
| W3-13 | Immutable, privacy-safe audit and revision history | — |
| R9-1 – R9-3 (**changed**) | Explicit, individually assigned permissions only (`hours.approved.correct`, `hours.approved.void`); never by role. A Technical Manager grants them to **named Full Admin or Monitoring Admin users**. **Grants must have an expiry of at most 90 days**; renewal needs a new grant; all auditable | Tighter than proposed: time-limited, named authority |
| R9-4 | A reason is required and visible to the volunteer; no evidence-file upload in this phase | — |
| R9-5 (**changed**) | **Four-eyes approval is mandatory for corrections and voids.** The initiator cannot approve; neither person may be the volunteer. **A void also needs second-person approval before it takes effect** | Supersedes "voids take effect immediately" |
| R9-6 | Corrections create new revisions; entries, revisions and approvals are never overwritten | — |
| R9-7 (**changed**) | Only the current approved revision counts. **Pending corrections and pending voids do not change counted hours until approved** | Supersedes the Database V1.4 §5.8.4 [R] note "until then the entry is not counted" (a recommendation, not an approved rule) |
| R9-8 | Audit with minutes before and after; refusals logged; never free-text reasons | — |

Still pending and unaffected: W6, W7, S2 (Phase 10), A11, R10, R14, R16, S1, S4.

**Sources** (folder `EHF_V3_Architecture_V1.4_Final`):

| Short name | Document |
|---|---|
| API | Backend API Architecture V1.3.1 (approved) |
| DB | MySQL Database Architecture V1.4 |
| WF | Workflow & Business Rules V1.4 |
| DP | Final Architecture Decision Package |
| Phase docs | docs/phase-5-decisions.md, docs/phase-6-w2-decisions.md, docs/phase-7-decisions.md (approved) |

**Labels**, as in the sources: **[A]** approved; **[R]** recommended, not approved; **[IFC]**
interim fail-closed rule; **[NEW]** not in any source, proposed here for the first time.

## Approved rules this phase must keep (not reopened)

| Rule | Source |
|---|---|
| Manual hours only; whole minutes; only approved minutes count towards certificates | API §7.9 [A]; AR-20 |
| Entry fields: `project_id`, `task_id?`, `activity_date`, `duration_minutes` (integer), `description (1–2000)`, `location? (≤200)` | API §7.9 [A] |
| `duration_minutes > 0` | DB §5.8.1 CHECK [A] |
| Decision actions approve, reject, request correction | API §7.9 [A]; WF §3.6 [A] |
| A reason is required for reject and request-correction, and is visible to the volunteer | API §7.9 [A]; DB §5.8.3 CHECK |
| The volunteer corrects their own submission only when corrections are requested (`PATCH /me/hours/{id}`) | API §7.9 [A]; Appendix A.1 |
| Changes to approved records (`/correct`, `/void`) are held by no role until W3 (Full Admin) and R9 (Monitoring Admin) are decided | API §7.9, §6.5 [IFC] |
| G1: the decider is not the person who submitted (account or linked volunteer record) | API §6.8 [A]; DB §5.8.4 |
| Decisions are tied to the exact revision; revisions and decisions are immutable | DB §5.8.2–5.8.3; WF-10 History |
| A staff correction is **not counted until a new approve decision** is recorded on it by someone other than the volunteer, and is blocked while an issued certificate covers the entry | DB §5.8.4 [R]; WF-10 Steps [R] (W7) |
| Decision notes follow R17: Full Admin by role, Monitoring Admin by explicit grant | Phase 7 approval (R17-1, R17-2) |
| Task report `reported_minutes` are informational only and never counted as hours | Phase 7 approval W4-5 |
| Every PATCH and action sends `version`; creates accept `Idempotency-Key` | REC |
| "Today" is the Europe/London calendar date | Phase 6 approval W2-11 (pattern) |
| Blocking rules are preferred to cascading changes | Phase 6 approval record |
| Audit details hold names and ids, never free text | Phase 5–7 approvals (AUD-2) |
| Completed volunteering periods are never overwritten | DB §5.1.1 (MI §11 [A]) |

**Still pending and not decided here:**
- W6, W7, S2: periods and certificates (Phase 10).
- A11: the "hours approved / rejected" notifications are approved events, but are not sent until Phase 11.
- R10, R14, R16, S4.

---

## Summary of the decisions requested

### W3 — Volunteer hours

| ID | Topic | Recommendation in one line |
|---|---|---|
| W3-1 | Lifecycle and statuses | submitted → approved \| rejected \| correction_requested; correction_requested → submitted (new revision); submitted → withdrawn. Activate `withdrawn`. Approved, rejected and withdrawn are final for the volunteer |
| W3-2 | Required fields and validation | The approved API fields. The project must be one the volunteer was assigned to on the date. An optional task must belong to the project and have been assigned to the volunteer |
| W3-3 | Start/end time, duration, timezone | **Duration only** (DP). No start, end or crosses-midnight fields; those columns stay empty. `activity_date` is a UK calendar date |
| W3-4 | Minimum and maximum duration | 1–1,440 minutes per entry, and at most 1,440 minutes per volunteer per date across live entries |
| W3-5 | Backdating | No future dates; at most **90 days** back (DP), checked when the entry is created and whenever the date changes |
| W3-6 | Overlaps and duplicates | Daily cap (W3-4) instead of a time overlap check; an exact duplicate of a live entry is refused (`409 duplicate`); `Idempotency-Key`; per-volunteer lock |
| W3-7 | Manual duration versus start/end entry | The volunteer enters minutes. Any calculator in the frontend is a convenience only; the server stores minutes |
| W3-8 | Submission, withdrawal, editing, resubmission | Submit creates revision 1; withdraw only while `submitted`; edit only when `correction_requested` (new `resubmission` revision); every change re-validated |
| W3-9 | Volunteer access | Own entries, revisions, decisions with the `reason` only (no notes, no decider identity) and own totals; others' entries `404` |
| W3-10 | Staff review and approval | Full Admin and Monitoring Admin (`hours.decide`); G1; `version` required; decision context with R13 contact for Monitoring Admin; totals in `meta.totals` |
| W3-11 | Relationship with task reports | Independent records. An hours entry may name a task; approving one never affects the other |
| W3-12 | Can reported minutes create hours? | **No.** Never converted, copied, pre-filled or totalled into hours by the server |
| W3-13 | Audit, history, correction | Every change is a revision or decision row (immutable) plus an Appendix A audit event with ids and minutes only |

### R9 — Approved-hours corrections

| ID | Topic | Recommendation in one line |
|---|---|---|
| R9-1 | Who can correct approved entries | **Option B (recommended):** only staff explicitly granted `hours.approved.correct` (a Full Admin or Monitoring Admin, per person, by a Technical Manager). Option A: every Full Admin by role |
| R9-2 | Who can void approved entries | Same as R9-1, with `hours.approved.void` |
| R9-3 | Explicit permission | Yes, an explicit, audited, optionally time-limited grant (Option B). DP's "Monitoring Admin: No" becomes "not by role" |
| R9-4 | Reasons and evidence | Reason required (1–1,000), shown to the volunteer. No file evidence (no approved storage purpose); the reason may cite a reference |
| R9-5 | Second approval | **Corrections:** yes, an approve decision by a third person (not the volunteer, not the corrector). **Voids:** take effect at once (removing credit) |
| R9-6 | Preserving the original | New `staff_correction` revision; the earlier revisions and approve decision stay; nothing is overwritten or deleted |
| R9-7 | Effect on totals and reports | Counted = entries `approved` on their current revision. A pending correction and a void are not counted. Refused while a certificate or completed period covers the entry |
| R9-8 | Audit and history | `hours.corrected`, `hours.voided` (Appendix A), plus the normal approve; refusals audited; ids, revision numbers and minutes only |

---

## W3 — Volunteer hours

### W3-1 Lifecycle and statuses
- **Sources:**
  - WF §3.6 (decision actions [A]; value names and other transitions [R], W3)
  - DB §5.1.1: `hours` = submitted, approved, rejected, correction_requested (recommended); withdrawn, voided (interim, **inactive**)
  - API §7.3 `POST /me/hours/{id}/withdraw` "Withdraw before a decision" (W3); DP §2 note on withdrawal
- **Approved rule:**
  - The three decision actions.
  - The volunteer edits only when corrections are requested.
  - Withdrawal is disabled in the interim (`409`).
- **Gaps:**
  - Value names.
  - Whether withdrawal is allowed, and from which statuses.
  - Whether rejected entries can be reopened.
- **Recommendation:**

  | From | To | Endpoint | Who |
  |---|---|---|---|
  | — | submitted (revision 1, `submission`) | `POST /me/hours` | Volunteer |
  | submitted | approved | `POST /hours/{id}/approve` | Full Admin, Monitoring Admin |
  | submitted | rejected (reason) | `POST /hours/{id}/reject` | Same |
  | submitted | correction_requested (reason) | `POST /hours/{id}/request-correction` | Same |
  | correction_requested | submitted (new `resubmission` revision) | `PATCH /me/hours/{id}` | Volunteer |
  | submitted | **withdrawn** | `POST /me/hours/{id}/withdraw` | Volunteer |
  | approved | voided / submitted (staff correction) | R9 below | — |

  - Activate the `withdrawn` value as reference data. Withdrawal is allowed only from `submitted`, as WF §3.6 lists, not from `correction_requested`; a volunteer who wants to give up there resubmits and then withdraws.
  - `rejected` and `withdrawn` are final. A new entry is created instead; W3-6 allows this because final entries are not "live".
- **Consequences:** matches DP W3 ("withdrawal allowed before a decision"); no schema change.

### W3-2 Required fields and validation
- **Sources:**
  - API §7.9 entry fields [A]
  - WF-09 Preconditions ("Account active; assignment to the project active on the activity date [R]") and Validation [R]
  - DB §5.8.1 composite FK (task belongs to the entry's project) [R]
- **Approved rule:** the fields and lengths; integer minutes.
- **Gaps:**
  - What "assignment active on the date" means after an assignment has ended.
  - Rules for the task.
  - Project status.
- **Recommendation:**
  - **Required:**
    - `project_id`;
    - `activity_date` (`YYYY-MM-DD`);
    - `duration_minutes` (W3-4);
    - `description` (1–2,000, trimmed).
  - **Optional:** `task_id`, `location` (1–200).
  - **Assignment on the date:** the volunteer has an assignment to the project (active or ended) with `start_date ≤ activity_date` and (`end_date` empty or `≥ activity_date`). Otherwise `422 validation_failed` (WF-09 Exceptions).
  - **Project status:** none required. Work done before a project closed can still be recorded within the backdating limit; closed projects have only ended assignments (W2-3), whose dates still cover past work.
  - **Task:**
    - it must belong to the project (database rule);
    - the volunteer must be, or have been, an assignee of that task (`task_assignees` history);
    - any task status is accepted, because the work may predate a cancellation.
  - **Account and volunteer:** the account is active (signed in); the volunteer is linked to the account. Volunteer status is not checked beyond the assignment test.
- **Consequences:** volunteers can log hours only for work they were assigned to, including recent past work after an assignment ended.

### W3-3 Start time, end time, duration and timezone
- **Sources:**
  - API §7.9 W3 bullet 1 ("whether to keep the existing form's start time, end time and 'crosses midnight' fields")
  - DB §5.8.1 `start_time`, `end_time`, `crosses_midnight` nullable (W3)
  - DP W3 row ("duration only (drop start/end fields)")
  - API §4.1 (dates `YYYY-MM-DD`; durations whole minutes [A])
- **Gap:** keep or drop the time fields; which timezone defines the date.
- **Options:**
  - A. **Duration only.** The time columns stay NULL. The frontend's time inputs are removed or become a client-side calculator in Phase 12.
  - B. Optional start/end. If given, the server calculates the minutes (with crosses-midnight) and refuses a mismatch with `duration_minutes`.
- **Recommendation: A**, as DP recommends.
  - `activity_date` is the UK calendar date on which the work happened. There is no time-of-day and no timezone conversion. "Today" is the Europe/London date (as W2-11).
- **Consequences:**
  - Simpler and unambiguous across daylight-saving changes.
  - No time-overlap check is possible (see W3-6).
  - The Phase 12 frontend form changes.

### W3-4 Minimum and maximum duration
- **Sources:**
  - API §7.9 W3 ("1–1440 minutes per entry")
  - DB §5.8.1 (`> 0` [A]; "no maximum (W3)")
  - DP W3 row
- **Gap:** the maximum; a per-day limit.
- **Recommendation:**
  - 1–1,440 whole minutes per entry (`422` otherwise).
  - **[NEW]** The total of the volunteer's *live* entries (submitted, correction_requested, approved) on one date may not exceed 1,440 minutes (`422`, detail `daily_total_exceeded`).
  - No database CHECK is added: the DB deliberately leaves the maximum to W3.
- **Consequences:** no entry or day can claim more than 24 hours.

### W3-5 Backdating
- **Sources:**
  - API §7.9 W3 ("no future dates", "a backdating limit")
  - WF-09 ("Backdating limit … not enforced while W3 is pending")
  - DP W3 row ("backdating limit 90 days [R]")
- **Gap:** the limit; when it is checked.
- **Recommendation:**
  - `activity_date` must not be after today (UK).
  - It must not be more than **90 days** before today, checked on `POST /me/hours` and on `PATCH /me/hours/{id}` **only when the date changes**. A resubmission of an old entry is not refused just because time has passed.
  - The limit is an application constant. Changing it needs a new approval (S1, operational settings, is pending).
  - Older hours can't be self-submitted. Recording them would need a separate approved staff route; none is proposed.
- **Consequences:** prevents stale or speculative claims while keeping corrections workable.

### W3-6 Overlapping entries and duplicate prevention
- **Sources:**
  - API §7.9 W3 ("overlap check")
  - WF-09 (not enforced while pending)
  - WF-19 (Idempotency-Key)
  - DB §2 (no overlap constraint)
- **Gap:** without start/end times (W3-3 A), a true time overlap can't be detected.
- **Recommendation:**
  - **Daily cap** (W3-4) in place of an overlap check.
  - **[NEW] Exact-duplicate refusal:** a new or edited entry with the same volunteer, date, project, task, duration and description as another *live* entry returns `409 duplicate`.
  - **Repeat protection:** `Idempotency-Key` on `POST /me/hours`.
  - **Concurrency:** the volunteer's row is locked while the cap and the duplicate check run, so two simultaneous submissions can't both pass.
- **Consequences:**
  - Double submissions and day totals above 24 hours are stopped.
  - Genuinely separate sessions on one day (different description or duration) remain possible.

### W3-7 Manual duration versus start/end entry
- **Sources:**
  - API §7.9 [A] ("Manual hours"; `duration_minutes` integer)
  - W3-3
- **Recommendation:**
  - The volunteer states the minutes.
  - The server neither derives nor checks times (W3-3 A).
  - Any hours-and-minutes or start/end helper in the frontend (Phase 12) only fills `duration_minutes` in the browser; the server stores and validates minutes only.
- **Consequences:** one source of truth; no rounding rules needed.

### W3-8 Submission, withdrawal, editing and resubmission
- **Sources:**
  - API §7.3 (`POST /me/hours`, `PATCH /me/hours/{id}` "Only when corrections are requested", `POST /me/hours/{id}/withdraw`)
  - WF-09, WF-10
  - DB §5.8.2 (revisions)
- **Recommendation:**
  - **Submit:** creates the entry (`submitted`) and revision 1 (`submission`) in one transaction, applying W3-2 to W3-6.
  - **Edit:**
    - only when `correction_requested`;
    - all entry fields may change;
    - creates a `resubmission` revision and returns the entry to `submitted`;
    - re-validated (W3-5 date rule as stated).
  - **Withdraw:** only when `submitted`. It records no revision, sets `withdrawn` and keeps every row.
  - **All three** need `version` (REC). Edit and withdraw are refused with `409 invalid_transition` in any other status.
- **Consequences:** every submitted figure stays on record, revision by revision.

### W3-9 Volunteer access and visibility
- **Sources:**
  - API §7.3 (`GET /me/hours*` "Entry with the decision **reason** only")
  - Appendix B (hours entry and revisions: own; reason ✅; internal note ⛔)
  - Phase 7 SEC-1 pattern (no decider identity)
- **Recommendation:**
  - Volunteers see only their own entries (`404` for others).
  - Each entry includes its revisions and decisions with type, time and `reason`, never internal notes and never the decider's identity.
  - `GET /me/hours?status,from,to` adds `meta.totals` (submitted, approved minutes) for the volunteer.
  - Voids and staff corrections are shown with their reason (R9-4).
- **Consequences:** transparent to the volunteer; private notes stay private.

### W3-10 Monitoring Admin and Full Admin review and approval
- **Sources:**
  - API §7.9 table (queue with `context`, `meta.totals{submitted_minutes, approved_minutes, rejected_minutes}`; approve `internal_note?`; reject/request-correction `reason (1–1000)`)
  - Appendix A.4 (`hours.view`, `hours.decide`: Full Admin ✅, Monitoring Admin ✅ [A]; Technical Manager 🛡)
  - API §6.6 (decision context)
  - R13 (Phase 5: Monitoring Admin contact in context)
  - R17 (Phase 7)
- **Approved rule:** who decides; G1; reasons.
- **Gaps:** concurrency; what the queue shows.
- **Recommendation:**
  - **Who:** both roles decide by role.
  - **G1** is checked: `403 self_decision_forbidden`, audited as refused.
  - **Decisions:**
    - each requires `version`; concurrent decisions get `409 stale_version`;
    - each is recorded on the current revision;
    - `internal_note` (≤ 5,000) follows R17: Full Admin by role, Monitoring Admin only by grant, otherwise `403 field_not_permitted`.
  - **Queue and detail:**
    - `GET /hours` defaults to `submitted`, oldest first;
    - each entry carries the decision context: volunteer basic fields plus the contact fields the decider may read there, project, task, and "assigned on the activity date";
    - `meta.totals` follow the filters.
  - **Detail:** shows every revision and decision. Reading notes is audited as `note.viewed` (R17-4 pattern).
- **Consequences:** consistent with task report decisions in Phase 7.

### W3-11 Relationship between approved hours and task reports
- **Sources:**
  - API §7.8 and §7.9 (separate resources)
  - W4-5, W4-6 (Phase 7: reports never affect hours or tasks)
  - DB §5.8.1 (`task_id` optional, belongs to the project)
- **Recommendation:**
  - Hours entries and task reports are independent.
  - An hours entry may name a task (W3-2), but approving, rejecting or correcting hours never changes a report, a task's status or its progress (AC-5 pending), and vice versa.
  - Staff may see both side by side in Phase 12; no server link is created.
- **Consequences:** no hidden coupling; each has its own decision trail.

### W3-12 Can task report `reported_minutes` create hours entries?
- **Sources:**
  - W4-5 (approved: "never summed, never used in hours, periods, certificates or dashboards")
  - API §7.9 [A] (manual hours only)
  - DP W4 row ("Counted → conflicts with manual hours rule [A]")
- **Approved rule:** already settled by W4-5 and the manual-hours rule.
- **Recommendation:** **No.**
  - The server never converts, copies, pre-fills, suggests or totals reported minutes as hours.
  - A volunteer who wants the time counted submits a manual hours entry, which goes through approval.
  - Any frontend convenience that copies the number into the hours form would be a Phase 12 question and needs its own approval.
- **Consequences:** a single, approvable source for counted time.

### W3-13 Audit, history and correction rules
- **Sources:**
  - Appendix A.1/A.4 audit events (`hours.submitted`, `.resubmitted`, `.withdrawn`, `.approved`, `.rejected`, `.correction_requested`, `.corrected`, `.voided`)
  - WF-10 History
  - DB §5.8.2–5.8.4
  - API §11
- **Recommendation:**
  - Every submission, resubmission and staff correction is an immutable revision. Every decision, including void, is an immutable decision row tied to a revision. Notes sit in `hours_decision_notes`.
  - Audit details hold the entry id, revision number, decision, `duration_minutes` (and the before/after minutes for corrections), and `internal_note: true/false`.
  - Audit details never hold the description, location, reasons or note text.
  - Refusals are audited as `denied`: G1, `field_not_permitted`, R9 guards.
  - Nothing is ever deleted.
- **Consequences:** a complete, privacy-safe trail; certificate snapshots (Phase 10) can cite exact revisions and decisions.

---

## R9 — Approved-hours corrections

> **Scope note.** As written, R9 asks only whether Monitoring Admin may change approved hours
> (API §17: recommended "No"). Full Admin's ability is part of W3 (API §7.9, Appendix A
> "IFC (W3)"). Both are proposed together here because the owner asked for one rule set.

### R9-1 Who can correct approved hour entries
- **Sources:**
  - API §7.9 ("Granted to no role until W3 (Full Admin) and R9 (Monitoring Admin)")
  - Appendix A.4 (`hours.approved.correct`: Full Admin IFC (W3), Monitoring Admin IFC (R9), Technical Manager ⛔)
  - API §17 R9 ("No")
  - DP R9 row
- **Approved rule:** nobody, for now. The Technical Manager never (⛔).
- **Options:**

  | Option | Full Admin | Monitoring Admin | Consequence |
  |---|---|---|---|
  | A | By role (bundle) | No | Every Full Admin can change approved hours |
  | **B (recommended)** | **Only by explicit grant** | **Only by explicit grant** | Rare, sensitive changes limited to named people; each grant audited with a reason and an optional expiry |
  | C | By role | By role | Contradicts DP R9 "No" |

- **Recommendation: B.**
  - `hours.approved.correct` stays out of every bundle and is granted per person by a Technical Manager (`POST /users/{id}/grants`, `permission.granted`) to a Full Admin or Monitoring Admin.
  - The Technical Manager can never hold it (G5).
- **Consequences:**
  - Changing counted hours needs a deliberate authorisation.
  - EHF must name at least one person, plus a different approver (R9-5).

### R9-2 Who can void approved entries
- **Sources:** as R9-1 (`hours.approved.void`).
- **Recommendation:** same model as R9-1 (explicit grant). The void permission may be granted independently of the correct permission.
- **Consequences:** EHF can separate the two powers if it wishes.

### R9-3 Whether explicit permission is required
- **Recommendation:**
  - Yes (Option B). Each grant is per person, with a reason and preferably an expiry.
  - Revocation takes effect on the next request (Phase 4 engine).
  - DP's R9 "No" is read as "**not by role**".
- **Alternative:** if EHF prefers DP's literal "No" (Monitoring Admin never, even by grant), the service would refuse the code for Monitoring Admin holders. That is a stricter, new guard.
- **Consequences:** matches the explicit-authorisation approach already approved for R17.

### R9-4 Reasons and evidence
- **Sources:**
  - API §7.9 (`/correct`: "Changed fields, `reason`"; `/void`: `reason`)
  - DB §5.8.2 CHECK (staff_correction needs a reason)
  - DB §5.8.3 CHECK (void needs a reason)
  - DB §5.2.9 `files.purpose` (no hours purpose)
- **Gap:** evidence.
- **Recommendation:**
  - `reason` required, 1–1,000 characters, **shown to the volunteer** on the entry.
  - An optional `internal_note` follows R17.
  - No file evidence: there is no approved storage purpose for it, and adding one changes the schema. Staff may cite a document reference in the reason or note.
- **Consequences:** the volunteer always learns why their counted hours changed.

### R9-5 Whether corrections require a second approval
- **Sources:**
  - DB §5.8.4 ("a `staff_correction` revision is **not approved until an `approve` decision is recorded on that revision** by a person other than the volunteer")
  - WF-10 Steps
  - G1
- **Approved rule (DB/WF [R]):** a new approve decision is needed, by someone other than the volunteer.
- **Gap:** may the corrector approve their own correction?
- **Recommendation:**
  - **Corrections:**
    - `POST /hours/{id}/correct` creates a `staff_correction` revision and returns the entry to `submitted`;
    - it then needs a normal approve decision (`hours.decide`) by a person who is neither the volunteer (G1) nor the corrector (**[NEW] four-eyes rule**, `403 self_decision_forbidden`, audited).
    - The approver may also reject it or request a correction. The volunteer then sees the reason, and the entry follows the normal lifecycle.
  - **Voids:** take effect immediately (`approved → voided`, final), without a second approval, because they only remove credit. They are shown to the volunteer with the reason.
- **Alternative:** four-eyes for voids too, using a pending state that doesn't exist in the approved status list (would need a new value).
- **Consequences:**
  - No single person can raise or change counted hours.
  - Voids are quick, visible and audited.

### R9-6 How the original approved entry is preserved
- **Sources:**
  - DB §5.8.2 (revisions, UNIQUE per number)
  - DB §5.8.3 (decisions tied to revisions)
  - DB §5.10.3 (`certificate_hours` cites the exact revision and approve decision)
  - WF-10 History
- **Recommendation:**
  - Nothing is updated in place.
  - A correction adds revision n+1 (`staff_correction`, with the corrector, reason and all fields). The earlier revisions, including the one that was approved, keep their own approve decisions.
  - A void adds a `void` decision on the current revision.
  - The entry's `current_revision_no` and `status` are the only fields that move.
- **Consequences:** any past figure can be reconstructed exactly; certificate snapshots stay valid.

### R9-7 How corrected and voided hours affect totals and reports
- **Sources:**
  - API §7.9 ("Only approved minutes count towards certificates [A]"; `meta.totals`; `/correct` and `/void` "`409 locked_by_certificate` (W7)")
  - DB §5.8.4
  - Completed periods never overwritten (MI §11 [A]); `409 period_completed` (API §4.3)
- **Recommendation:**
  - **Counted minutes** = `duration_minutes` of the current revision of entries whose status is `approved`.
  - **Not counted:** a pending staff correction (status `submitted`), a voided entry, rejected and withdrawn entries.
  - **Guards** (checked before any change):
    - an issued certificate covers the entry → `409 locked_by_certificate`;
    - the date falls inside a completed volunteering period of the volunteer → `409 period_completed`.

    Both tables exist and are empty until Phase 10, so the guards are inert but ready.
  - Totals in `GET /hours` and `GET /me/hours`, and later reports and certificates, use this single rule.
- **Consequences:**
  - While a correction awaits approval, the volunteer's counted total drops by that entry (DB §5.8.4: "not counted").
  - Issued certificates and completed periods can never be silently contradicted.

### R9-8 Audit and history requirements
- **Sources:** Appendix A.4 (`hours.corrected`, `hours.voided`); WF-10 Audit; API §11 ("approval decisions" [A]); DB §5.8.
- **Recommendation:**

  | Event | Details |
  |---|---|
  | `hours.corrected` | entry id; new revision number; minutes before → after; changed field names; `internal_note` true/false |
  | `hours.approved` (of the correction) | entry id; revision number; `staff_correction: true` |
  | `hours.voided` | entry id; revision number; minutes removed |
  | Refusals (`denied`) | no permission; G1 or four-eyes; certificate or period lock |

  - Never in audit details: reason text, note text, description, location.
  - Reference data changes needed:
    - activate `hours.voided`, `hours_revision_kind.staff_correction` and `hours_decision.void` (catalogue `active = 1`);
    - activate `hours.withdrawn` (W3-1).

    No bundle change under Option B.
- **Consequences:** every change to counted time is attributable to named people with reasons.

---

## Implementation (Phase 8)

Implemented on branch `phase-8-hours`; see CHANGELOG.md.

- **Pending staff changes.** No schema change: the approved tables already hold everything needed.
  - **Correction:** `POST /hours/{id}/correct` adds a `staff_correction` revision. The entry stays
    `approved`, and its fields keep the counted (approved) values until a second person approves.
  - **Void:** `POST /hours/{id}/void` records a `void` decision on the counted revision. The entry
    stays `approved` and counted until confirmed.
  - **Second person:** decides with the normal decision endpoints.
    - `POST /hours/{id}/approve` applies the pending correction, or confirms the void with a second
      `void` decision; the status becomes `voided`.
    - `POST /hours/{id}/reject` (reason required) declines the pending change; the entry stays
      approved as before.
    - Request-correction is not available on a pending staff change.
  - **Four-eyes:** the second person may be neither the initiator nor the volunteer
    (`403 self_decision_forbidden`, audited).
  - Only one pending change at a time (`409 invalid_transition`).
- **Grant guard.** A grant of `hours.approved.correct` or `hours.approved.void`:
  - needs `expires_at` within 90 days, otherwise `422 validation_failed`;
  - may go only to an active Full Admin or Monitoring Admin, otherwise `422 validation_failed`;
  - Technical Managers remain refused by G5.
- **Migration S04** (reference data only) activates `hours.withdrawn`, `hours.voided`,
  `hours_revision_kind.staff_correction` and `hours_decision.void`.

## Implementation impact once approved (for information)

- **One reference-data migration:** activate four status-catalogue values (W3-1, R9-8). No schema change; no bundle change under R9 Option B.
- **15 endpoints:**
  - `/me/hours` (list, detail, submit, edit, withdraw);
  - `/hours` (queue, detail, approve, reject, request-correction, correct, void).

  The list and detail endpoints count separately where the API pairs them.
- **Contract:** OpenAPI 0.8.0.
- **Constants:** 1,440 minutes per entry and per day; 90 days of backdating (changes need approval).
- **No frontend change in Phase 8.** Phase 12 removes or adapts the start/end inputs (W3-3).

**Approval form:**
- Approve all as recommended ☐, or item by item:
  - W3-1 ☐ · W3-2 ☐ · W3-3 ☐ (A duration only / B optional start-end) · W3-4 ☐ (incl. [NEW] daily cap ☐) · W3-5 ☐ (90 days)
  - W3-6 ☐ (incl. [NEW] duplicate refusal ☐) · W3-7 ☐ · W3-8 ☐ · W3-9 ☐ · W3-10 ☐ · W3-11 ☐ · W3-12 ☐ · W3-13 ☐
  - R9-1 / R9-2 ☐ (A Full Admin by role / **B explicit grant** / C both roles by role) · R9-3 ☐ (grant allowed for Monitoring Admin / Monitoring Admin never)
  - R9-4 ☐ · R9-5 ☐ (incl. [NEW] four-eyes for corrections ☐; voids immediate / four-eyes) · R9-6 ☐ · R9-7 ☐ · R9-8 ☐
