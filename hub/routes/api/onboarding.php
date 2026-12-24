<?php

use App\Domain\Home\Http\BriefController;
use App\Domain\Home\Http\HomeController;
use App\Domain\Home\Http\HomeDetailController;
use App\Domain\Home\Http\NavPinsController;
use App\Domain\Home\Http\SectionController;
use App\Domain\Onboarding\Http\BusinessKitController;
use App\Domain\Onboarding\Http\OnboardingAgentController;
use App\Domain\Onboarding\Http\OnboardingController;
use Illuminate\Support\Facades\Route;

/*
 * El Inicio (docs/diseno/rediseno-v2.md §5), las páginas de entrada de las secciones (§3) y el asistente de
 * configuración (§4). Dentro de /api/w/{workspace}
 * (routes/api.php).
 */

Route::get('home', HomeController::class);
// 0.15.0: abrir cada cifra del Inicio y «No me sirve» en «Para hoy» (con «Deshacer»).
Route::get('home/detail', [HomeDetailController::class, 'show'])->middleware('throttle:60,1');
Route::post('home/today/dismiss', [HomeDetailController::class, 'dismiss'])->middleware('throttle:60,1');
Route::delete('home/today/dismiss', [HomeDetailController::class, 'undo'])->middleware('throttle:60,1');
// 0.89.0: «Para hoy» y sus arreglos listos para aprobar (docs/diseno/se-mantiene-solo.md §2.4).
Route::get('home/brief', [BriefController::class, 'index'])->middleware('throttle:60,1');
Route::post('home/brief/seen', [BriefController::class, 'seen'])->middleware('throttle:60,1');
Route::prefix('home/brief/{key}')->where(['key' => '[A-Za-z0-9_:.\-]{1,120}'])->group(function (): void {
    Route::post('prepare', [BriefController::class, 'prepare'])->middleware('throttle:60,1');
    Route::post('apply', [BriefController::class, 'apply'])->middleware('throttle:30,1');
    Route::post('undo', [BriefController::class, 'undo'])->middleware('throttle:30,1');
});
// Las cifras y lo primero que conviene hacer en la página de entrada de cada sección (§3).
Route::get('sections/{section}', SectionController::class)->where('section', 'customers|conversations|messages|onsite|results|settings');

// «Fijar en el menú» (0.15.0, docs/diseno/enfoque-v3.md §3): por persona.
Route::put('nav-pins', NavPinsController::class)->middleware('throttle:60,1');

Route::get('onboarding', [OnboardingController::class, 'show']);
Route::put('onboarding', [OnboardingController::class, 'update']);
Route::post('onboarding/strategies', [OnboardingController::class, 'strategies'])->middleware('throttle:20,1');
// 0.15.0: «Tu agente aprende» y «Pruébalo y elige cómo atiende».
Route::get('onboarding/agent/learn', [OnboardingAgentController::class, 'status']);
Route::post('onboarding/agent/learn', [OnboardingAgentController::class, 'learn'])->middleware('throttle:6,1');
// 0.81.0: el borrador de lo que se escribe del negocio (se guarda solo al dejar de escribir).
Route::get('onboarding/agent/draft', [OnboardingAgentController::class, 'draft']);
Route::put('onboarding/agent/draft', [OnboardingAgentController::class, 'saveDraft'])->middleware('throttle:60,1');
Route::post('onboarding/agent/apply', [OnboardingAgentController::class, 'apply'])->middleware('throttle:20,1');
Route::post('onboarding/agent/start', [OnboardingAgentController::class, 'start'])->middleware('throttle:20,1');
// 0.20.0: el chat de prueba desde el celular llega en vivo al último paso (se pregunta cada pocos segundos).
Route::get('onboarding/agent/live', [OnboardingAgentController::class, 'live'])->middleware('throttle:60,1');

// 0.89.0: «Negocio listo por oficio» (docs/diseno/se-mantiene-solo.md §5): elegirlo, ver qué trae, aplicarlo y deshacerlo.
Route::get('onboarding/kits', [BusinessKitController::class, 'index']);
Route::get('onboarding/kits/{kit}', [BusinessKitController::class, 'show']);
Route::post('onboarding/kits/{kit}/apply', [BusinessKitController::class, 'apply'])->middleware('throttle:20,1');
Route::post('onboarding/kits/{kit}/undo', [BusinessKitController::class, 'undo'])->middleware('throttle:20,1');
