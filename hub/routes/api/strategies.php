<?php

use App\Domain\Strategies\Http\SectionStrategyController;
use App\Domain\Strategies\Http\StrategyController;
use Illuminate\Support\Facades\Route;

/*
 * Estrategias (docs/diseno/rediseno-v2.md §6). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('strategies', [StrategyController::class, 'index']);
// Lo que le falta a cada estrategia prendida en una pantalla (0.20.0). El guion no cabe en `{key}`.
Route::get('strategies/pending-steps', [SectionStrategyController::class, 'pending']);
Route::get('strategies/{key}', [StrategyController::class, 'show'])->where('key', '[a-z_]+');
Route::post('strategies/{key}/activate', [StrategyController::class, 'activate'])->where('key', '[a-z_]+')->middleware('throttle:60,1');
Route::post('strategies/{key}/pause', [StrategyController::class, 'pause'])->where('key', '[a-z_]+')->middleware('throttle:60,1');

// Las estrategias que más ayudan en una sección y «Ahora no» (0.20.0, docs/diseno/enfoque-v3.md §2.2).
Route::get('sections/{section}/strategies', [SectionStrategyController::class, 'index'])->where('section', 'conversations|customers|automations');
Route::post('sections/{section}/strategies/{key}/dismiss', [SectionStrategyController::class, 'dismiss'])
    ->where(['section' => 'conversations|customers|automations', 'key' => '[a-z_]+'])->middleware('throttle:60,1');
Route::delete('sections/{section}/strategies/{key}/dismiss', [SectionStrategyController::class, 'undo'])
    ->where(['section' => 'conversations|customers|automations', 'key' => '[a-z_]+'])->middleware('throttle:60,1');
