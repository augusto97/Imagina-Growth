<?php

use App\Domain\Messaging\Forms\Http\ChatFormController;
use Illuminate\Support\Facades\Route;

/*
 * Formularios de WhatsApp en el chat (0.52.0, modulos.md M11): agendar, cotizar y calificar con WhatsApp Flows.
 * Dentro de /api/w/{workspace} (routes/api.php).
 */

Route::get('whatsapp-forms', [ChatFormController::class, 'catalog']);
$cnv = 'cnv_[0-9A-Z]{26}';
Route::get('inbox/conversations/{conversation}/forms', [ChatFormController::class, 'options'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/forms', [ChatFormController::class, 'send'])->where('conversation', $cnv)->middleware('throttle:20,1');
