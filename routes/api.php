<?php

use App\Http\Controllers\Auth\CurrentUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Cycle\ExportCycleDayController;
use App\Http\Controllers\Cycle\GenerateCycleController;
use App\Http\Controllers\Cycle\ImportCycleDayController;
use App\Http\Controllers\Exercise\ListExerciseHistoryController;
use App\Http\Controllers\Exercise\ListExercisesController;
use App\Http\Controllers\Exercise\ShowExerciseController;
use App\Http\Controllers\Profile\ShowAthleteProfileController;
use App\Http\Controllers\Profile\UpdateAthleteProfileController;
use App\Http\Controllers\Recommendation\ListRoutineRecommendationsController;
use App\Http\Controllers\Routine\ListRoutinesController;
use App\Http\Controllers\Routine\ShowRoutineController;
use App\Http\Controllers\Routine\StoreManualRoutineController;
use App\Http\Controllers\Routine\StoreRoutineController;
use App\Http\Controllers\Routine\UpdateRoutineController;
use App\Http\Controllers\Session\CompleteTrainingSessionController;
use App\Http\Controllers\Session\DeleteTrainingSessionController;
use App\Http\Controllers\Session\ListTrainingSessionsController;
use App\Http\Controllers\Session\LogSetController;
use App\Http\Controllers\Session\ShowTrainingSessionController;
use App\Http\Controllers\Session\StoreTrainingSessionController;
use App\Http\Controllers\Session\UpdateSetLogController;
use Illuminate\Support\Facades\Route;

// Public: no auth:sanctum, no Policy — no actor and no resource yet.
Route::post('register', RegisterController::class)
    ->middleware('throttle:6,1')
    ->name('auth.register');

// Public: the credential check lives in the Action; no Policy (no actor yet).
Route::post('login', LoginController::class)
    ->middleware('throttle:6,1')
    ->name('auth.login');

Route::middleware('auth:sanctum')->group(function (): void {
    // Each route acts only on the caller — no Policy (never another user's resource).
    Route::post('logout', LogoutController::class)->name('auth.logout');
    Route::get('user', CurrentUserController::class)->name('auth.user');

    // Profile: 1:1 with the user; the Form Requests delegate authorization to AthleteProfilePolicy.
    Route::get('profile', ShowAthleteProfileController::class)->name('profile.show');
    Route::put('profile', UpdateAthleteProfileController::class)->name('profile.update');

    // Routines: the Form Request delegates authorization to RoutinePolicy.
    Route::post('routines', StoreRoutineController::class)->name('routines.store');

    // Manual routines: the whole routine is built by hand, no AI call. The Form
    // Request delegates authorization to RoutinePolicy::create. PUT replaces the
    // whole routine on its active cycle and delegates to RoutinePolicy::update;
    // whether the routine is archived or has a completed day is a business guard
    // (409), not an authorization concern.
    Route::post('routines/manual', StoreManualRoutineController::class)->name('routines.manual.store');
    Route::put('routines/{routine}', UpdateRoutineController::class)
        ->whereUuid('routine')
        ->name('routines.update');

    // Reads: the list is scoped to the caller (no Policy); the detail route
    // binds {routine} by uuid and gates on RoutinePolicy::view.
    Route::get('routines', ListRoutinesController::class)->name('routines.list');
    Route::get('routines/{routine}', ShowRoutineController::class)
        ->whereUuid('routine')
        ->can('view', 'routine')
        ->name('routines.show');

    // Recommendations: same ownership gate as routines.show. Scoped to the
    // routine's current cycle by RecommendationCatalogService.
    Route::get('routines/{routine}/recommendations', ListRoutineRecommendationsController::class)
        ->whereUuid('routine')
        ->can('view', 'routine')
        ->name('routines.recommendations.list');

    // Download one day of the routine's active cycle as an .xlsx workbook —
    // prescription + current recommendations, blank actuals for the user to
    // fill offline. Same ownership gate as routines.show; {day} is a cycle_days
    // uuid and the Service rejects one outside the active cycle (422). The only
    // endpoint whose success body is a file download, not a JSON Resource.
    Route::get('routines/{routine}/cycle-days/{day}/export', ExportCycleDayController::class)
        ->whereUuid('routine')
        ->whereUuid('day')
        ->can('view', 'routine')
        ->name('routines.cycle-days.export');

    // Import a filled day (the export's own .xlsx, re-uploaded): opens the
    // session, logs every filled set, completes it, in one atomic request.
    // The Form Request delegates authorization to TrainingSessionPolicy::create
    // (the same ability POST .../sessions uses) rather than a new ability.
    Route::post('routines/{routine}/cycle-days/{day}/import', ImportCycleDayController::class)
        ->whereUuid('routine')
        ->whereUuid('day')
        ->name('routines.cycle-days.import');

    // Start generating cycle N+1: answers 202 with the cycle `generating` and
    // lets queued jobs (one per trained day) fill it in; the client polls the
    // routine. RoutinePolicy::generateCycle gates ownership; whether the routine
    // is active or already generating is a business guard inside the Action
    // (409), not this Policy. throttle:1,1 stops double taps.
    Route::post('routines/{routine}/cycles', GenerateCycleController::class)
        ->whereUuid('routine')
        ->middleware('throttle:1,1')
        ->can('generateCycle', 'routine')
        ->name('routines.cycles.store');

    // Sessions: nested under the routine (bound by uuid). The Form Request
    // delegates authorization to TrainingSessionPolicy::create.
    Route::get('routines/{routine}/sessions', ListTrainingSessionsController::class)
        ->whereUuid('routine')
        ->can('view', 'routine')
        ->name('routines.sessions.list');
    Route::post('routines/{routine}/sessions', StoreTrainingSessionController::class)
        ->whereUuid('routine')
        ->name('routines.sessions.store');

    // Exercise catalogue: global, read-only, owned by no one — no Policy.
    Route::get('exercises', ListExercisesController::class)->name('exercises.list');

    // One exercise with its instructions in the language of Accept-Language.
    // Global like the list: no Policy.
    Route::get('exercises/{exercise}', ShowExerciseController::class)
        ->whereUuid('exercise')
        ->name('exercises.show');

    // One exercise's completed sessions of the authenticated user, newest first.
    // No Policy: the exercise is global; the Service scopes everything to the
    // caller's own sessions.
    Route::get('exercises/{exercise}/history', ListExerciseHistoryController::class)
        ->whereUuid('exercise')
        ->name('exercises.history');

    // One session in full: prescription, sets and recommendations. The Form
    // Request delegates authorization to TrainingSessionPolicy::view.
    Route::get('sessions/{session}', ShowTrainingSessionController::class)
        ->whereUuid('session')
        ->name('sessions.show');

    // Set logs: nested under the session (bound by uuid); the Form Requests
    // delegate authorization to SetLogPolicy. {set} is scoped to {session}.
    Route::post('sessions/{session}/sets', LogSetController::class)
        ->whereUuid('session')
        ->name('sessions.sets.store');
    Route::put('sessions/{session}/sets/{set}', UpdateSetLogController::class)
        ->whereUuid('session')
        ->whereUuid('set')
        ->scopeBindings()
        ->name('sessions.sets.update');

    // Complete a session: the Form Request delegates authorization to
    // TrainingSessionPolicy::complete.
    Route::post('sessions/{session}/complete', CompleteTrainingSessionController::class)
        ->whereUuid('session')
        ->name('sessions.complete');

    // Delete an in_progress session (correcting a mistake / unblocking a
    // stuck one-open-session-at-a-time state). The Form Request delegates
    // authorization to TrainingSessionPolicy::delete; a completed session is
    // a business guard (409), not an authorization concern.
    Route::delete('sessions/{session}', DeleteTrainingSessionController::class)
        ->whereUuid('session')
        ->name('sessions.destroy');
});
