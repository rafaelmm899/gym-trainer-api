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
- Business guards as `DomainException`s thrown from a Service, evaluated in the
  fixed order of §2.1: archived routine, next cycle being generated, no active
  cycle, day not in the active cycle, day missing from the payload, exercise not in its day, duplicate
  exercise in a day, and completed day changed.
- Removing or swapping an exercise that already has logged sets keeps the
  history: `SetLog` rows survive with their `exercise_id`; `day_exercise_id`
  becomes `null` (`nullOnDelete`).
- A manual routine takes part in the AI loop exactly like an AI-made one:
  session analysis produces recommendations and cycle N+1 is progressed by
  `CycleProgressionAgent`. No change to that code; it is covered by a test.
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
- Adding, removing or reordering **days** on edit; creating a routine with more
  than 7 days (the AI planner stays at exactly 5).
- An archive endpoint and a delete endpoint: archiving stays an implicit effect
  of creating another routine (permanent, read-only); there is no deletion.
- Editing `hint`, `rationale`, `target_rpe`, `target_weight_kg` (after creation)
  or `focus_muscle_groups` directly (focus is derived; rationale is not
  user-facing text; RPE and the load belong to the AI progression once the
  routine exists).
- Editing a completed day or an archived routine.
- A new `routine`/`cycle` template table, new migrations, new config or env
  vars.
- Changes to `CyclePlannerService` or the agents, and any behavior change to
  `POST /routines` (its code is only refactored to call
  `RoutineActivationService`).
- Creating catalogue exercises (the user picks existing ones;
  `GET /exercises` already lists them).
- The SPA (separate repository): the day-editing screen, the exercise picker
  and the manual-creation flow. The SPA keeps the whole routine as a local draft
  (days with at least one exercise each) and sends it in one request; the design
  also needs a final "save routine" action, a `1` option in the day-count
  selector (the API accepts 1–7), and a read-only "Peso objetivo" on the
  prescription sheet when editing (the field is only an optional input when
  creating).
- Multi-muscle catalogue filters and "suggested for the day's focus" in the
  picker: `GET /exercises` keeps its current `q` and single `muscle_group`
  filters; the SPA filters the rest client-side.

---

## 2. API Surface

### 2.1 REST

Both endpoints answer with `RoutineResource` carrying
`cycle.cycleDays.dayExercises.exercise`, the same shape as
`GET /api/v1/routines/{routine}`, which gains two read-only booleans:
`cycle.days[].is_completed` (a `completed` session exists for that day) and
`cycle.days[].exercises[].has_logged_sets` (at least one `SetLog` points at that
exercise slot). They are present wherever the routine is loaded through
`Routine::loadCurrentCycle()` (`GET /routines/{routine}`, create, update) and
absent from other responses that embed a cycle. `target_weight_kg` is now `null`
(not `0`) when a slot has no load.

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
`target_weight_kg` is an optional starting load, accepted **on create only**. On
`PUT` it is prohibited (`422 VALIDATION_EXCEPTION` if sent): from the first
session on, the AI owns the load through recommendations and cycle progression,
so the server preserves the stored value of every existing exercise and gives a
new one `null`.

| Method | Path | Auth | Request | Response | Status codes |
|---|---|---|---|---|---|
| POST | `/api/v1/routines/manual` | `auth:sanctum` + `RoutinePolicy::create` (via the Form Request) | The shape above without any `id`; `days_per_cycle` 1–7 and `days` of exactly that length | `RoutineResource` (`status: active`, `days_per_cycle` = number of days, `cycle.status: active`) | `201` · `401` · `409 PROFILE_INCOMPLETE` · `422 VALIDATION_EXCEPTION` · `422 DUPLICATE_DAY_EXERCISE` |
| PUT | `/api/v1/routines/{routine}` | `auth:sanctum` + `RoutinePolicy::update` (via the Form Request) | The shape above with `days[].id` required for every day of the active cycle and `exercises[].id` optional | `RoutineResource` with the edited active cycle | `200` · `401` · `403` · `404` · `409 ROUTINE_ARCHIVED` · `409 CYCLE_GENERATION_IN_PROGRESS` · `422 ROUTINE_HAS_NO_ACTIVE_CYCLE` (existing exception, kept as is) · `409 CYCLE_DAY_ALREADY_COMPLETED` · `422 VALIDATION_EXCEPTION` · `422 CYCLE_DAY_NOT_IN_ACTIVE_CYCLE` · `422 ROUTINE_DAYS_MISMATCH` · `422 DAY_EXERCISE_NOT_IN_DAY` · `422 DUPLICATE_DAY_EXERCISE` |

The routes are registered `->whereUuid('routine')`; `PUT` is gated by the Form
Request's `authorize()`, which delegates to the Policy.

**Per-field validation** (shape only, Form Request): `name` required string ≤
255; `goal` required `Goal` enum; `days_per_cycle` required integer 1–7 on create
(optional on update); `days` required list sized `days_per_cycle`; `days[].label` required string ≤ 255; `days[].exercises`
required list, 1–12; `exercise_id` required, `exists` in `exercises.uuid`;
`sets` integer 1–10; `rep_min` integer 1–100; `rep_max` integer ≥ `rep_min`,
≤ 100; `rest_seconds` integer 0–600; `target_weight_kg` nullable numeric
0–1000 on create and `prohibited` on update; on update `days[].id` required uuid and `exercises[].id` nullable
uuid. Whether an id belongs to the cycle/day is a business rule (Service), not
validation. Duplicate day ids in one payload are rejected by `distinct`.

**Edit semantics** (what the PUT does to the active cycle):

| Payload | Effect |
|---|---|
| Exercise with `id`, same `exercise_id` | The `day_exercises` row is updated in place (`sets`, `rep_min`, `rep_max`, `rest_seconds`, `order`). `target_weight_kg`, `rationale` and `target_rpe` are kept. |
| Exercise with `id`, different `exercise_id` (swap) | The old row is deleted and a new row is created at that position (new uuid, empty `rationale`, `target_weight_kg` and `target_rpe` null). Sets logged against the old row keep their `exercise_id` and lose the `day_exercise_id` link. |
| Exercise without `id` | A new row is created (empty `rationale`, `target_weight_kg` and `target_rpe` null). |
| Existing exercise absent from its day's list | The row is deleted (same history rule as a swap). |
| Exercise no longer present anywhere in the edited cycle (removed or swapped away) | The routine's `active` `ExerciseRecommendation` for that exercise is deleted; a later session analysis recreates one if warranted. |
| Day `label` changed | The label is updated; `focus_muscle_groups` is recomputed from the day's final exercises. |

A **completed day** (a `completed` `TrainingSession` exists for that
`cycle_day`) must be sent back unchanged — same `label`, same exercises
(`id`, `exercise_id`, `order`, `sets`, `rep_min`, `rep_max`, `rest_seconds`); any difference is `409
CYCLE_DAY_ALREADY_COMPLETED`. Only pending days change.

A slot that an `in_progress` session already logged sets on **can** be removed
or swapped: the sets stay with their `exercise_id`, lose the `day_exercise_id`
link, and the open session keeps running.

**Guard order** (the first failing guard decides the response when a payload
breaks several rules):

1. Routine archived → `409 ROUTINE_ARCHIVED`.
2. The next cycle is being generated → `409 CYCLE_GENERATION_IN_PROGRESS`. The
   outgoing cycle stays `active` while its clone is generated, so an edit now
   would never reach cycle N+1.
3. No active cycle → `422 ROUTINE_HAS_NO_ACTIVE_CYCLE`.
4. A day id outside the active cycle → `422 CYCLE_DAY_NOT_IN_ACTIVE_CYCLE`;
   an active-cycle day missing from the payload → `422 ROUTINE_DAYS_MISMATCH`.
5. An exercise `id` that belongs to another day → `422 DAY_EXERCISE_NOT_IN_DAY`.
6. The same catalogue exercise twice in a day (after adds and swaps) → `422
   DUPLICATE_DAY_EXERCISE`.
7. A completed day that differs from what is stored → `409
   CYCLE_DAY_ALREADY_COMPLETED`.

Shape errors (Form Request) always come first, as `422 VALIDATION_EXCEPTION`.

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

Not applicable — no data or schema changes; everything is written through the
existing `routines`, `cycles`, `cycle_days` and `day_exercises` tables (the
reorder and history constraints are covered in §9).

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
| Archived routine | Read-only | Unchanged; a PUT is `409 ROUTINE_ARCHIVED` |
| Removing a slot an open session logged on | Not applicable | Allowed; the sets keep their `exercise_id` and lose the `day_exercise_id` link |
| Completed day | Cannot be re-imported | Cannot be edited; must be echoed back unchanged in a PUT |
| Next cycle | Cloned from the outgoing cycle | Unchanged code; it now clones the edited structure |
| AI recommendations and load progression | Apply to AI-made routines | Apply to manual routines too, with no code change; the user's starting load is optional and only set on create |
| Target weight | Set by the AI planner | Optional starting value on manual create; not editable on `PUT` (preserved) |
| Routine with a number of days other than 5 | Not possible | Possible when created manually (1–7); `days_per_cycle` equals the day count and cycle N+1 clones those days |
| `days_per_cycle` | Always 5 | Chosen by the user for a manual routine (1–7) |
| "Archive current active routine" | Inline in `RoutineCreateAction` | `RoutineActivationService::archiveCurrentActive()`, shared by both create Actions |
| `docs/product-context.md` | Says routine and cycle are not editable in v1 | States that the active cycle's exercises and the routine's name/goal are editable; days are fixed |

---

## 8. Test Cases

*Every test case below runs as a Feature test through its endpoint, except TC-3
and TC-29, which are also covered by Service unit tests. Feature tests live under
`tests/Feature/Routine/` (one file per endpoint); Service tests (Feature, because they need the database; plain unit tests only for
the policy and the exceptions) cover the guard order, the diff, the order offset and the
recommendation cleanup directly, without HTTP. No AI provider is ever called — the
suite asserts the agents are never invoked on these paths. Cycle generation in
TC-26/27 goes through `POST /api/v1/routines/{routine}/cycles` (which answers `202`;
the queue is `sync` in tests) with the fake progression agent.*

**TC-1:** Create a manual routine
- **Given:** an authenticated user with a complete athlete profile and 3 catalogue exercises
- **When:** `POST /api/v1/routines/manual` with `days_per_cycle` 2, 2 days and those exercises
- **Expect:** `201`; `data.status = active`, `data.days_per_cycle = 2`; the cycle is `active` with 2 days, exercises in payload order, `rationale` empty; no agent was called.

**TC-2:** Manual creation archives the previous active routine
- **Given:** the user has an active routine
- **When:** `POST /api/v1/routines/manual`
- **Expect:** the old routine is `archived` with `archived_at` set; exactly one active routine remains.

**TC-3:** Focus muscle groups are derived
- **Given:** exercise Bench Press (`primary_muscle_group` chest), Triceps Pushdown (triceps), Cable Fly (chest) and a catalogue exercise with a null `primary_muscle_group`, all in one day in that order
- **When:** the routine is created
- **Expect:** that day's `focus_muscle_groups` equals `["chest", "triceps"]` (distinct, in order, null excluded).

**TC-4:** Create validation
- **Given:** payloads with 0 days, 8 days, a day with no exercises, a day with 13 exercises, `rep_max < rep_min`, an unknown `exercise_id`, a missing `name`
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `422 VALIDATION_EXCEPTION` with the matching `data.errors` keys each time; nothing persisted.

**TC-5:** Duplicate exercise in a day on create
- **Given:** a payload repeating the same `exercise_id` in one day
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `422 DUPLICATE_DAY_EXERCISE`; no routine row written. The same exercise in two different days is allowed.

**TC-6:** Unauthenticated create/update
- **When:** either endpoint without a token
- **Expect:** `401 AUTHENTICATION_EXCEPTION`.

**TC-7:** Profile required on manual creation
- **Given:** a user without a complete athlete profile
- **When:** `POST /api/v1/routines/manual`
- **Expect:** `409 PROFILE_INCOMPLETE`; nothing persisted.

**TC-8:** `days_per_cycle` consistency
- **When:** create with `days_per_cycle` 3 but 2 or 4 days, or 0 or 8; update with a `days_per_cycle` different from the cycle's
- **Expect:** `422 VALIDATION_EXCEPTION`.

**TC-9:** Rename and change goal
- **Given:** an active routine
- **When:** `PUT` with a new `name` and `goal` and the cycle otherwise unchanged
- **Expect:** `200`; the routine reflects both; cycle rows keep their uuids.

**TC-10:** Add an exercise at a position
- **Given:** a pending day with exercises A, B
- **When:** `PUT` with the list A, N (no `id`), B
- **Expect:** the day has A(1), N(2), B(3); A and B keep their uuids; N has an empty `rationale`.

**TC-11:** Remove an exercise
- **Given:** a pending day with A, B, C
- **When:** `PUT` omitting B
- **Expect:** the day has A(1), C(2); B's row is gone.

**TC-12:** Reorder and change the prescription
- **Given:** a pending day with A, B
- **When:** `PUT` with B, A and new `sets`/`rep_min`/`rep_max`/`rest_seconds` on both
- **Expect:** orders swapped without a unique-constraint error; the new prescription is saved; `target_weight_kg`, `rationale` and `target_rpe` are kept.

**TC-13:** The load is not editable on update and is optional on create
- **Given:** a pending day whose exercise A has `target_weight_kg` 60 (set by the AI progression), and a create payload with and without `target_weight_kg`
- **When:** `PUT` includes `target_weight_kg` for A (one case) or omits it (another); `POST /routines/manual` once with a weight and once without
- **Expect:** the first `PUT` answers `422 VALIDATION_EXCEPTION` with `data.errors.days.0.exercises.0.target_weight_kg`; the second answers `200` and A still has 60; create stores the given weight or null; a newly added or swapped exercise has null.

**TC-14:** Swap an exercise for another catalogue exercise
- **Given:** a pending day whose slot has `id` X for exercise A
- **When:** `PUT` with `id` X and `exercise_id` of exercise B
- **Expect:** X is deleted; a new row for B exists at the same position with a new uuid, empty `rationale`, null `target_weight_kg` and null `target_rpe`.

**TC-15:** History survives a removal or swap
- **Given:** a pending day with an `in_progress` session that logged sets on slot X (exercise A)
- **When:** the slot is removed (and, in a second case, swapped) through `PUT`
- **Expect:** `200`; every `SetLog` of that slot still exists with its original `exercise_id` and `day_exercise_id` null; the session is still `in_progress`.

**TC-16:** Archived routine is read-only
- **Given:** an archived routine
- **When:** `PUT`
- **Expect:** `409 ROUTINE_ARCHIVED`; nothing changed.

**TC-17:** The next cycle is being generated, or there is no active cycle
- **Given:** an active routine whose next cycle is `generating` (its outgoing cycle still `active`), and separately a routine with no `active` cycle
- **When:** `PUT`
- **Expect:** `409 CYCLE_GENERATION_IN_PROGRESS` for the first; `422 ROUTINE_HAS_NO_ACTIVE_CYCLE` for the second.

**TC-18:** Completed day cannot change
- **Given:** a day with a `completed` session
- **When:** `PUT` modifying that day's exercises (in one case) or only its `label` (in another), together with an edit to a pending day
- **Expect:** `409 CYCLE_DAY_ALREADY_COMPLETED` in both cases; the whole PUT is rolled back, including the pending-day edit.
- **And when:** the same PUT echoes the completed day unchanged
- **Expect:** `200`, and the pending days are edited.

**TC-19:** Day structure is fixed
- **Given:** an active cycle with 3 days
- **When:** `PUT` omits a day → `422 ROUTINE_DAYS_MISMATCH`; sends a day id from another routine/cycle → `422 CYCLE_DAY_NOT_IN_ACTIVE_CYCLE`; sends an extra new day without `id` → `422 VALIDATION_EXCEPTION`.
- **Expect:** nothing changed in any case.

**TC-20:** Exercise id from another day
- **Given:** a payload placing a `day_exercise` uuid that belongs to day 2 inside day 1
- **When:** `PUT`
- **Expect:** `422 DAY_EXERCISE_NOT_IN_DAY`.

**TC-21:** Duplicate exercise on edit
- **When:** `PUT` leaves the same catalogue exercise twice in one day (including via add or swap)
- **Expect:** `422 DUPLICATE_DAY_EXERCISE`; nothing changed.

**TC-22:** Ownership
- **Given:** a routine owned by another user
- **When:** `PUT`
- **Expect:** `403 AUTHORIZATION_EXCEPTION`; unknown uuid → `404`.

**TC-23:** Guard precedence
- **Given:** an archived routine, and separately an active routine whose payload both omits a day and repeats an exercise
- **When:** `PUT`
- **Expect:** the archived routine answers `409 ROUTINE_ARCHIVED` (not `ROUTINE_HAS_NO_ACTIVE_CYCLE`); the second answers `422 ROUTINE_DAYS_MISMATCH` (not `DUPLICATE_DAY_EXERCISE`).

**TC-24:** Editing a logged slot in place keeps its link
- **Given:** a pending day with exercises X and Y (in that order) and an `in_progress` session that logged sets on X
- **When:** `PUT` only changes X's `sets` and lists Y before X
- **Expect:** `200`; X keeps its uuid and the sets keep `day_exercise_id = X`.

**TC-25:** Recommendations of removed exercises
- **Given:** an `active` recommendation for exercise A, and exercise A also in another day
- **When:** `PUT` removes A from one day only → the recommendation stays; then removes A from the last day (or swaps it away)
- **Expect:** the recommendation row is deleted only once A is gone from the whole cycle; recommendations of other exercises are untouched.

**TC-26:** Next cycle starts from the edited day
- **Given:** a routine whose day 1 was edited through `PUT` (an exercise added, one swapped)
- **When:** `POST /api/v1/routines/{routine}/cycles` with the fake progression agent
- **Expect:** `202`; the new cycle's day 1 contains the edited exercises in the edited order; `CyclePlannerService` is unchanged.

**TC-27:** Manual routines with a non-5 day count generate a next cycle
- **Given:** one manual routine with 3 days and one with 7 days
- **When:** `POST /api/v1/routines/{routine}/cycles` for each
- **Expect:** cycle 2 has 3 days for the first routine and 7 days for the second, with the same labels and exercises.

**TC-28:** Atomicity
- **Given:** a `PUT` that edits day 1 validly (adds an exercise) and makes day 2 repeat an exercise
- **When:** `PUT`
- **Expect:** `422 DUPLICATE_DAY_EXERCISE` and day 1 still has its original exercises.

**TC-29:** Shared archive step
- **Given:** `POST /routines` (AI, faked) and `POST /routines/manual`
- **When:** each is called with an active routine present
- **Expect:** both archive it identically (`RoutineActivationService` unit test + existing `StoreRoutineTest` still green).

**TC-30:** Read-only flags
- **Given:** a routine whose day 1 has a `completed` session and whose exercise X has logged sets
- **When:** `GET /api/v1/routines/{routine}` (and the create/update responses)
- **Expect:** day 1 `is_completed = true`, other days `false`; exercise X `has_logged_sets = true`, others `false`; the query count does not grow with the number of days/exercises.

**TC-31:** OpenAPI
- **When:** `GET /docs/api.json` in `local`
- **Expect:** both endpoints appear with the request body and `RoutineResource` response.

**TC-32:** A manual routine gets AI recommendations and progression
- **Given:** a manual routine whose exercises have null `target_weight_kg` and empty `rationale`, with the session-analysis and progression agents faked
- **When:** the user logs sets, completes the day (`POST /sessions/{session}/complete`), then calls `POST /routines/{routine}/cycles`
- **Expect:** an `active` recommendation exists for each performed exercise; cycle 2 keeps the same exercises and the performed ones carry the AI's `target_weight_kg`; no error from null weights or empty rationales.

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
| `order` uniqueness | Delete removed rows, offset survivors by +1000, then write final 1..n | `unique(cycle_day_id, order)` forbids intermediate duplicates during reorder; `set_logs.day_exercise_id` is `nullOnDelete`, which is what keeps history on delete. |
| Derived/empty fields | `focus_muscle_groups` derived from exercises' `primary_muscle_group`; `rationale` `''`; `target_rpe` null for new rows | These columns are NOT NULL / AI-written; the user does not author them. |
| Plan persistence on create | Build a `CyclePlanData` with `exerciseId` set, `split_rationale` an empty string and each day's `rationale` empty, and reuse `CycleDraftService::persist()`. The Action creates the routine with `days_per_cycle` taken from the payload | The same writer as the AI path; no second way to insert days and exercises. `split_rationale` is an AI explanation a manual routine does not have. |
| Layers | `StoreManualRoutineController`/`UpdateRoutineController` → `RoutineManualCreateAction`/`RoutineUpdateAction` (transaction) → `ManualRoutinePlanService` (payload → plan, focus derivation), `RoutineEditService` (guards + diff), `RoutineActivationService` (archive current active) → `RoutineResource` | Matches the pipeline in `CLAUDE.md`; guards are `DomainException`s thrown from Services. |
| New exceptions | `Exceptions/Routine/`: `RoutineArchivedException` (`ROUTINE_ARCHIVED`, 409), `RoutineDaysMismatchException` (422), `DuplicateDayExerciseException` (422), `DayExerciseNotInDayException` (422). Reused as is: `Cycle\RoutineHasNoActiveCycleException` (422), `Cycle\CycleDayNotInActiveCycleException` (422), `Session\CycleDayAlreadyCompletedException` (409) | Business rules, not validation rules; reuse where the meaning is identical. `Cycle\RoutineNotActiveException` is not reused: its message is about generating a cycle, so a dedicated archived-routine exception gives an accurate message. |
| Guard order | State guards before structure guards, in the order listed in §2.1 | Confirmed: an archived routine has no active cycle, so checking state first keeps `ROUTINE_ARCHIVED` as its answer; the order also makes multi-error payloads deterministic. |
| Open sessions | Removing or swapping a slot that an `in_progress` session logged sets on is allowed | Confirmed: keeps the ticket's rule that history is preserved (`nullOnDelete`); the open session keeps its sets but loses the link to that slot. |
| Concurrency | The Action locks the routine row (`lockForUpdate`) inside the transaction | Serializes a PUT against cycle generation / another PUT. SQLite (the test database) does not enforce row locks, so there is no automated test; it is verified by code review on PostgreSQL. |
| Request DTO | One `ManualRoutineData` (nested `ManualRoutineDayData` / `ManualRoutineExerciseData`) shared by both endpoints | The shape is identical apart from optional ids; avoids two parallel DTO trees. |
| `hint` | Not part of the manual payload; stays null | Hint exists to steer the AI; unused here. |
| Recommendations of removed exercises | `RoutineEditService` deletes the routine's `active` recommendation for an exercise that no longer appears anywhere in the edited cycle | Confirmed: delete the row (one per routine+exercise, recreated by the next analysis); no new status or migration, and no false "applied". |
| Read-only flags | `is_completed` (day) and `has_logged_sets` (exercise) added to the cycle resources, computed with aggregate queries (`withExists` on sessions/set logs) | Confirmed: the design shows "Pendiente" and "Tiene series registradas" before saving; avoids discovering them via a 409. |
| Empty days | Not allowed: at least 1 exercise per day on create and update | Confirmed: the SPA builds the whole routine as a draft and sends it once; avoids empty days breaking sessions and clones. |
| Target weight | Optional on create; `prohibited` on `PUT`, where the stored value is preserved and new/swapped exercises get null | Confirmed: manual routines must still get AI recommendations and progression; the AI sets the load from the first session on, so a user-editable load would conflict with it. The pipeline already tolerates null loads (prompts omit them, `CyclePlanExerciseData::targetWeightKg` is nullable). |
| AI loop for manual routines | No code change; verified by TC-32 | Session analysis and `CycleProgressionAgent` read the cycle's rows, not how the routine was created. |
| Docs | Scramble infers from Form Requests/Resources; no annotations | Per `CLAUDE.md`. |

---

## 10. Work Plan

| # | Task | Definition of Done |
|---|---|---|
| 1 | Extract `RoutineActivationService::archiveCurrentActive()` and use it in `RoutineCreateAction` | `StoreRoutineTest` and `RoutineCreateActionTest` pass unchanged; a unit test for the service archives the active routine. (TC-29's manual-endpoint half runs in task 4.) |
| 2 | Create the four new `DomainException`s | A unit test per exception asserts its `errorCode` and status: `ROUTINE_ARCHIVED` 409, `ROUTINE_DAYS_MISMATCH` 422, `DUPLICATE_DAY_EXERCISE` 422, `DAY_EXERCISE_NOT_IN_DAY` 422. |
| 3 | `ManualRoutineData` (+ day/exercise DTOs) and `ManualRoutinePlanService` | Service unit tests: payload → `CyclePlanData`, focus derivation, duplicate rejection (the unit-level cases of TC-3 and TC-5). |
| 4 | `StoreManualRoutineRequest`, `RoutineManualCreateAction`, `StoreManualRoutineController`, route `routines.manual.store` | Feature tests TC-1 to TC-8 (create cases), TC-13 (create case) and TC-29 green. |
| 5 | `RoutinePolicy::update` | Policy unit test: the owner is allowed and another user is denied. |
| 6 | `RoutineEditService` (guards in §2.1 order, diff, order offset, focus recompute, completed-day comparison, recommendation cleanup) | Service unit tests, called directly: each guard throws its exception, the first failing guard in §2.1 order wins, a reorder never violates `unique(cycle_day_id, order)`, and the recommendation is deleted only when the exercise leaves the whole cycle. |
| 7 | `UpdateRoutineRequest`, `RoutineUpdateAction` (with `lockForUpdate`, see §9), `UpdateRoutineController`, route `routines.update` | Feature tests TC-6, TC-8 (update case), TC-9 to TC-25 (update cases) and TC-28 green; the Action contains the `lockForUpdate` call. |
| 8 | Cycle propagation and AI-loop tests | TC-26, TC-27 and TC-32 green with `CyclePlannerService`, `CycleProgressionAgent` and `SessionAnalyzeAction` untouched (`git diff` shows no change to them). |
| 9 | `is_completed` / `has_logged_sets` on the cycle resources | TC-30 green; existing resource tests still pass. |
| 10 | Update `docs/product-context.md` | The lines saying the routine/cycle is not editable (~143 and ~162), the archive line (~21) and the out-of-v1 line (~158) now describe the editable scope; searching the file for "no se edita" finds nothing stale. |
| 11 | Check Scramble output | TC-31 green; both endpoints documented with correct bodies. |
| 12 | Quality gate | Pint and PHPStan clean; the new tests pass when looped 5 times; `composer check` passes. |
