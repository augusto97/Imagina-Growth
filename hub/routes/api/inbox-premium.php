<?php

use App\Domain\Inbox\Premium\Http\InboxPremiumController;
use Illuminate\Support\Facades\Route;

/*
 * Bandeja y perfil premium (0.19.0, competencia-experiencia.md §3; inteligencia.md §6.15): «Mejorar» en el editor,
 * resumen de chats largos, datos propuestos desde el chat, destacados con su resumen de 3 líneas y «Deshacer».
 * Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
$ct = 'ct_[0-9A-Z]{26}';
Route::post('inbox/conversations/{conversation}/improve', [InboxPremiumController::class, 'improve'])->where('conversation', $cnv)->middleware('throttle:30,1');
Route::get('inbox/conversations/{conversation}/recap', [InboxPremiumController::class, 'recap'])->where('conversation', $cnv);
Route::get('inbox/conversations/{conversation}/contact-suggestions', [InboxPremiumController::class, 'suggestions'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/contact-suggestions', [InboxPremiumController::class, 'applySuggestion'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/contact-suggestions/dismiss', [InboxPremiumController::class, 'dismissSuggestion'])->where('conversation', $cnv);
Route::get('inbox/conversations/{conversation}/highlights', [InboxPremiumController::class, 'chatHighlights'])->where('conversation', $cnv);
Route::match(['get', 'post'], 'inbox/conversations/{conversation}/contact-recap', [InboxPremiumController::class, 'chatContactRecap'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/undo', [InboxPremiumController::class, 'undo'])->where('conversation', $cnv)->middleware('throttle:60,1');
Route::get('contacts/{contact}/highlights', [InboxPremiumController::class, 'highlights'])->where('contact', $ct);
Route::match(['get', 'post'], 'contacts/{contact}/recap', [InboxPremiumController::class, 'contactRecap'])->where('contact', $ct);
