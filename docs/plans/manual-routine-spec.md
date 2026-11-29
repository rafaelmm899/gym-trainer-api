# Manual routine builder and editor (no AI)

> Derived from the Notion user story "Rutinas: CRUD manual sin IA (crear, editar
> días y ejercicios, archivar)" (Feature: Rutinas · Should · Repo: Ambos ·
> Order 970). Base contracts: `docs/plans/create-routine-spec.md` and
> `docs/plans/generate-first-cycle-spec.md` (the AI creation flow this sits
> beside), `docs/plans/keep-cycle-exercises-spec.md` (cycle N+1 clones the
> outgoing cycle), `docs/plans/exercise-catalog-dataset-spec.md` (the catalogue
> the user picks from), `docs/product-context.md`, `CLAUDE.md` "The pipeline".
> UI reference (SPA, separate repo): the Claude design canvas "Rutinas: edición
> manual v1" (https://claude.ai/artifact/AymZc5v91474rGUZnJTLeG): new-routine
> form, day editor, catalogue picker, prescription sheet.

## 1. Context

**Kind:** Brownfield Feature

**Stack:** PHP 8.5 · Laravel 13 · PostgreSQL 17 (runtime) / SQLite `:memory:`
(tests) · Pest 4 · `spatie/laravel-data` (DTOs) · Pint · Larastan level 6.
Everything runs in Docker.

**Problem statement:** Today a routine is born only from the AI planner
(`POST /api/v1/routines`) and is never edited afterwards (`docs/product-context.md`,
"en v1 la rutina no se edita"). The athlete cannot adapt it to their equipment,
injuries or preferences without regenerating it. This feature reverses that
decision: the user can **build a whole routine by hand** and **edit the whole
routine** later — add exercises, remove them, reorder them, change their
prescription or swap them for another catalogue exercise — with no AI call.

Both operations take the **whole routine in one request**, not one day at a
time. Editing acts directly on the routine's **active cycle** (no separate
template table): cycle N+1 is already cloned from the outgoing cycle in PHP
(`CyclePlannerService::cloneDays()`, PR #33), so whatever the user edits
propagates to every later cycle with no change to the planner.

**In scope:**
- `POST /api/v1/routines/manual`: create a routine with its days and exercises
  (`days_per_cycle` 1–7 days, exercises picked from the catalogue with their
  prescription). Requires a complete athlete profile, like `POST /routines`. The
  first cycle is persisted `active` and ready to train; the previous active
  routine is archived exactly as `POST /routines` does. No agent is called.
- `PUT /api/v1/routines/{routine}`: replace the routine as a whole — `name`,
  `goal`, each day's `label` and each day's exercise list — against the active
  cycle. Per exercise: update (prescription, position), add, remove, or swap for
  another catalogue exercise.
- Day structure is **fixed on edit**: the PUT must list exactly the active
  cycle's days; it never adds, removes or reorders days.
- Removing or swapping an exercise also deletes the routine's `active`
  `ExerciseRecommendation` for it when it no longer appears anywhere in the
  edited cycle.
- Business guards as `DomainException`s thrown from a Service: archived routine,
  no active cycle, day not in the active cycle, day missing from the payload,
  completed day changed, exercise not in its day, duplicate exercise in a day.
- Removing or swapping an exercise that already has logged sets keeps the
  history: `SetLog` rows survive with their `exercise_id`; `day_exercise_id`
  becomes `null` (`nullOnDelete`).
- Extract the "archive the current active routine" step from
  `RoutineCreateAction` into `RoutineActivationService::archiveCurrentActive()`
  so both create Actions share it.
- Expose two read-only flags the design needs: `is_completed` on each cycle day
  and `has_logged_sets` on each day exercise, in `CycleDayResource` /
  `DayExerciseResource`, computed with one aggregate query per routine load (no
  N+1; `Model::shouldBeStrict` stays satisfied).
- Update `docs/product-context.md` in the same PR (the "no se edita" statements
  and the editable scope).

**Out of scope:**
- Adding, removing or reordering **days** on edit; creating a routine with a
  more than 7 days (the AI planner stays at exactly 5).
- An archive endpoint and a delete endpoint: archiving stays an implicit effect
  of creating another routine (permanent, read-only); there is no deletion.
- Editing `hint`, `rationale`, `target_rpe` or `focus_muscle_groups` directly
  (focus is derived; rationale is not user-facing text to edit; RPE is kept).
- Editing a completed day or an archived routine.
- A new `routine`/`cycle` template table, new migrations, new config or env
  vars.
- Changes to `CyclePlannerService`, the agents or `POST /routines`.
- Creating catalogue exercises (the user picks existing ones;
  `GET /exercises` already lists them).
- The SPA (separate repository): the day-editing screen, the exercise picker
  and the manual-creation flow. The SPA keeps the whole routine as a local draft
  (days with at least one exercise each) and sends it in one request; the design
  also needs a final "save routine" action and a `1` option in the day-count
  selector (the API accepts 1–7).
- Multi-muscle catalogue filters and "suggested for the day's focus" in the
  picker: `GET /exercises` keeps its current `q` and single `muscle_group`
  filters; the SPA filters the rest client-side.

---

## 2. API Surface

### 2.1 REST

Both endpoints answer with `RoutineResource` carrying
`cycle.cycleDays.dayExercises.exercise`, the same shape as
`GET /api/v1/routines/{routine}`.

Request body (shared shape; `PUT` adds the `id` fields):

```json
{
  "name": "Push Pull Legs",
  "goal": "hypertrophy",
  "days_per_cycle": 3,
  "days": [
    {
      "id": "<cycle_day uuid — PUT only, required>",
      "label": "Push",
      "exercises": [
        {
          "id": "<day_exercise uuid — PUT only, optional: absent = add>",
          "exercise_id": "<catalogue exercise uuid>",
          "sets": 4,
          "rep_min": 6,
          "rep_max": 10,
          "rest_seconds": 120,
          "target_weight_kg": 60.0
        }
      ]
    }
  ]
}
```

The client asks the user for the number of days first and sends it as
`days_per_cycle`; `days` must contain exactly that many entries. On `PUT` the
field is optional and, when present, must equal the active cycle's day count
(days are fixed). The array order of `days` and of `exercises` is the `order`
(1-based).
`target_weight_kg` is optional/nullable.

| Method | Path | Auth | Request | Response | Status codes |
|---|---|---|---|---|---|
| POST | `/api/v1/routines/manual` | `auth:sanctum` + `RoutinePolicy::create` (via the Form Request) | The shape above without any `id`; `days_per_cycle` 1–7 and `days` of exactly that length | `RoutineResource` (`status: active`, `days_per_cycle` = number of days, `cycle.status: active`) | `201` · `401` · `409 PROFILE_INCOMPLETE` · `422 VALIDATION_EXCEPTION` · `422 DUPLICATE_DAY_EXERCISE` |
| PUT | `/api/v1/routines/{routine}` | `auth:sanctum` + `RoutinePolicy::update` (via the Form Request) | The shape above with `days[].id` required for every day of the active cycle and `exercises[].id` optional | `RoutineResource` with the edited active cycle | `200` · `401` · `403` · `404` · `409 ROUTINE_NOT_ACTIVE` · `422 ROUTINE_HAS_NO_ACTIVE_CYCLE` (existing exception, kept as is) · `409 CYCLE_DAY_ALREADY_COMPLETED` · `422 VALIDATION_EXCEPTION` · `422 CYCLE_DAY_NOT_IN_ACTIVE_CYCLE` · `422 ROUTINE_DAYS_MISMATCH` · `422 DAY_EXERCISE_NOT_IN_DAY` · `422 DUPLICATE_DAY_EXERCISE` |

The routes are registered `->whereUuid('routine')`; `PUT` is gated by the Form
Request's `authorize()`, which delegates to the Policy.

**Per-field validation** (shape only, Form Request): `name` required string ≤
255; `goal` required `Goal` enum; `days_per_cycle` required integer 1–7 on create
(optional on update); `days` required list sized `days_per_cycle`; `days[].label` required string ≤ 255; `days[].exercises`
required list, 1–12; `exercise_id` required, `exists` in `exercises.uuid`;
`sets` integer 1–10; `rep_min` integer 1–100; `rep_max` integer ≥ `rep_min`,
≤ 100; `rest_seconds` integer 0–600; `target_weight_kg` nullable numeric
0–1000; on update `days[].id` required uuid and `exercises[].id` nullable
uuid. Whether an id belongs to the cycle/day is a business rule (Service), not
validation. Duplicate day ids in one payload are rejected by `distinct`.

**Edit semantics** (what the PUT does to the active cycle):

| Payload | Effect |
|---|---|
| Exercise with `id`, same `exercise_id` | The `day_exercises` row is updated in place (prescription, `order`). `rationale` and `target_rpe` are kept. |
| Exercise with `id`, different `exercise_id` (swap) | The old row is deleted and a new row is created at that position (new uuid, empty `rationale`, `target_rpe` null). Sets logged against the old row keep their `exercise_id` and lose the `day_exercise_id` link. |
| Exercise without `id` | A new row is created (empty `rationale`, `target_rpe` null). |
| Existing exercise absent from its day's list | The row is deleted (same history rule as a swap). |
| Exercise no longer present anywhere in the edited cycle (removed or swapped away) | The routine's `active` `ExerciseRecommendation` for that exercise is deleted; a later session analysis recreates one if warranted. |
| Day `label` changed | The label is updated; `focus_muscle_groups` is recomputed from the day's final exercises. |

A **completed day** (a `completed` `TrainingSession` exists for that
`cycle_day`) must be sent back unchanged — same `label`, same exercises
(`id`, `exercise_id`, `order`, prescription); any difference is `409
CYCLE_DAY_ALREADY_COMPLETED`. Only pending days change.

### 2.2 CLI

Not applicable — no CLI commands.

### 2.3 Events

Not applicable — no events.

---

## 3. UI

### 3.1 Pages

Not applicable — no pages affected (API-only repository; the SPA is a separate
repository).

### 3.2 Components

Not applicable — no components affected.

---

## 4. Database

Not applicable — no data or schema changes. Everything is written through the
existing `routines`, `cycles`, `cycle_days` and `day_exercises` tables. Relevant
constraints the Service must respect: `day_exercises` has
`unique(cycle_day_id, order)`, so the edit first deletes removed/swapped rows,
then moves surviving rows to temporary orders (`order + 1000`) before writing
their final 1..n positions; `set_logs.day_exercise_id` is `nullOnDelete`.

---

## 5. Auth & Authorization

### 5.1 Authentication

**Method:** Laravel Sanctum bearer token (`auth:sanctum`), unchanged.

### 5.2 Authorization

| Role | Permissions |
|---|---|
| Authenticated user (owner) | Create a manual routine for themselves (`RoutinePolicy::create`, existing). Update only routines where `routine.user_id === user.id` (new `RoutinePolicy::update`). |
| Any other user | `403 AUTHORIZATION_EXCEPTION` on another user's routine; a missing uuid is `404`. |
| Guest | `401`. |

Whether the routine is active, has an active cycle or contains an editable day
is a business guard in the Service (409/422), not an authorization concern.

---

## 6. Configuration

Not applicable — no configuration changes. The limits in §2.1 are Form Request
constants, not config.

---

## 7. Current vs New Behavior

| Behavior | Current | New |
|---|---|---|
| Creating a routine | Only `POST /routines`: needs a complete athlete profile and an AI call; the AI picks the exercises | Also `POST /routines/manual`: complete athlete profile still required, but no AI: the user picks 1–7 days and their catalogue exercises; same archive-the-previous-active rule |
| Editing a routine | Not possible ("en v1 la rutina no se edita") | `PUT /routines/{routine}` edits name, goal, day labels and each pending day's exercises on the active cycle |
| Exercise removed or swapped with logged sets | Not applicable | Sets are kept with their `exercise_id`; `day_exercise_id` becomes null |
| Archived routine | Read-only | Unchanged; a PUT is `409 ROUTINE_NOT_ACTIVE` |
| Completed day | Cannot be re-imported | Cannot be edited; must be echoed back unchanged in a PUT |
| Next cycle | Cloned from the outgoing cycle | Unchanged code; it now clones the edited structure |
| Routine with a number of days other than 5 | Not possible | Possible when created manually (1–7); `days_per_cycle` equals the day count and cycle N+1 clones those days |
| `days_per_cycle` | Always 5 | Chosen by the user for a manual routine (1–7) |
| "Archive current active routine" | Inline in `RoutineCreateAction` | `RoutineActivationService::archiveCurrentActive()`, shared by both create Actions |
| `docs/product-context.md` | Says routine and cycle are not editable in v1 | States that the active cycle's exercises and the routine's name/goal are editable; days are fixed |

---

## 8. Test Cases

*Feature tests under `tests/Feature/Routine/` (one file per endpoint) plus
`tests/Unit/Routine/` for the Services. No AI provider is ever called — the
suite asserts the agents are never invoked on these paths.*

**TC-1:** Create a manual routine
- **Given:** an authenticated user with a complete athlete profile and 3 catalogue exercises
- **When:** `POST /api/v1/routines/manual` with 2 days and those exercises
- **Expect:** `201`; `data.status = active`, `data.days_per_cycle = 2`; the cycle is `active` with 2 days, exercises in payload order, `rationale` empty; no agent was called.

**TC-2:** Manual creation archives the previous active routine
- **Given:** the user has an active routine
- **When:** `POST /api/v1/routines/manual`
- **Expect:** the old routine is `archived` with `archived_at` set; exactly one active routine remains.

**TC-3:** Focus muscle groups are derived
- **Given:** a day with a chest and a triceps exercise plus one with no `primary_muscle_group`
- **When:** the routine is created
- **Expect:** the day's `focus_muscle_groups` are the distinct muscle groups of those exercises, in order, excluding the null one.

**TC-4:** Create validation
- **Given:** payloads with 0 days, 6 days, a day with no exercises, `rep_max < rep_min`, an unknown `exercise_id`, a missing `name`
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `422 VALIDATION_EXCEPTION` with the matching `data.errors` keys each time; nothing persisted.

**TC-5:** Duplicate exercise in a day on create
- **Given:** a payload repeating the same `exercise_id` in one day
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `422 DUPLICATE_DAY_EXERCISE`; no routine row written. The same exercise in two different days is allowed.

**TC-6:** Unauthenticated create/update
- **When:** either endpoint without a token
- **Expect:** `401 AUTHENTICATION_EXCEPTION`.

**TC-7:** Rename and change goal
- **Given:** an active routine
- **When:** `PUT` with a new `name` and `goal` and the cycle otherwise unchanged
- **Expect:** `200`; the routine reflects both; cycle rows keep their uuids.

**TC-8:** Add an exercise at a position
- **Given:** a pending day with exercises A, B
- **When:** `PUT` with the list A, N (no `id`), B
- **Expect:** the day has A(1), N(2), B(3); A and B keep their uuids; N has an empty `rationale`.

**TC-9:** Remove an exercise
- **Given:** a pending day with A, B, C
- **When:** `PUT` omitting B
- **Expect:** the day has A(1), C(2); B's row is gone.

**TC-10:** Reorder and change the prescription
- **Given:** a pending day with A, B
- **When:** `PUT` with B, A and new `sets`/`rep_min`/`rep_max`/`rest_seconds`/`target_weight_kg` on both
- **Expect:** orders swapped without a unique-constraint error; the new prescription is saved; `rationale` and `target_rpe` are kept.

**TC-11:** Swap an exercise for another catalogue exercise
- **Given:** a pending day whose slot has `id` X for exercise A
- **When:** `PUT` with `id` X and `exercise_id` of exercise B
- **Expect:** X is deleted; a new row for B exists at the same position with a new uuid, empty `rationale` and null `target_rpe`.

**TC-12:** History survives a removal or swap
- **Given:** a slot with logged sets in a session
- **When:** the slot is removed (and, in a second case, swapped) through `PUT`
- **Expect:** every `SetLog` still exists with its original `exercise_id`; `day_exercise_id` is null; the exercise's history endpoint still returns them.

**TC-13:** Archived routine is read-only
- **Given:** an archived routine
- **When:** `PUT`
- **Expect:** `409 ROUTINE_NOT_ACTIVE`; nothing changed.

**TC-14:** Routine without an active cycle
- **Given:** an active routine whose latest cycle is `generating`
- **When:** `PUT`
- **Expect:** `422 ROUTINE_HAS_NO_ACTIVE_CYCLE`.

**TC-15:** Completed day cannot change
- **Given:** a day with a `completed` session
- **When:** `PUT` modifying that day's exercises or label
- **Expect:** `409 CYCLE_DAY_ALREADY_COMPLETED`; the whole PUT is rolled back (including changes to other days).
- **And when:** the same PUT echoes the completed day unchanged
- **Expect:** `200`, and the pending days are edited.

**TC-16:** Day structure is fixed
- **Given:** an active cycle with 3 days
- **When:** `PUT` omits a day → `422 ROUTINE_DAYS_MISMATCH`; sends a day id from another routine/cycle → `422 CYCLE_DAY_NOT_IN_ACTIVE_CYCLE`; sends an extra new day without `id` → `422 VALIDATION_EXCEPTION`.
- **Expect:** nothing changed in any case.

**TC-17:** Exercise id from another day
- **Given:** a payload placing a `day_exercise` uuid that belongs to day 2 inside day 1
- **When:** `PUT`
- **Expect:** `422 DAY_EXERCISE_NOT_IN_DAY`.

**TC-18:** Duplicate exercise on edit
- **When:** `PUT` leaves the same catalogue exercise twice in one day (including via add or swap)
- **Expect:** `422 DUPLICATE_DAY_EXERCISE`; nothing changed.

**TC-19:** Ownership
- **Given:** a routine owned by another user
- **When:** `PUT`
- **Expect:** `403 AUTHORIZATION_EXCEPTION`; unknown uuid → `404`.

**TC-20:** Next cycle starts from the edited day
- **Given:** a routine whose day 1 was edited through `PUT` (an exercise added, one swapped)
- **When:** the next cycle is generated through the existing `CycleGenerateAction` with the fake progression agent
- **Expect:** cycle 2's day 1 contains the edited exercises in the edited order; `CyclePlannerService` is unchanged.

**TC-21:** Manual routine with a non-5 day count generates a next cycle
- **Given:** manual routines with 3 days and with 7 days
- **When:** the next cycle is generated
- **Expect:** cycle 2 has the same 3 days.

**TC-22:** Atomicity
- **Given:** a payload that fails a guard after earlier days were already diffed
- **When:** `PUT`
- **Expect:** no partial change is visible (single transaction).

**TC-23:** Shared archive step
- **Given:** `POST /routines` (AI, faked) and `POST /routines/manual`
- **When:** each is called with an active routine present
- **Expect:** both archive it identically (`RoutineActivationService` unit test + existing `StoreRoutineTest` still green).

**TC-25:** Recommendations of removed exercises
- **Given:** an `active` recommendation for exercise A, and exercise A also in another day
- **When:** `PUT` removes A from one day only → the recommendation stays; then removes A from the last day (or swaps it away)
- **Expect:** the recommendation row is deleted only once A is gone from the whole cycle; recommendations of other exercises are untouched.

**TC-26:** Profile required on manual creation
- **Given:** a user without a complete athlete profile
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `409 PROFILE_INCOMPLETE`; nothing persisted.

**TC-27:** `days_per_cycle` consistency
- **When:** create with `days_per_cycle` 3 but 2 or 4 days, or 0 or 8; update with a `days_per_cycle` different from the cycle's
- **Expect:** `422 VALIDATION_EXCEPTION`.

**TC-28:** Read-only flags
- **Given:** a routine whose day 1 has a `completed` session and whose exercise X has logged sets
- **When:** `GET /api/v1/routines/{routine}` (and the create/update responses)
- **Expect:** day 1 `is_completed = true`, other days `false`; exercise X `has_logged_sets = true`, others `false`; the query count does not grow with the number of days/exercises.

**TC-24:** OpenAPI
- **When:** `GET /docs/api.json` in `local`
- **Expect:** both endpoints appear with the request body and `RoutineResource` response.

---

## 9. Technical Decisions

| Decision area | What was decided | Why |
|---|---|---|
| Endpoint granularity | Whole-routine `POST /routines/manual` and `PUT /routines/{routine}`, not per-day/per-exercise endpoints | Confirmed with the product owner: the user builds and edits the routine as a whole; one atomic request replaces many partial ones. |
| Edit target | The active cycle, directly; no template table | Decided 2026-11-15 on the ticket: cycle N+1 is already cloned in PHP, so edits propagate with no new tables. |
| Days | `days_per_cycle` 1–7 chosen up front and required on create; fixed on edit | Confirmed: the user may want all 7 days, and the count is asked first; nothing outside the first-cycle AI planner assumes 5. Fixed on edit avoids renumbering. |
| Athlete profile | Required on manual creation (`ProfileIncompleteException`, 409) | Confirmed: onboarding stays a prerequisite for creating any routine. |
| Field limits | 1–12 exercises/day, sets 1–10, reps 1–100, rest 0–600 s, weight 0–1000 kg | Confirmed: wide caps that only stop absurd data. |
| HTTP codes | 422 for structure mismatches, 409 for state (archived, completed day, profile incomplete); the existing no-active-cycle exception keeps its 422 | Confirmed; reusing existing exceptions unchanged. |
| Archive/delete | No endpoint; archiving stays implicit | Ticket decision: archive is permanent and read-only; no deletion. |
| Swap semantics | Delete + create a new `day_exercises` row instead of updating `exercise_id` | An in-place update would leave `set_logs` rows pointing at a slot of a different exercise, corrupting history; delete lets `nullOnDelete` do the right thing. |
| Completed days | Must be echoed back unchanged; a difference is `409 CYCLE_DAY_ALREADY_COMPLETED` | A whole-routine PUT includes every day, so completed days cannot simply be omitted; reuses the existing exception rather than silently ignoring edits. |
| Row identity | Days/exercises identified by public uuid; array order = `order` | Matches existing route-binding and resource conventions; no client-side numbering. |
| `order` uniqueness | Delete removed rows, offset survivors by +1000, then write final 1..n | `unique(cycle_day_id, order)` forbids intermediate duplicates during reorder. |
| Derived/empty fields | `focus_muscle_groups` derived from exercises' `primary_muscle_group`; `rationale` `''`; `target_rpe` null for new rows | These columns are NOT NULL / AI-written; the user does not author them. |
| Plan persistence on create | Build a `CyclePlanData` with `exerciseId` set and reuse `CycleDraftService::persist()` | The same writer as the AI path; no second way to insert days and exercises. |
| Layers | `StoreManualRoutineController`/`UpdateRoutineController` → `RoutineCreateManualAction`/`RoutineUpdateAction` (transaction) → `ManualRoutinePlanService` (payload → plan, focus derivation), `RoutineEditService` (guards + diff), `RoutineActivationService` (archive current active) → `RoutineResource` | Matches the pipeline in `CLAUDE.md`; guards are `DomainException`s thrown from Services. |
| New exceptions | `Exceptions/Routine/`: `RoutineDaysMismatchException` (422), `DuplicateDayExerciseException` (422), `DayExerciseNotInDayException` (422); reuse `Cycle\RoutineNotActiveException`, `Cycle\RoutineHasNoActiveCycleException`, `Cycle\CycleDayNotInActiveCycleException` (reset to 422 if currently 409 — check on implementation, otherwise keep its status), `Session\CycleDayAlreadyCompletedException` | Business rules, not validation rules; reuse where the meaning is identical. |
| Concurrency | The Action locks the routine row (`lockForUpdate`) inside the transaction | Serializes a PUT against cycle generation / another PUT. |
| Request DTO | One `ManualRoutineData` (nested `ManualRoutineDayData` / `ManualRoutineExerciseData`) shared by both endpoints | The shape is identical apart from optional ids; avoids two parallel DTO trees. |
| `hint` | Not part of the manual payload; stays null | Hint exists to steer the AI; unused here. |
| Recommendations of removed exercises | `RoutineEditService` deletes the routine's `active` recommendation for an exercise that no longer appears anywhere in the edited cycle | Confirmed: delete the row (one per routine+exercise, recreated by the next analysis); no new status or migration, and no false "applied". |
| Read-only flags | `is_completed` (day) and `has_logged_sets` (exercise) added to the cycle resources, computed with aggregate queries (`withExists` on sessions/set logs) | Confirmed: the design shows "Pendiente" and "Tiene series registradas" before saving; avoids discovering them via a 409. |
| Empty days | Not allowed: at least 1 exercise per day on create and update | Confirmed: the SPA builds the whole routine as a draft and sends it once; avoids empty days breaking sessions and clones. |
| Docs | Scramble infers from Form Requests/Resources; no annotations | Per `CLAUDE.md`. |

---

## 10. Work Plan

| # | Task | Definition of Done |
|---|---|---|
| 1 | Branch off `main`, commit this spec only, open the PR | Spec PR open; reviewed and approved before any code. |
| 2 | Extract `RoutineActivationService::archiveCurrentActive()` and use it in `RoutineCreateAction` | `StoreRoutineTest` and `RoutineCreateActionTest` unchanged and green; unit test (TC-23). |
| 3 | Create the three new `DomainException`s | Unit-level assertions of `errorCode` and status. |
| 4 | `ManualRoutineData` (+ day/exercise DTOs) and `ManualRoutinePlanService` | Unit tests: payload → `CyclePlanData`, focus derivation, duplicate rejection (TC-3, TC-5). |
| 5 | `StoreManualRoutineRequest`, `RoutineCreateManualAction`, `StoreManualRoutineController`, route `routines.manual.store` | TC-1, TC-2, TC-4, TC-5, TC-6 green. |
| 6 | `RoutinePolicy::update` | Policy test; TC-19 prepared. |
| 7 | `RoutineEditService` (guards, diff, order offset, focus recompute, completed-day comparison) | Unit tests for TC-8 to TC-18. |
| 8 | `UpdateRoutineRequest`, `RoutineUpdateAction`, `UpdateRoutineController`, route `routines.update` | Feature tests TC-7 to TC-19, TC-22 green. |
| 9 | Cycle propagation tests | TC-20 and TC-21 green with `CyclePlannerService` untouched. |
| 9b | Recommendation cleanup in `RoutineEditService` | TC-25 green. |
| 9c | `is_completed` / `has_logged_sets` on the resources | TC-28 green; existing resource tests still pass. |
| 10 | Update `docs/product-context.md` (lines ~21, ~143, ~158, ~162 and the editable scope) | Statements match this spec; reviewed in the PR. |
| 11 | Check Scramble output | TC-24; both endpoints documented with correct bodies. |
| 12 | Run Pint, PHPStan and the narrow Pest runs, then `composer check`; loop the new tests several times to catch random-factory flakiness | `composer check` passes; pushed to the same PR after the spec is approved. |
