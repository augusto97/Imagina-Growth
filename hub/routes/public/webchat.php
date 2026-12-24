<?php

use App\Domain\Messaging\Http\Public\WebChatController;
use Illuminate\Support\Facades\Route;

/*
 * Chat de la web (0.21.0, docs/diseno/chat-web.md §4, §7.4 y §12): el navegador envía, consulta, deja su WhatsApp o correo,
 * califica la atención al cerrar (0.26.0) y comprueba quién es con un código (0.90.0). El OPTIONS de CORS de /p/* vive en
 * routes/ingest.php.
 */

Route::post('p/{publicKey}/chat/messages', [WebChatController::class, 'send']);
Route::get('p/{publicKey}/chat/messages', [WebChatController::class, 'poll']);
Route::post('p/{publicKey}/chat/contact', [WebChatController::class, 'contact']);
Route::post('p/{publicKey}/chat/rating', [WebChatController::class, 'rate']);
Route::post('p/{publicKey}/chat/check', [WebChatController::class, 'check']);
Route::post('p/{publicKey}/chat/check/code', [WebChatController::class, 'code']);
Route::post('p/{publicKey}/chat/check/end', [WebChatController::class, 'end']);
