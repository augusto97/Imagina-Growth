<?php

use App\Domain\Inbox\Http\ChatIdentityController;
use App\Domain\Inbox\Http\ChatTaskController;
use App\Domain\Inbox\Http\QuestionSetController;
use Illuminate\Support\Facades\Route;

/*
 * Las acciones del chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §11): qué se puede hacer en un chat, iniciar y
 * detener «Agendar una cita» o «Pedir datos», y las preguntas del equipo. Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
$qs = 'qs_[0-9A-Z]{26}';
Route::get('inbox/conversations/{conversation}/actions', [ChatTaskController::class, 'actions'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/tasks', [ChatTaskController::class, 'store'])->where('conversation', $cnv)->middleware('throttle:20,1');
Route::post('inbox/conversations/{conversation}/tasks/{task}/stop', [ChatTaskController::class, 'stop'])->where(['conversation' => $cnv, 'task' => 'ctk_[0-9A-Z]{26}']);
Route::get('inbox/question-sets', [QuestionSetController::class, 'index']);
Route::post('inbox/question-sets', [QuestionSetController::class, 'store']);
Route::patch('inbox/question-sets/{set}', [QuestionSetController::class, 'update'])->where('set', $qs);
Route::delete('inbox/question-sets/{set}', [QuestionSetController::class, 'destroy'])->where('set', $qs);
// «Comprobar quién es» en el chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6).
Route::post('inbox/conversations/{conversation}/identity', [ChatIdentityController::class, 'store'])->where('conversation', $cnv)->middleware('throttle:20,1');
