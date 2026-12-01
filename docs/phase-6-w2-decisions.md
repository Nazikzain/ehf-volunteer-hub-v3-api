# Phase 6: W2 decisions (approved)

**Status: approved by the project owner on 2026-12-01** — W2-1 to W2-20 as recommended, with W2-8
confirmed as "active projects only" and the [NEW] rule in W2-18 approved. See the approval record
below. No approved specification (API V1.3.1, Database V1.4, Workflow V1.4) is changed by this
document; where a source differs (W2-8), the approved API wording is followed and the difference
is recorded here only.

## Approval record (2026-12-01)

| Item | Decision | Rationale recorded with the approval |
|---|---|---|
| W2-1 – W2-7 | Approved as recommended | Statuses already seeded; final states keep history meaningful; blocking keeps every change explicit |
| W2-8 | **Active projects only** for volunteer assignment (API §7.6). Planned projects may have tasks prepared; volunteers are assigned once the project is active | The approved API governs; WF-06 "planned or active" is not applied and is left for an editorial correction at its next revision |
| W2-9 – W2-17 | Approved as recommended | — |
| W2-18 | Existing permission matrix approved, **plus**: a user cannot assign the volunteer record linked to their own account (assignments and task assignment) | Extends the approved REC separation-of-duties rule (WF-03) |
| W2-19, W2-20 | Approved as recommended | — |
| General | **Blocking rules are preferred over cascades.** Nothing automatically cancels, ends, reassigns or modifies related records | The alternatives offered in W2-3 (cascade) and W2-10 (auto-unassign) are **not** adopted |

Still pending and not affected: AC-5 (automatic task status changes), R14, R10, W3, W4, W9, A11.

**Sources** (folder `EHF_V3_Architecture_V1.4_Final`):

| Short name | Document |
|---|---|
| API | Backend API Architecture V1.3.1 (approved) |
| DB | MySQL Database Architecture V1.4 |
| WF | Workflow & Business Rules V1.4 |
| DP | Final Architecture Decision Package |

The sections below keep the analysis as it was presented for approval; "Recommendation" now
means "approved rule" unless the approval record says otherwise.

**Labels**, as in the sources: **[A]** approved; **[R]** recommended, not approved; **[IFC]**
interim fail-closed rule; **[NEW]** not in any source, proposed here for the first time.

**Already decided and not reopened here:**
- W1 (approved in Phase 5): volunteers are eligible for assignments when `accepted` or `active`.
- REC (approved): every PATCH and action request sends `version` (`409 stale_version`).
- The permission codes and role bundles of API §6.4–6.5 and Appendix A [A].
- G9 [A]: volunteers never create, assign, reassign or manage projects, assignments or tasks.

**Related items that stay pending** and are not decided by W2:
- AC-5: automatic task status changes.
- R14: Monitoring Admin browsing.
- R10: operational audit view.
- W3: hours.
- W4 and W9: task reports.
- A11: notifications and email.

---

## Summary of the decisions (all approved)

| ID | Topic | Recommendation in one line |
|---|---|---|
| W2-1 | Project status values | Approve `planned, active, on_hold, completed, cancelled` |
| W2-2 | Project transitions | Approve WF §3.4. `completed` and `cancelled` are final. A reason is required for on hold, complete and cancel |
| W2-3 | Completing or cancelling a project that still has work | Block both while any assignment is active or any task is open (`409`) |
| W2-4 | What each project status allows | Matrix below: on hold blocks new work but lets work in hand continue; final projects are read-only |
| W2-5 | Project staff and `project_role` | Staff = an active account holding `full_admin` or `monitoring_admin`. `project_role` is optional free text (≤ 40) and grants nothing |
| W2-6 | Project validation | Name unique ignoring case; date order; text length limits |
| W2-7 | Assignment statuses and transitions | Approve `active → ended` (final). Re-assigning means a new assignment |
| W2-8 | Project status needed to assign a volunteer | `active` only, as written in API §7.6 (**confirmed by the owner**) |
| W2-9 | Assignment dates and edits | Dates inside the project's dates; ended assignments are read-only; no automatic ending |
| W2-10 | Ending an assignment while the volunteer holds open tasks | Block (`409`) until those tasks are reassigned or closed |
| W2-11 | Task status values and "overdue" | Approve the five values. Overdue = due date before today (UK date) and status not submitted, completed or cancelled |
| W2-12 | Task transitions (manual while AC-5 is pending) | Transition table below; `completed` and `cancelled` are final; Full Admin only |
| W2-13 | Volunteer progress updates | Current assignee only, on an open task; changes `progress_percent` only |
| W2-14 | Task creation and editing | Project planned or active; `project_id` cannot change; final tasks are read-only |
| W2-15 | Assignees per task | One active assignee per task (task may be unassigned) |
| W2-16 | Reassignment | Ends the old assignee row and starts a new one; status and progress unchanged; history and reports kept |
| W2-17 | Unassigning without a replacement | Not available (the API has no endpoint); no API change proposed |
| W2-18 | Who may do what | Confirm Appendix A as is; **[NEW]** a staff member may not assign the volunteer record linked to their own account |
| W2-19 | Effect of volunteer status changes | No automatic change to assignments or tasks; ineligible volunteers cannot receive new ones |
| W2-20 | Audit and history | Appendix A events; field names only; every task change in `task_events`; the volunteer sees their own task's history without staff identities |

---

## 1. Project statuses and transitions

### W2-1 — Project status values
- **Sources:**
  - WF §3.4 (Project row) [R]
  - DB §5.1.1 seeded-values table: `project` = planned, active, on_hold, completed, cancelled (recommended)
  - DB §5.2.4 `projects.status` defaults to `planned`
- **Current rule:** the values are seeded in the status catalogue with basis `recommended`. Their names are not approved (W2).
- **Unresolved:** whether these five values are final.
- **Recommendation:** approve them as they are.
  - **Consequences:** no migration is needed; the values are already seeded. Labels can be renamed later as catalogue data.

### W2-2 — Project transitions
- **Sources:**
  - WF §3.4: "planned→active; active↔on_hold; active/on_hold→completed; any non-final→cancelled — all via `POST /projects/{id}/status-changes`" [R]
  - API §7.5: request `to_status`, `reason?`
  - Appendix A.3: `projects.status.change`, audit `project.status_changed`
- **Current rule:** the transition list above is recommended only. API §7.5 makes `reason` optional.
- **Unresolved:**
  - (a) Whether the list is approved.
  - (b) Whether `completed` or `cancelled` can be reopened.
  - (c) Whether `planned → completed` is allowed.
  - (d) When a reason is required.
- **Recommendation:**

  | From | Allowed to | Reason |
  |---|---|---|
  | planned | active, cancelled | Required for cancelled |
  | active | on_hold, completed, cancelled | Required for each |
  | on_hold | active, completed, cancelled | Optional for active; required otherwise |
  | completed, cancelled | — (final) | — |

  - No `planned → completed`; a project that never started is cancelled.
  - No reopening.
  - Anything else returns `409 invalid_transition`.
- **Consequences:**
  - A project closed by mistake cannot be reopened; a new project is needed (its name must differ, see W2-6).
  - Requiring reasons is stricter than the optional `reason?` but does not change the API: the field and its error code already exist.

### W2-3 — Completing or cancelling a project that still has work
- **Sources:**
  - WF-05 Exceptions: "Cancelling a project with active assignments — W2, interim blocked [IFC]"
  - WF §7 W2 row: "cancellation blocked [IFC]"
  - DP W2 row: "block cancellation while assignments are active"
- **Current rule:** cancelling while assignments are active is blocked (interim). Nothing is documented for completing a project, or for open tasks.
- **Unresolved:**
  - (a) Confirm the block on cancellation.
  - (b) Whether the same applies to completion.
  - (c) What happens to open tasks (`not_started`, `in_progress`, `submitted`).
- **Recommendation:** block both `completed` and `cancelled` while the project has any active assignment or any open task.
  - Error: `409 invalid_transition`, with details giving the counts (no volunteer data).
  - Full Admin first ends the assignments and completes or cancels the tasks.
- **Alternative:** the project change cascades (ends assignments and cancels open tasks automatically, each recorded).
- **Consequences:**
  - With the block, every change is explicit and visible in history, and nothing happens behind the user's back. This matches the manual task model while AC-5 is pending.
  - The cost is more clicks to close a large project.
  - The cascade is faster but adds automatic side effects that no source documents.

### W2-4 — What each project status allows
- **Sources:**
  - WF-06 Preconditions: "project planned or active [R]"
  - API §7.6: `POST /assignments` validation "project active"
  - API §7.5 and §7.7 say nothing about other operations
- **Current rule:** none, except for assignments (see W2-8).
- **Unresolved:** which operations each status allows.
- **Recommendation:**

  | Operation | planned | active | on_hold | completed / cancelled |
  |---|---|---|---|---|
  | Edit project fields, activities, staff | ✅ | ✅ | ✅ | ⛔ read-only |
  | New assignment | ⛔ (W2-8) | ✅ | ⛔ | ⛔ |
  | Edit or end an existing assignment | — | ✅ | ✅ | ⛔ (none are active) |
  | New task, edit task | ✅ | ✅ | ⛔ new / ✅ edit | ⛔ |
  | Assign or reassign a task | ⛔ (no active assignment possible) | ✅ | ⛔ | ⛔ |
  | Task status changes | ✅ | ✅ | ✅ | ⛔ (none are open) |
  | Volunteer progress (own task) | ✅ | ✅ | ✅ | ⛔ |

- **Consequences:**
  - "On hold" pauses new work but does not stop work already in hand.
  - Task reports (Phase 7) and hours (Phase 8) on an on-hold project are decided in their own phases. This document does not decide them.

### W2-5 — Project staff and `project_role`
- **Sources:**
  - API §7.5: `POST /projects/{id}/staff`, request `user_id`, `project_role` (W2); validation "Must be a staff account"
  - DB §5.5 `project_staff.project_role VARCHAR(40) NULL (W2)`; one active row per person per project
- **Current rule:** "staff account" is not defined. `project_role` values are W2.
- **Unresolved:**
  - (a) Which accounts count as staff.
  - (b) Whether `project_role` is a fixed list.
  - (c) Whether it grants anything.
- **Recommendation:**
  - (a) An **active** account holding `full_admin` or `monitoring_admin`. Volunteers, Technical Managers, owners without a role, and invited, suspended or deactivated accounts are refused with `422 validation_failed`.
  - (b) Optional free text, 1–40 characters (for example "Lead", "Coordinator"); no fixed list.
  - (c) Informational only. It grants no permission, because project-scoped access is kept in the model but not applied (API §6.6).
  - The same person cannot be added twice while active (`409 duplicate`, enforced by the database).
  - Staff can be added or removed while the project is not final.
- **Consequences:** no reference data is needed. A fixed list can be introduced later as catalogue data.

### W2-6 — Project validation
- **Sources:**
  - API §7.5: `name (1–150, unique)`, `description?`, `objectives?`, `start_date`, `end_date?`, `end_date ≥ start_date`
  - WF-05 Validation: unique name `409 duplicate`; date order; activity name unique per project
  - DB §5.2.4 and §5.5 (`UNIQUE (project_id, name)` for activities)
- **Current rule:** as listed above. The maximum lengths of the text fields are not stated.
- **Unresolved:**
  - Whether name uniqueness ignores case.
  - Maximum lengths for `description` and `objectives`.
  - Whether `start_date` may be in the past.
- **Recommendation:**
  - Uniqueness ignores case and surrounding spaces. The database collation already compares case-insensitively; names are trimmed.
  - `description` and `objectives` up to 5,000 characters each.
  - `start_date` may be in the past (recording existing projects).
  - `end_date` may be empty, and must be on or after `start_date`.
  - Activity name 1–120 characters, unique per project ignoring case. Activities are deactivated, never deleted [A, API §7.5].
- **Consequences:** a cancelled project keeps its name, so a replacement project needs a different name (for example "… 2027").

---

## 2. Assignments

### W2-7 — Assignment statuses and transitions
- **Sources:**
  - WF §3.4: "Assignment | active, ended | create `POST /assignments`; end `POST /assignments/{id}/end`" [R]
  - DB §5.5 `volunteer_assignments` (one active assignment per volunteer and project, enforced by the database)
  - DB §5.1.1: `assignment` = active, ended (recommended)
- **Current rule:** recommended only.
- **Unresolved:** approval of the values; whether an ended assignment can be reactivated.
- **Recommendation:**
  - Approve `active → ended`; `ended` is final.
  - To bring a volunteer back, create a new assignment. The old row stays as history.
  - `POST /assignments/{id}/end` requires `end_date` and takes an optional `reason`. Ending an ended assignment returns `409 invalid_transition`.
- **Consequences:** history shows each separate period of work on a project.

### W2-8 — Project status needed to assign a volunteer
- **Sources:**
  - API §7.6, `POST /assignments` validation: "Volunteer eligible (W1); **project active**; `409 duplicate`"
  - WF-06 Preconditions: "Volunteer accepted or active [R] (W1); **project planned or active** [R]"
- **Current rule:** the two documents differ. The approved API says active; the workflow recommendation says planned or active.
- **Unresolved:** which rule applies.
- **Recommendation:** **active only**, as written in the approved API.
  - Planned projects get staff, activities and tasks, but volunteers are assigned once the project starts.
  - The workflow wording would be corrected editorially at its next revision. This document does not change it.
- **Alternative:** planned or active. This would need the owner to confirm that the API's "project active" is read as "not final and not on hold".
- **Consequences:** volunteers cannot be lined up on a planned project; Full Admin activates the project first.

### W2-9 — Assignment dates and edits
- **Sources:**
  - API §7.6: `role (≤100)`, `start_date`, `end_date?`; `PATCH` takes `role?`, `end_date?`
  - DB §5.5: `CHECK (end_date IS NULL OR end_date >= start_date)`
  - WF-06 Exceptions: "Ending an assignment never changes recorded hours; assignments do not end automatically at `end_date` [R]"
- **Current rule:** date order only. The "no automatic ending" rule is recommended.
- **Unresolved:**
  - Whether assignment dates must fall inside the project's dates.
  - Whether ended assignments can be edited.
  - What `end_date` may be when ending.
- **Recommendation:**
  - `role` is required, 1–100 characters.
  - `start_date` is required and not before the project's `start_date`.
  - `end_date` is optional, on or after `start_date`, and not after the project's `end_date` when the project has one.
  - `PATCH` changes only `role` and `end_date`, and only while the assignment is active.
  - When ending, `end_date` is required, on or after `start_date`, and not in the future.
  - Approve "no automatic ending at `end_date`": the date is used only for the "assigned on the activity date" checks in Phase 8.
- **Consequences:**
  - Assignments stay consistent with the project period.
  - A planned future finish is recorded with `PATCH end_date`, and the assignment is ended explicitly on the day.

### W2-10 — Ending an assignment while the volunteer holds open tasks
- **Sources:**
  - API §7.7: a task's assignee "must be actively assigned to the project" [A]
  - WF-07 Preconditions: the same
  - Nothing in the sources covers what happens to existing tasks when the assignment ends.
- **Current rule:** none.
- **Unresolved:** what happens to tasks whose assignee loses the project assignment.
- **Recommendation:** block ending (`409 invalid_transition`, details give the number of open tasks) while the volunteer is the active assignee of any open task in that project. Full Admin first reassigns or closes those tasks.
- **Alternative:** ending automatically unassigns those tasks, recorded as task events.
- **Consequences:**
  - No task is ever left with an assignee who is no longer on the project, and nothing changes silently.
  - The alternative would need W2-17 (tasks without an assignee after having one) and adds an automatic side effect.

---

## 3. Tasks

### W2-11 — Task status values and "overdue"
- **Sources:**
  - WF §3.4: "not_started, in_progress, submitted, completed, cancelled; overdue calculated" [R]
  - DB §5.6.1: default `not_started`; "Overdue is calculated"
  - API §7.7: `is_overdue`, filter `overdue`
- **Current rule:** recommended values. "Overdue" is not defined.
- **Unresolved:** approval of the values; the overdue rule and which day counts as "today".
- **Recommendation:**
  - Approve the five values.
  - `is_overdue` is true when `due_date` is before today **in Europe/London**, and the status is `not_started` or `in_progress`.
  - A `submitted` task is not overdue, because the volunteer has done their part. Completed and cancelled tasks are never overdue.
- **Consequences:**
  - Overdue is never stored, so it is always current.
  - The UK calendar date avoids tasks turning overdue at 00:00 UTC, which is 01:00 in British Summer Time.

### W2-12 — Task transitions (manual while AC-5 is pending)
- **Sources:**
  - WF §3.4 Task row: "Interim [IFC] (AC-5): every task status change is made by Full Admin via `POST /tasks/{id}/status-changes`". The automatic changes are proposed [R], pending AC-5.
  - API §7.7: `to_status`, `reason?`
  - DP AC-5 row
- **Current rule:** all task status changes are manual, by Full Admin. The allowed transitions are not listed anywhere.
- **Unresolved:** the transition table; whether tasks can be reopened; when a reason is required.
- **Recommendation:**

  | From | Allowed to |
  |---|---|
  | not_started | in_progress, cancelled |
  | in_progress | submitted, completed, cancelled |
  | submitted | in_progress (corrections), completed, cancelled |
  | completed, cancelled | — (final) |

  - A reason is required for `cancelled` and for `submitted → in_progress`; otherwise it is optional.
  - `completed` sets `completed_at`.
  - No reopening; a follow-up task is created instead.
  - `not_started → completed` is not allowed: Full Admin marks the task in progress first, so history shows that work happened.
  - AC-5 stays pending. If it is approved later, the automatic changes it describes would use the same table.
- **Consequences:**
  - Task history stays meaningful.
  - A task closed by mistake cannot be reopened, only replaced.

### W2-13 — Volunteer progress updates
- **Sources:**
  - API §7.3 `POST /me/tasks/{id}/progress`: `progress_percent (0–100)`, `note? (≤1000)`, `409 invalid_transition (W2)`
  - WF §3.4: progress updates "change `progress_percent` only"
  - Appendix A.1: `self.tasks.progress`, G9, audit `task.progress_updated`
- **Current rule:** progress only; no status change while AC-5 is pending.
- **Unresolved:** who may update, and on which tasks.
- **Recommendation:**
  - Only the task's **current** assignee may update progress.
  - The task must be `not_started`, `in_progress` or `submitted`; completed or cancelled returns `409 invalid_transition`.
  - The project must not be completed or cancelled (W2-4).
  - The value may go down as well as up.
  - Each update writes a `progress` task event (with the note) and the audit event.
- **Consequences:** while AC-5 is pending, a volunteer's first progress update does not move the task to `in_progress`; Full Admin does that.

### W2-14 — Task creation and editing
- **Sources:**
  - API §7.7 `POST /tasks`: `project_id`, `title (1–200)`, `description?`, `instructions?`, `deliverables?`, `priority (high|medium|low)`, `start_date?`, `due_date?`, `assignee_volunteer_id?`
  - DB §5.6.1: date order check; `UNIQUE (id, project_id)` used by hours
- **Current rule:**
  - `priority` has no `?` in the API, so it is required.
  - Date order is enforced.
  - The text lengths of `description`, `instructions` and `deliverables` are not stated.
- **Unresolved:**
  - The project statuses that allow tasks.
  - Whether `project_id` can change.
  - Whether final tasks can be edited.
  - Text limits.
  - Whether a past `due_date` is allowed.
- **Recommendation:**
  - Tasks may be created in planned or active projects (W2-4).
  - `project_id` can never change after creation: hours and reports depend on it.
  - Completed and cancelled tasks are read-only.
  - `description`, `instructions` and `deliverables` up to 10,000 characters each.
  - `priority` is required.
  - `due_date` on or after `start_date`. A past `due_date` is allowed (the task then shows as overdue).
  - Task dates are not forced inside the project's dates.
  - `assignee_volunteer_id`, if given, follows W2-15 and W2-16.
- **Consequences:**
  - The task–project link that hours and reports depend on is stable.
  - Moving work to another project means cancelling the task and creating a new one.

---

## 4. One assignee per task, and reassignment

### W2-15 — Assignees per task
- **Sources:**
  - DB §5.6.2: "Several assignees allowed by the schema; one active per task is the interim application rule [IFC] (W2)"
  - WF-07 Steps: "one active assignee, interim [IFC], W2"
  - API §7.7: "One or several assignees (W2)"; the request fields are a single `assignee_volunteer_id` and `volunteer_id`
  - DP W2 row: "one assignee per task"
- **Current rule:** one active assignee (interim).
- **Unresolved:** final choice between one and several.
- **Recommendation:**
  - **One active assignee per task.** A task may also have none, for example when it is created without one.
  - The assignee must be `accepted` or `active` (W1) and actively assigned to the task's project [A].
  - A shared piece of work becomes one task per volunteer.
- **Consequences:**
  - Matches the single-volunteer request fields of the approved API, and keeps reports and accountability per person.
  - Several assignees remain possible later as an application change only; the database already supports them.

### W2-16 — Reassignment
- **Sources:**
  - API §7.7 `POST /tasks/{id}/assign`: "Assign or reassign", `volunteer_id`, `reason?`; "Assignee actively assigned"
  - WF-07 Exceptions: "Reassignment retains the earlier assignee's reports and hours" [R]
  - DB §5.6.2 `task_assignees` (assignee history; one active row per volunteer and task, enforced by the database)
- **Current rule:** the earlier assignee's reports and hours are kept [R]. Nothing else is stated.
- **Unresolved:**
  - What happens to the old assignee row, the task status and progress.
  - What the former assignee can still see.
  - Whether a reason is required.
  - What happens when the same volunteer is assigned again.
- **Recommendation:**
  - **One transaction:**
    - the current row gets `unassigned_at` and `unassigned_by` and the reason;
    - a new row becomes the active one;
    - `unassigned` and `assigned` task events are written;
    - one audit event `task.assigned` records the old and new volunteer ids.
  - **Reason:** required when replacing an assignee, optional for a first assignment.
  - **Status and progress:** unchanged. Full Admin changes them explicitly if needed (for example back to `in_progress`).
  - **Former assignee:**
    - the task leaves their `/me/tasks`, and they can no longer update progress or start reports on it;
    - their own submitted reports and hours stay visible to them through `/me/task-reports` and `/me/hours`;
    - what happens to an unsubmitted draft is decided in Phase 7 (W4/W9). Until then it cannot be submitted.
  - **Same volunteer again:** no change, no event.
  - **Final tasks** (completed or cancelled): `409 invalid_transition`.
- **Consequences:** nothing is deleted. Each volunteer's contribution stays attributable to them.

### W2-17 — Unassigning without a replacement
- **Sources:** API §7.7 has no unassign endpoint; only "assign or reassign".
- **Current rule:** no endpoint.
- **Unresolved:** whether one is needed.
- **Recommendation:** not in Phase 6; no API change proposed. A task loses its assignee only by reassignment.
  - If a volunteer leaves, Full Admin reassigns the task or cancels it, then ends the assignment (W2-10).
  - If unassigning turns out to be needed, it would be a separate API change request.
- **Consequences:** a little less flexible, but the approved API stays exactly as it is.

---

## 5. Who may do what

### W2-18 — Permissions (confirmation) and one new separation-of-duties proposal
- **Sources:**
  - API Appendix A.1 and A.3 [A]
  - WF-05 to WF-07 Actors/codes [A]
  - G9 [A]
  - WF-03 SoD [R], approved with REC and applied in Phase 5 to volunteer status changes
- **Current rule:** fixed by the approved API. W2 does not change it.

  | Action | Code | Volunteer | Full Admin | Monitoring Admin | Technical Manager | System Owner |
  |---|---|---|---|---|---|---|
  | Browse or view projects, assignments, tasks, task history | `projects.browse/view`, `assignments.browse`, `tasks.browse/view` | Own only, through `/me` | ✅ | ⛔ (R14 pending) | ⛔ | ⛔ (beyond own role) |
  | Create or edit projects, activities, staff | `projects.create/edit`, `project_activities.*`, `project_staff.*` | ⛔ | ✅ | ⛔ | 🛡 exception only | ⛔ |
  | Start (planned→active), hold, complete, cancel a project | `projects.status.change` | ⛔ | ✅ | ⛔ | 🛡 | ⛔ |
  | Create, edit or end assignments | `assignments.create/edit/end` | ⛔ (G9) | ✅ | ⛔ | 🛡 | ⛔ |
  | Create or edit tasks; assign or reassign | `tasks.create/edit/assign` | ⛔ (G9) | ✅ | ⛔ | 🛡 | ⛔ |
  | Start, submit, complete or cancel a task (status change) | `tasks.status.change` | ⛔ | ✅ | ⛔ | 🛡 | ⛔ |
  | Update progress on own task | `self.tasks.progress` | ✅ | ⛔ | ⛔ | ⛔ | ⛔ |

  - 🛡 means only through an authorised operational exception. While R19 is pending no code is exception-eligible, so in practice: none.
  - "Close" is not a separate action: closing means `completed` (or `cancelled`).
- **Unresolved:** only the [NEW] proposal below.
- **Recommendation:**
  - Confirm the table.
  - **[NEW]**, extending the approved REC rule: a user may not create an assignment for, or assign a task to, a volunteer record linked to their own account. The error is `403 forbidden`, audited as refused.
- **Consequences:**
  - The table needs no code beyond the existing role bundles.
  - The [NEW] rule closes a self-assignment route for staff who also have a volunteer record. Normally they cannot hold both roles (G10), but an account can still be linked to a record.

---

## 6. Required fields and validation (consolidated)

All rows apply W2-6, W2-9, W2-14 and W2-16. Every PATCH and action request also requires `version` (REC).

| Request | Required | Optional | Rules |
|---|---|---|---|
| `POST /projects` | `name` (1–150), `start_date` | `description` (≤ 5,000), `objectives` (≤ 5,000), `end_date` | Name unique ignoring case (`409 duplicate`); `end_date ≥ start_date` |
| `PATCH /projects/{id}` | `version` | the same fields | Not when the project is final |
| `POST /projects/{id}/status-changes` | `to_status`, `version` | `reason` (1–500) | W2-2, W2-3 |
| `POST /projects/{id}/activities` | `name` (1–120) | — | Unique per project ignoring case; project not final |
| `POST /projects/{id}/activities/{aid}/deactivate` | `version` | `reason` | Never deleted |
| `POST /projects/{id}/staff` | `user_id` | `project_role` (1–40) | W2-5 |
| `POST /assignments` | `volunteer_id`, `project_id`, `role` (1–100), `start_date` | `end_date` | Volunteer accepted or active (W1); project active (W2-8); no second active assignment (`409 duplicate`); W2-9; [NEW] W2-18 |
| `PATCH /assignments/{id}` | `version` | `role`, `end_date` | Active assignments only |
| `POST /assignments/{id}/end` | `end_date`, `version` | `reason` | W2-9, W2-10 |
| `POST /tasks` | `project_id`, `title` (1–200), `priority` | `description`, `instructions`, `deliverables` (≤ 10,000 each), `start_date`, `due_date`, `assignee_volunteer_id` | W2-14, W2-15 |
| `PATCH /tasks/{id}` | `version` | the same fields except `project_id` | Not when the task is final |
| `POST /tasks/{id}/assign` | `volunteer_id`, `version` | `reason` (required when replacing) | W2-15, W2-16 |
| `POST /tasks/{id}/status-changes` | `to_status`, `version` | `reason` | W2-12 |
| `POST /me/tasks/{id}/progress` | `progress_percent` (0–100) | `note` (≤ 1,000) | W2-13 |

---

## 7. Effects of status changes on related records

### W2-19 — Summary of effects, and volunteer status changes
- **Sources:**
  - WF-05 Exceptions (cancellation blocked)
  - WF-06 Exceptions (hours never changed; no automatic ending)
  - WF-07 Exceptions (reassignment keeps reports and hours)
  - W1 as approved in Phase 5 (ending a volunteer changes no account)
- **Current rule:** only the items in those sources.
- **Unresolved:** what happens to assignments and tasks when a volunteer ends or withdraws. Nothing else is undocumented once W2-3, W2-4 and W2-10 are decided.
- **Recommendation (no automatic side effects anywhere):**

  | Change | Effect on assignments | Effect on tasks | Reports and hours |
  |---|---|---|---|
  | Project → on_hold | None (stay active) | None; no new tasks or assignments (W2-4) | Unchanged |
  | Project → completed or cancelled | Must already be ended (W2-3) | Must already be final (W2-3) | Unchanged, kept |
  | Assignment ended | — | Must hold no open tasks (W2-10) | Unchanged (WF-06) |
  | Task reassigned | None | Assignee rows as W2-16 | Kept and attributed (WF-07) |
  | Task cancelled or completed | None | Final; assignee row kept as history | Kept |
  | Volunteer → inactive, ended or withdrawn (W1) | **None automatically**; existing ones stay visible to Full Admin, who ends them | None automatically; no new assignments or tasks for that volunteer | Kept |

- **Consequences:**
  - Every change is a deliberate, audited action by Full Admin.
  - Full Admin needs to see which assignments belong to volunteers who are no longer active. The assignment list will show the volunteer's status (a `basic` field) so these can be found.

---

## 8. Audit and history

### W2-20 — Audit events, history tables and who sees them
- **Sources:**
  - Appendix A.1 and A.3 audit column [A]:
    - `project.created`, `.updated`, `.status_changed`, `.activity_created`, `.activity_updated`, `.activity_deactivated`, `.staff_added`, `.staff_removed`
    - `assignment.created`, `.updated`, `.ended`
    - `task.created`, `.updated`, `.assigned`, `.status_changed`, `.progress_updated`
  - WF-05 to WF-07 History: audit; staff rows; assignment rows retained; `task_events`; assignee rows
  - DB §5.6.2 `task_events` with event types created, edited, assigned, unassigned, progress, status_changed (recommended)
  - Appendix B: a volunteer sees their own task's "history (no staff-only notes)"
  - R10: the operational audit view is held by no role
- **Current rule:**
  - The events above [A].
  - The history tables exist.
  - What goes in the details, and what the volunteer sees, is not stated.
- **Unresolved:**
  - The content of audit details and task events.
  - What the volunteer sees.
  - Where project and assignment history can be read, given that the operational audit view is blocked by R10.
- **Recommendation:**
  - **Audit details:**
    - field names only for edits (no values, as in Phase 5);
    - from and to status for status changes;
    - old and new volunteer ids for `task.assigned`;
    - the number of open items for refused closes.
    - All of these are operational events, except refusals at the route, which are recorded as before.
  - **`task_events`:**
    - a row for every task change, with actor, time, from and to status, `progress_percent`, and `note`;
    - for `edited`, the note lists the changed field names;
    - for `assigned` and `unassigned`, the reason.
  - **Volunteer view of `GET /me/tasks/{id}`:** shows that task's events (type, time, status, progress, their own notes). Staff identities are not shown ("EHF staff"), and reasons written by staff for reassignment or cancellation are hidden.
  - **Never deleted:** assignment rows, staff rows (`removed_at`), assignee rows and activity rows.
  - **Project and assignment status history:** recorded in the audit log only. It cannot be viewed until R10 is decided. No new endpoint is proposed: the approved API has none.
- **Consequences:**
  - The approved events are complete and value-free.
  - The volunteer sees their own task history safely.
  - Project status history becomes visible once R10 is decided.

---

## Implementation (Phase 6)

Implemented on branch `phase-6-projects-tasks`; see CHANGELOG.md. No migration was needed: every
value, table and permission code already existed (Phases 3 and 5).

Implementation choices inside the approved rules (existing API §4.3 codes only):

| Situation | Response |
|---|---|
| A referenced volunteer, project or user in the body does not exist | `422 validation_failed` (detail `not_found`) |
| Volunteer not accepted or active; assignee not actively assigned to the project | `409 not_eligible` |
| Wrong project or task status for the operation; closing with open work (W2-3, W2-10) | `409 invalid_transition` (details give counts, never names) |
| Own linked volunteer record (W2-18) | `403 forbidden`, audited as refused |
| `project_id` sent on `PATCH /tasks/{id}` | `422 field_not_editable` |

Reasons for project status changes and activity deactivation have no table column, so they are
kept in the audit record. Task events record a reassignment as "Unassigned V-…" / "Assigned to V-…"
plus the reason; volunteers never see these staff notes (W2-20).

## What approval enables

- **Approving W2-1 to W2-20** lets Phase 6 implement API §7.5–7.7 and `GET /me/projects`, `/me/assignments`, `/me/tasks`, `/me/tasks/{id}` and `POST /me/tasks/{id}/progress`.
- **No schema migration is expected.** Every value is already in the status catalogue, and every table and constraint already exists.
- **The OpenAPI contract** would gain these endpoints in version 0.6.0. W2-8 (if approved as recommended) and the other clarifications would be recorded there, without changing the approved API text.

**Approval form (completed 2026-12-01: all approved; W2-8 active only; W2-10 block; W2-3 block):**
- Approve all as recommended ☐, or item by item:
  - W2-1 ☐ · W2-2 ☐ · W2-3 ☐ · W2-4 ☐ · W2-5 ☐ · W2-6 ☐ · W2-7 ☐ · W2-8 ☐ (active only / planned or active) · W2-9 ☐ · W2-10 ☐ (block / auto-unassign)
  - W2-11 ☐ · W2-12 ☐ · W2-13 ☐ · W2-14 ☐ · W2-15 ☐ · W2-16 ☐ · W2-17 ☐ · W2-18 ☐ (incl. [NEW] rule ☐) · W2-19 ☐ · W2-20 ☐
- W2-3: block ☐ / cascade ☐
