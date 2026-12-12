<?php

use App\Domain\Messaging\Calls\Http\CallingController;
use App\Domain\Messaging\Calls\Http\InboxCallController;
use App\Domain\Messaging\Calls\Http\OutboundCallController;
use Illuminate\Support\Facades\Route;

// 0.35.0: llamadas de WhatsApp por la API oficial (incluido en /api/w/{workspace}; docs/diseno/llamadas-whatsapp.md).
Route::get('channels/{channel}/calling', [CallingController::class, 'show']);
Route::put('channels/{channel}/calling', [CallingController::class, 'update']);

Route::get('inbox/calls', [InboxCallController::class, 'index']);
Route::get('inbox/calls/stats', [InboxCallController::class, 'stats']);
Route::get('inbox/calls/{call}', [InboxCallController::class, 'show']);
Route::post('inbox/calls/{call}/answer', [InboxCallController::class, 'answer'])->middleware('throttle:30,1');
Route::post('inbox/calls/{call}/reject', [InboxCallController::class, 'reject'])->middleware('throttle:30,1');
Route::post('inbox/calls/{call}/hangup', [InboxCallController::class, 'hangup'])->middleware('throttle:30,1');

// 0.36.0: devolver la llamada y «¿Te podemos llamar?» desde el chat.
$cnv = 'cnv_[0-9A-Z]{26}';
Route::get('inbox/conversations/{conversation}/calling', [OutboundCallController::class, 'show'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/calls', [OutboundCallController::class, 'place'])->where('conversation', $cnv)->middleware('throttle:10,1');
Route::post('inbox/conversations/{conversation}/call-permission', [OutboundCallController::class, 'requestPermission'])->where('conversation', $cnv)->middleware('throttle:10,1');
