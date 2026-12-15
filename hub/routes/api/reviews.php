<?php

use App\Domain\Reviews\Http\ProductQuestionController;
use App\Domain\Reviews\Http\ReviewController;
use App\Domain\Reviews\Http\ReviewImportController;
use App\Domain\Reviews\Http\ReviewSettingsController;
use App\Domain\Surveys\Http\NpsController;
use Illuminate\Support\Facades\Route;

/*
 * Reseñas, NPS y CSAT (modulos.md M15). Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('reviews', [ReviewController::class, 'index']);
Route::get('reviews/summary', [ReviewController::class, 'summary']);
Route::get('reviews/requests', [ReviewController::class, 'requests']);
Route::get('reviews/settings', [ReviewSettingsController::class, 'show']);
Route::put('reviews/settings', [ReviewSettingsController::class, 'update']);
Route::put('reviews/google-feed', [ReviewSettingsController::class, 'googleFeed']);
Route::post('reviews/google-feed/rotate', [ReviewSettingsController::class, 'rotateGoogleFeed'])->middleware('throttle:10,1');
Route::post('reviews/imports', ReviewImportController::class)->middleware('throttle:10,1');
Route::post('reviews/bulk', [ReviewController::class, 'bulk']);
// Preguntas y respuestas de la ficha (0.56.0).
Route::get('reviews/questions', [ProductQuestionController::class, 'index']);
Route::get('reviews/questions/products', [ProductQuestionController::class, 'products']);
Route::post('reviews/questions', [ProductQuestionController::class, 'store'])->middleware('throttle:60,1');
Route::post('reviews/questions/reorder', [ProductQuestionController::class, 'reorder']);
Route::post('reviews/questions/polish', [ProductQuestionController::class, 'polish'])->middleware('throttle:20,1');
Route::put('reviews/questions/{question}', [ProductQuestionController::class, 'update'])->where('question', 'pq_[0-9A-Z]{26}');
Route::delete('reviews/questions/{question}', [ProductQuestionController::class, 'destroy'])->where('question', 'pq_[0-9A-Z]{26}');
Route::get('reviews/surveys/{kind}', [NpsController::class, 'show'])->whereIn('kind', ['nps', 'csat']);
Route::put('reviews/surveys/{kind}', [NpsController::class, 'update'])->whereIn('kind', ['nps', 'csat']);
Route::get('reviews/surveys/{kind}/report', [NpsController::class, 'report'])->whereIn('kind', ['nps', 'csat']);
Route::get('reviews/{review}', [ReviewController::class, 'show'])->where('review', 'rv_[0-9A-Z]{26}');
Route::post('reviews/{review}/approve', [ReviewController::class, 'approve'])->where('review', 'rv_[0-9A-Z]{26}');
Route::post('reviews/{review}/reject', [ReviewController::class, 'reject'])->where('review', 'rv_[0-9A-Z]{26}');
Route::put('reviews/{review}/reply', [ReviewController::class, 'reply'])->where('review', 'rv_[0-9A-Z]{26}');
Route::post('reviews/{review}/reply-draft', [ReviewController::class, 'replyDraft'])->where('review', 'rv_[0-9A-Z]{26}')->middleware('throttle:20,1');
