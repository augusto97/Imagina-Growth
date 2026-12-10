<?php

use App\Domain\Messaging\Http\Public\WebChatController;
use Illuminate\Support\Facades\Route;

/*
 * Chat de la web (0.21.0, docs/diseno/chat-web.md §4 y §7.4): el navegador envía, consulta, deja su WhatsApp o correo y
 * califica la atención al cerrar (0.26.0). El
 * OPTIONS de CORS de /p/* vive en routes/ingest.php.
 */

Route::post('p/{publicKey}/chat/messages', [WebChatController::class, 'send']);
Route::get('p/{publicKey}/chat/messages', [WebChatController::class, 'poll']);
Route::post('p/{publicKey}/chat/contact', [WebChatController::class, 'contact']);
Route::post('p/{publicKey}/chat/rating', [WebChatController::class, 'rate']);
