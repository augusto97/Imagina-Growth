<?php

use App\Domain\Messaging\Comments\Http\CommentAiController;
use App\Domain\Messaging\Comments\Http\CommentInboxController;
use App\Domain\Messaging\Comments\Http\CommentStyleController;
use Illuminate\Support\Facades\Route;

/*
 * «Comentarios» de Instagram y Facebook (0.53.0, modulos.md M11) y las preguntas sugeridas de Messenger e Instagram.
 * La IA responde los comentarios (0.65.0): sus ajustes por cuenta y «Descartar» lo que propuso. Desde la 0.86.0, cómo habla y lo
 * de todas las cuentas van juntos en `inbox/comments/ai`, con «Pruébala» y «Usar como ejemplo» (docs/diseno/comentarios-ia.md §6);
 * `channels/{cha}/comment-ai` queda para un panel que siga abierto.
 * Dentro de /api/w/{workspace} (routes/api.php).
 */

$smc = 'smc_[0-9A-Z]{26}';
$cha = 'cha_[0-9A-Z]{26}';
Route::get('inbox/comments', [CommentInboxController::class, 'index']);
Route::get('inbox/comments/ai', [CommentStyleController::class, 'show']);
Route::put('inbox/comments/ai', [CommentStyleController::class, 'update'])->middleware('throttle:30,1');
Route::post('inbox/comments/ai/try', [CommentStyleController::class, 'try'])->middleware('throttle:20,1');
Route::post('inbox/comments/accounts/{account}/subscribe', [CommentInboxController::class, 'subscribe'])->where('account', $cha);
Route::post('inbox/comments/{comment}/reply', [CommentInboxController::class, 'reply'])->where('comment', $smc)->middleware('throttle:60,1');
Route::post('inbox/comments/{comment}/private', [CommentInboxController::class, 'private'])->where('comment', $smc)->middleware('throttle:60,1');
Route::post('inbox/comments/{comment}/hide', [CommentInboxController::class, 'hide'])->where('comment', $smc)->middleware('throttle:60,1');
Route::post('inbox/comments/{comment}/status', [CommentInboxController::class, 'status'])->where('comment', $smc);
Route::post('inbox/comments/{comment}/draft', [CommentInboxController::class, 'draft'])->where('comment', $smc)->middleware('throttle:20,1');
Route::post('inbox/comments/{comment}/ai/dismiss', [CommentInboxController::class, 'dismissAi'])->where('comment', $smc)->middleware('throttle:60,1');
Route::post('inbox/comments/{comment}/example', [CommentStyleController::class, 'example'])->where('comment', $smc)->middleware('throttle:30,1');
Route::get('channels/{channel}/comment-ai', [CommentAiController::class, 'show'])->where('channel', $cha);
Route::put('channels/{channel}/comment-ai', [CommentAiController::class, 'update'])->where('channel', $cha);
Route::get('channels/{channel}/ice-breakers', [CommentInboxController::class, 'iceBreakers'])->where('channel', $cha);
Route::put('channels/{channel}/ice-breakers', [CommentInboxController::class, 'saveIceBreakers'])->where('channel', $cha);
