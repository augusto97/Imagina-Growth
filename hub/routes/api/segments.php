<?php

use App\Domain\Segments\Http\OneByOneController;
use App\Domain\Segments\Http\SegmentController;
use App\Domain\Segments\Http\SegmentOptionsController;
use Illuminate\Support\Facades\Route;

/*
 * Segmentación (modulos.md M04). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('segments', [SegmentController::class, 'index']);
Route::post('segments', [SegmentController::class, 'store']);
Route::post('segments/preview', [SegmentController::class, 'preview']);
Route::post('segments/static', [SegmentController::class, 'storeStatic']);
Route::get('segments/library', [SegmentController::class, 'library']);
Route::post('segments/library/{key}', [SegmentController::class, 'fromTemplate'])->where('key', '[a-z_]+');
Route::get('segments/options', [SegmentOptionsController::class, 'index']);
Route::get('segments/options/products', [SegmentOptionsController::class, 'products']);
Route::get('segments/options/categories', [SegmentOptionsController::class, 'categories']);
Route::get('segments/{segment}', [SegmentController::class, 'show']);
Route::patch('segments/{segment}', [SegmentController::class, 'update']);
Route::delete('segments/{segment}', [SegmentController::class, 'destroy']);
Route::post('segments/{segment}/changes', [SegmentController::class, 'changes']); // a quién mete o saca un cambio de condiciones (0.84.0)
Route::get('segments/{segment}/usage', [SegmentController::class, 'usage']); // dónde se usa (0.78.0)
Route::get('segments/{segment}/members', [SegmentController::class, 'members']);
Route::get('segments/{segment}/export', [SegmentController::class, 'export']);
Route::post('segments/{segment}/recompute', [SegmentController::class, 'recompute']);
Route::post('segments/{segment}/snapshot', [SegmentController::class, 'snapshot']);
Route::post('segments/{segment}/members/remove', [SegmentController::class, 'removeMembers'])->middleware('throttle:60,1');

// «Escribirles uno por uno» desde un grupo (0.27.0, K4): la lista por páginas, el mensaje sugerido y enviar de a uno.
Route::get('one-by-one', [OneByOneController::class, 'index']);
Route::post('one-by-one/suggest', [OneByOneController::class, 'suggest'])->middleware('throttle:60,1');
Route::post('one-by-one/send', [OneByOneController::class, 'send'])->middleware('throttle:60,1');
