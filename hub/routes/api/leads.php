<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Services\Leads\Http\LeadAsksController;
use App\Domain\Services\Leads\Http\LeadBulkController;
use App\Domain\Services\Leads\Http\LeadController;
use App\Domain\Services\Leads\Http\LeadFileController;
use App\Domain\Services\Leads\Http\LeadFunnelController;
use App\Domain\Services\Leads\Http\LeadImportController;
use App\Domain\Services\Leads\Http\LeadKpiController;
use App\Domain\Services\Leads\Http\LeadLostController;
use App\Domain\Services\Leads\Http\LeadOutcomeController;
use App\Domain\Services\Leads\Http\LeadQualificationController;
use App\Domain\Services\Leads\Http\LeadReviewController;
use App\Domain\Services\Leads\Http\LeadSettingsController;
use App\Domain\Services\Leads\Http\LeadStageRulesController;
use App\Domain\Services\Leads\Http\LeadTaskController;
use App\Domain\Services\Leads\Http\SalesTeamController;
use App\Domain\Services\Leads\Http\TodayController;
use Illuminate\Support\Facades\Route;

/*
 * Leads (M18). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('leads', [LeadController::class, 'index']);
Route::post('leads', [LeadController::class, 'store'])->middleware(['throttle:60,1', RequirePlanModule::class.':services']);
// Exportar y cambiar varios a la vez (0.78.0).
Route::get('leads/export', [LeadBulkController::class, 'export'])->middleware('throttle:20,1');
Route::post('leads/bulk', [LeadBulkController::class, 'update'])->middleware('throttle:30,1');
Route::get('leads/board', [LeadController::class, 'board']);
Route::get('leads/kpis', LeadKpiController::class);
Route::get('leads/funnel', LeadFunnelController::class);
Route::get('leads/team', [LeadController::class, 'team']);
Route::get('leads/team-report', [SalesTeamController::class, 'report']);
Route::get('leads/pace', [SalesTeamController::class, 'pace']);
// «Hoy», el asistente del vendedor: lista del día, mensaje sugerido, enviar, hecho y posponer.
// Revisar lo que sale de los chats (lote 0.4.2): por confirmar y leads que podrían no serlo.
Route::get('leads/review', [LeadReviewController::class, 'index']);
Route::post('leads/review/confirm', [LeadReviewController::class, 'confirm'])->middleware('throttle:60,1');
Route::post('leads/review/dismiss', [LeadReviewController::class, 'dismiss'])->middleware('throttle:30,1');
Route::get('leads/today', [TodayController::class, 'index']);
Route::post('leads/today/suggest', [TodayController::class, 'suggest'])->middleware('throttle:60,1');
Route::post('leads/today/send', [TodayController::class, 'send'])->middleware('throttle:60,1');
Route::post('leads/today/done', [TodayController::class, 'done']);
Route::post('leads/today/snooze', [TodayController::class, 'snooze']);
// Los archivos de la venta (0.92.0): del chat o subidos.
Route::post('leads/files/from-chat', [LeadFileController::class, 'fromChat'])->middleware('throttle:60,1');
Route::get('leads/files/{file}', [LeadFileController::class, 'show'])->where('file', 'lfi_[0-9A-Z]{26}');
Route::delete('leads/files/{file}', [LeadFileController::class, 'destroy'])->where('file', 'lfi_[0-9A-Z]{26}');
Route::get('leads/{lead}/files', [LeadFileController::class, 'index'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::post('leads/{lead}/files', [LeadFileController::class, 'store'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:30,1');
// «¿Cómo te fue?» al terminar una tarea o una llamada (0.92.0).
Route::get('leads/outcome', [LeadOutcomeController::class, 'show']);
Route::post('leads/outcome', [LeadOutcomeController::class, 'store'])->middleware('throttle:120,1');
Route::patch('leads/tasks/{task}', [LeadTaskController::class, 'update'])->where('task', 'ltk_[0-9A-Z]{26}');
Route::get('leads/qualification', [LeadQualificationController::class, 'index']);
Route::post('leads/qualification', [LeadQualificationController::class, 'store']);
Route::put('leads/qualification/{set}', [LeadQualificationController::class, 'update'])->where('set', 'lqs_[0-9A-Z]{26}');
Route::delete('leads/qualification/{set}', [LeadQualificationController::class, 'destroy'])->where('set', 'lqs_[0-9A-Z]{26}');
Route::get('leads/settings', [LeadSettingsController::class, 'show']);
Route::put('leads/settings', [LeadSettingsController::class, 'update']);
Route::post('leads/sellers', [LeadSettingsController::class, 'storeSeller']);
Route::put('leads/sellers/{seller}', [LeadSettingsController::class, 'updateSeller'])->where('seller', 'lsl_[0-9A-Z]{26}');
Route::delete('leads/sellers/{seller}', [LeadSettingsController::class, 'destroySeller'])->where('seller', 'lsl_[0-9A-Z]{26}');
Route::post('leads/sellers/undo', [LeadSettingsController::class, 'undoDestroySeller'])->middleware('throttle:60,1');
Route::post('leads/pipelines', [LeadSettingsController::class, 'storePipeline']);
Route::put('leads/pipelines/{pipeline}', [LeadSettingsController::class, 'updatePipeline'])->where('pipeline', 'lpl_[0-9A-Z]{26}');
Route::delete('leads/pipelines/{pipeline}', [LeadSettingsController::class, 'destroyPipeline'])->where('pipeline', 'lpl_[0-9A-Z]{26}');
// El agente por etapa (0.46.0): lo que hace la IA en una etapa, sus preguntas, cuándo pasa a ella y cuándo está quieto.
Route::put('leads/pipelines/{pipeline}/stages/{stage}', [LeadStageRulesController::class, 'update'])->where('pipeline', 'lpl_[0-9A-Z]{26}')->where('stage', '[a-z][a-z0-9_]{0,31}');
// Los datos que pide cada etapa a quien mueve un lead (0.92.0).
Route::get('leads/asks', [LeadAsksController::class, 'index']);
Route::put('leads/pipelines/{pipeline}/asks', [LeadAsksController::class, 'update'])->where('pipeline', 'lpl_[0-9A-Z]{26}');
// Por qué se pierden (0.92.0): la lista de motivos, los textos viejos agrupados y el informe.
Route::get('leads/lost', [LeadLostController::class, 'report']);
Route::get('leads/lost-reasons', [LeadLostController::class, 'index']);
Route::put('leads/lost-reasons', [LeadLostController::class, 'update']);
Route::get('leads/lost-reasons/groups', [LeadLostController::class, 'groups']);
Route::post('leads/lost-reasons/groups', [LeadLostController::class, 'group'])->middleware('throttle:30,1');
Route::delete('leads/lost-reasons/groups/{batch}', [LeadLostController::class, 'ungroup'])->where('batch', '[0-9A-Z]{26}');
Route::patch('leads/{lead}/lost-reason', [LeadLostController::class, 'change'])->where('lead', 'ld_[0-9A-Z]{26}');
// «Traer mi embudo» desde otro programa (0.92.0, docs/diseno/venta-en-el-chat.md §8).
Route::prefix('leads/imports')->group(function (): void {
    $import = ['import' => 'lim_[0-9A-Z]{26}'];
    Route::get('/', [LeadImportController::class, 'index']);
    Route::get('{import}', [LeadImportController::class, 'show'])->where($import);
    Route::get('{import}/issues', [LeadImportController::class, 'issues'])->where($import)->middleware('throttle:20,1');
    Route::post('{import}/undo', [LeadImportController::class, 'undo'])->where($import)->middleware('throttle:20,1');
    Route::delete('{import}', [LeadImportController::class, 'destroy'])->where($import);
    Route::middleware(RequirePlanModule::class.':services')->group(function () use ($import): void {
        Route::post('/', [LeadImportController::class, 'store'])->middleware('throttle:20,1');
        Route::post('{import}/people', [LeadImportController::class, 'people'])->where($import)->middleware('throttle:20,1');
        Route::patch('{import}', [LeadImportController::class, 'update'])->where($import)->middleware('throttle:120,1');
        Route::post('{import}/check', [LeadImportController::class, 'check'])->where($import)->middleware('throttle:30,1');
        Route::post('{import}/start', [LeadImportController::class, 'start'])->where($import)->middleware('throttle:20,1');
    });
});
Route::get('leads/{lead}', [LeadController::class, 'show'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::patch('leads/{lead}', [LeadController::class, 'update'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::post('leads/{lead}/stage', [LeadController::class, 'stage'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::post('leads/{lead}/stage/undo', [LeadController::class, 'undoStage'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::post('leads/{lead}/not-a-lead', [LeadReviewController::class, 'notALead'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::patch('leads/{lead}/brief', [LeadController::class, 'brief'])->where('lead', 'ld_[0-9A-Z]{26}');
Route::post('leads/{lead}/tasks', [LeadTaskController::class, 'store'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:60,1');
Route::post('leads/{lead}/notes', [LeadController::class, 'note'])->where('lead', 'ld_[0-9A-Z]{26}')->middleware('throttle:60,1');
