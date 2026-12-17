<?php

use App\Domain\Flows\Http\FlowWebhookController;
use Illuminate\Support\Facades\Route;

// Webhook de entrada de un flujo (modulos.md M09, «Disparadores»): el token va en la URL.
// Topes después de revisar el token: por flujo los buenos y por red los malos (0.67.0, WebhookGuard).
Route::post('webhooks/flows/{token}', FlowWebhookController::class)->where('token', '[A-Za-z0-9_.]{1,200}');
