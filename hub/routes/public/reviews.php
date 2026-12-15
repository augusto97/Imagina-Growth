<?php

use App\Domain\Reviews\Http\Public\GoogleReviewsFeedController;
use App\Domain\Reviews\Http\Public\OpenReviewController;
use App\Domain\Reviews\Http\Public\PublicReviewsController;
use App\Domain\Reviews\Http\Public\ReviewFormController;
use App\Domain\Reviews\Http\Public\ReviewMediaController;
use App\Domain\Reviews\Support\GoogleReviewsFeed;
use App\Domain\Surveys\Http\NpsPageController;
use Illuminate\Support\Facades\Route;

/*
 * M15: reseñas publicadas para los widgets (api-connector.md §8.3), el formulario
 * de reseña de 1 toque (/r/{token}), la encuesta NPS o CSAT (/r/nps/{token}) y
 * los medios de las reseñas (/r/m/…). Sin sesión ni CSRF: los protege el token
 * firmado o son públicos. «Escribir reseña» (/r/escribir/{clave}, 0.34.0, W10) es
 * público: lo protegen la trampa, la marca de tiempo, el límite por IP y la cola. El feed de reseñas para Google
 * Shopping (/feeds/google-reviews/{token}.xml, 0.56.0) lo protege el token aleatorio del espacio de trabajo.
 */

Route::get('p/{publicKey}/reviews', [PublicReviewsController::class, 'index'])->middleware('throttle:240,1');
Route::get('p/{publicKey}/reviews/badges', [PublicReviewsController::class, 'badges'])->middleware('throttle:240,1');

Route::get('r/m/{review}/{name}', ReviewMediaController::class)->name('reviews.media')->middleware('throttle:600,1')
    ->where(['review' => '[0-9A-HJKMNP-TV-Z]{26}', 'name' => '[a-z0-9]{32}(_t)?\.(jpg|mp4|mov)']);

Route::get('r/nps/{token}', [NpsPageController::class, 'show'])->middleware('throttle:60,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');
Route::post('r/nps/{token}', [NpsPageController::class, 'store'])->middleware('throttle:20,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');

Route::get('r/{token}', [ReviewFormController::class, 'show'])->middleware('throttle:60,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');
Route::post('r/{token}', [ReviewFormController::class, 'store'])->middleware('throttle:20,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');
Route::get('r/{token}/gracias', [ReviewFormController::class, 'thanks'])->middleware('throttle:60,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');
Route::post('r/{token}/compartir', [ReviewFormController::class, 'share'])->middleware('throttle:20,1')->where('token', '[A-Za-z0-9_\-]+\.[a-f0-9]{32}');

Route::get('r/escribir/{publicKey}', [OpenReviewController::class, 'show'])->middleware('throttle:60,1')->where('publicKey', 'pk_[0-9a-z]{32}');
Route::post('r/escribir/{publicKey}', [OpenReviewController::class, 'store'])->middleware('throttle:20,1')->where('publicKey', 'pk_[0-9a-z]{32}');
Route::get('r/escribir/{publicKey}/gracias', [OpenReviewController::class, 'thanks'])->middleware('throttle:60,1')->where('publicKey', 'pk_[0-9a-z]{32}');

Route::get('feeds/google-reviews/{token}.xml', GoogleReviewsFeedController::class)->middleware('throttle:30,1')->where('token', GoogleReviewsFeed::TOKEN_PATTERN);
