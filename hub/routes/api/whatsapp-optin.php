<?php

use App\Domain\Capture\Http\TeamOptInController;
use Illuminate\Support\Facades\Route;

/*
 * «Pedir permiso» de promociones por WhatsApp desde el perfil y la bandeja (0.33.0, K12; TeamOptIn).
 * Dentro de /api/w/{workspace} (routes/api.php).
 */

$cnv = 'cnv_[0-9A-Z]{26}';
$ct = 'ct_[0-9A-Z]{26}';

Route::get('contacts/{contact}/whatsapp-optin', [TeamOptInController::class, 'contactState'])->where('contact', $ct);
Route::post('contacts/{contact}/whatsapp-optin', [TeamOptInController::class, 'contactAsk'])->where('contact', $ct)->middleware('throttle:20,1');
Route::get('inbox/conversations/{conversation}/whatsapp-optin', [TeamOptInController::class, 'conversationState'])->where('conversation', $cnv);
Route::post('inbox/conversations/{conversation}/whatsapp-optin', [TeamOptInController::class, 'conversationAsk'])->where('conversation', $cnv)->middleware('throttle:20,1');
