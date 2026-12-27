<?php

use App\Domain\Messaging\Email\ApiEmailProviders;
use App\Domain\Messaging\Http\Public\PreferenceCenterController;
use App\Domain\Messaging\Http\Public\TrackedLinkController;
use App\Domain\Messaging\Http\Public\UnsubscribeController;
use App\Domain\Messaging\Http\Webhooks\EmailWebhookController;
use App\Domain\Messaging\Http\Webhooks\ImaginaWhatsWebhookController;
use App\Domain\Messaging\Http\Webhooks\MailDoorController;
use App\Domain\Messaging\Http\Webhooks\MetaWebhookController;
use App\Domain\Messaging\Http\Webhooks\SesInboundController;
use App\Domain\Messaging\Http\Webhooks\SesWebhookController;
use App\Domain\Messaging\Http\Webhooks\SmsWebhookController;
use App\Domain\Messaging\Http\Webhooks\TwilioWebhookController;
use App\Domain\Messaging\Http\Webhooks\ZenderWebhookController;
use App\Support\Http\WebhookGuard;
use Illuminate\Support\Facades\Route;

/*
 * M07: enlaces rastreados, baja de un clic (RFC 8058), centro de preferencias y
 * webhooks de los proveedores. Sin sesión ni CSRF: los protege el token firmado
 * o la firma del proveedor (hub/CLAUDE.md §8).
 */

Route::get('c/{code}', TrackedLinkController::class)->where('code', '[A-Za-z0-9]{8,16}|[A-Za-z0-9]{64}')->middleware('throttle:240,1');
Route::get('u/{token}', [UnsubscribeController::class, 'show'])->middleware('throttle:60,1');
Route::post('u/{token}', [UnsubscribeController::class, 'store'])->middleware('throttle:60,1');
Route::get('preferencias/{token}', [PreferenceCenterController::class, 'show'])->middleware('throttle:60,1');
Route::post('preferencias/{token}', [PreferenceCenterController::class, 'update'])->middleware('throttle:60,1');

// Avisos de los proveedores (0.67.0, auditoría C2 y C3): la firma o el token se revisan antes de cualquier límite; lo
// que no pasa cuenta por red y lo bueno por cuenta (App\Support\Http\WebhookGuard). El tope del cuerpo va antes de
// Laravel (WebhookBodyLimit). La validación por GET de Meta tiene su límite por red (`igr-hook-verify`).
Route::get('webhooks/meta', [MetaWebhookController::class, 'verify'])->middleware('throttle:'.WebhookGuard::VERIFY);
Route::post('webhooks/meta', [MetaWebhookController::class, 'handle']);
Route::post('webhooks/ses', SesWebhookController::class);
// El correo que entra (0.96.0, docs/diseno/correo-que-entra.md §6): Amazon avisa que llegó uno.
Route::post('webhooks/ses/inbound', SesInboundController::class);
// Y la otra puerta: un servicio que no es Amazon (el Worker de Cloudflare) entrega el correo entero.
Route::post('webhooks/mail/{key}', MailDoorController::class)->where('key', '[A-Za-z0-9]{1,80}');
Route::post('webhooks/zender/{account}', ZenderWebhookController::class);
Route::post('webhooks/imagina-whats/{account}', ImaginaWhatsWebhookController::class);
Route::post('webhooks/twilio/{account}', TwilioWebhookController::class);
// 0.58.0 SMS: Infobip y BulkGate no firman sus avisos; la URL lleva el token de la cuenta (WebhookUrlToken). BulkGate
// manda uno por uno por GET o en lote por POST. Tope por cuenta después de revisar el token (SmsWebhookController).
Route::post('webhooks/infobip/{account}/{token}', [SmsWebhookController::class, 'infobip']);
Route::match(['get', 'post'], 'webhooks/bulkgate/{account}/{token}', [SmsWebhookController::class, 'bulkgate']);

// 0.58.0 correo: entregas, rebotes, quejas y aperturas de Brevo, Mailgun, Postmark, Resend y SendGrid (cuenta propia).
Route::post('webhooks/email/{provider}/{account}', EmailWebhookController::class)->whereIn('provider', ApiEmailProviders::ALL);
