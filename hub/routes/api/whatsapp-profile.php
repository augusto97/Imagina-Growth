<?php

use App\Domain\Messaging\Http\Api\WhatsAppProfileController;
use Illuminate\Support\Facades\Route;

// 0.32.0, C11: perfil de WhatsApp Business y preguntas sugeridas de un número oficial (incluido en /api/w/{workspace}).
Route::get('channels/{channel}/whatsapp-profile', [WhatsAppProfileController::class, 'show']);
Route::put('channels/{channel}/whatsapp-profile', [WhatsAppProfileController::class, 'update']);
Route::post('channels/{channel}/whatsapp-profile/photo', [WhatsAppProfileController::class, 'photo']);
