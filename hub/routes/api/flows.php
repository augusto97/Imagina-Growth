<?php

use App\Domain\Flows\Http\FlowController;
use App\Domain\Flows\Http\FlowHealthController;
use App\Domain\Flows\Http\FlowPublishController;
use App\Domain\Flows\Http\FlowSuggestionController;
use Illuminate\Support\Facades\Route;

/*
 * Flujos (modulos.md M09). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('flows', [FlowController::class, 'index']);
Route::post('flows', [FlowController::class, 'store']);
Route::get('flows/options', [FlowController::class, 'options']);
Route::get('flows/archived', [FlowController::class, 'archived']);
Route::get('flows/library', [FlowController::class, 'library']);
Route::get('flows/library/{key}', [FlowController::class, 'libraryShow'])->where('key', '[a-z_]+');
Route::post('flows/library/{key}', [FlowController::class, 'fromLibrary'])->where('key', '[a-z_]+');
Route::get('flows/suggestion', [FlowSuggestionController::class, 'index']);
Route::get('flows/suggestions/{suggestion}', [FlowSuggestionController::class, 'show']);
Route::post('flows/suggestions/{suggestion}/{decision}', [FlowSuggestionController::class, 'decide'])->where('decision', 'apply|draft|dismiss|revert|keep|close');
Route::get('flows/{flow}', [FlowController::class, 'show']);
Route::patch('flows/{flow}', [FlowController::class, 'update']);
Route::delete('flows/{flow}', [FlowController::class, 'destroy']);
Route::post('flows/{flow}/duplicate', [FlowController::class, 'duplicate']);
Route::post('flows/{flow}/check', [FlowPublishController::class, 'check'])->middleware('throttle:120,1,igr-flow-check');
Route::post('flows/{flow}/publish', [FlowPublishController::class, 'publish']);
Route::post('flows/{flow}/{action}', [FlowPublishController::class, 'status'])->where('action', 'activate|pause|archive|unarchive');
Route::post('flows/{flow}/restore/{version}', [FlowController::class, 'restore']);
Route::post('flows/{flow}/webhook-token', [FlowController::class, 'rotateWebhookToken'])->middleware('throttle:10,1,igr-flow-webhook-token');
Route::get('flows/{flow}/versions/{version}', [FlowController::class, 'version']);
Route::get('flows/{flow}/entry', [FlowPublishController::class, 'entry']);
Route::get('flows/{flow}/already', [FlowPublishController::class, 'already']); // «43 ya están así», uno por uno (0.93.0)
Route::get('flows/{flow}/analytics', [FlowController::class, 'analytics']);
Route::get('flows/{flow}/runs', [FlowController::class, 'runs']);
Route::post('flows/{flow}/test', [FlowController::class, 'test'])->middleware('throttle:20,1');
Route::post('flows/{flow}/enroll', [FlowController::class, 'enroll']);
Route::post('flows/{flow}/health/accept', [FlowHealthController::class, 'accept']);
