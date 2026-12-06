<?php

use App\Domain\Messaging\Http\Public\WebChatController;
use Illuminate\Support\Facades\Route;

/*
 * Chat de la web (0.21.0, docs/diseno/chat-web.md §4): el navegador envía, consulta y deja su WhatsApp o correo. El
 * OPTIONS de CORS de /p/* vive en routes/ingest.php.
 */

Route::post('p/{publicKey}/chat/messages', [WebChatController::class, 'send']);
Route::get('p/{publicKey}/chat/messages', [WebChatController::class, 'poll']);
Route::post('p/{publicKey}/chat/contact', [WebChatController::class, 'contact']);
// «🔊 Escuchar» (0.24.0, docs/diseno/voz.md §3.4).
Route::get('p/{publicKey}/chat/messages/{messageId}/audio', [WebChatController::class, 'audio'])->where('messageId', '[A-Za-z0-9_]{1,40}');
