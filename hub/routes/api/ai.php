<?php

use App\Domain\Intelligence\Ai\Features\Http\AiController;
use App\Domain\Intelligence\Ai\Keys\Http\AiPricesController;
use App\Domain\Intelligence\Ai\Keys\Http\AiSettingsController;
use Illuminate\Support\Facades\Route;

/*
 * IA del panel (M17, Fase 4): analista semanal, «Pregúntale a tus datos» y
 * resúmenes. Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('ai/usage', [AiController::class, 'usage']);
// Ajustes → IA (0.70.0): lo que incluye la plataforma, la clave propia por proveedor y qué modelo usa cada cosa.
Route::get('ai/settings', [AiSettingsController::class, 'show']);
Route::post('ai/keys', [AiSettingsController::class, 'connect'])->middleware('throttle:10,1');
Route::post('ai/keys/{provider}/check', [AiSettingsController::class, 'check'])->whereIn('provider', ['anthropic', 'openai', 'gemini', 'openrouter'])->middleware('throttle:10,1');
Route::delete('ai/keys/{provider}', [AiSettingsController::class, 'disconnect'])->whereIn('provider', ['anthropic', 'openai', 'gemini', 'openrouter']);
Route::put('ai/models', [AiSettingsController::class, 'models']);
Route::put('ai/budget', [AiSettingsController::class, 'budget']);
// Precios de los modelos (0.71.0): la lista para la calculadora y el precio propio de un modelo de OpenAI o Gemini.
Route::get('ai/prices', [AiPricesController::class, 'show']);
Route::put('ai/prices', [AiPricesController::class, 'save'])->middleware('throttle:30,1');
Route::delete('ai/prices', [AiPricesController::class, 'remove'])->middleware('throttle:30,1');
Route::get('ai/reports', [AiController::class, 'reports']);
Route::post('ai/reports/generate', [AiController::class, 'generate']);
Route::get('ai/reports/{report}', [AiController::class, 'report'])->where('report', 'air_[0-9A-Z]{26}');
Route::post('ai/reports/{report}/send', [AiController::class, 'send'])->where('report', 'air_[0-9A-Z]{26}')->middleware('throttle:10,1');
Route::get('ai/ask', [AiController::class, 'history']);
Route::post('ai/ask', [AiController::class, 'ask']);
Route::get('ai/ask/quick', [AiController::class, 'quickQuestions']);
Route::post('ai/ask/quick', [AiController::class, 'quick']);
Route::post('ai/assistant', [AiController::class, 'assistant']);
Route::get('ai/saved', [AiController::class, 'saved']);
Route::get('ai/ask/{query}/run', [AiController::class, 'run'])->where('query', 'adq_[0-9A-Z]{26}');
Route::post('ai/ask/{query}/save', [AiController::class, 'save'])->where('query', 'adq_[0-9A-Z]{26}');
Route::delete('ai/ask/{query}/saved', [AiController::class, 'unsave'])->where('query', 'adq_[0-9A-Z]{26}');
Route::get('ai/review-summary', [AiController::class, 'reviewSummary']);
Route::get('contacts/{contact}/ai-summary', [AiController::class, 'profileSummary'])->where('contact', 'ct_[0-9A-Z]{26}');
