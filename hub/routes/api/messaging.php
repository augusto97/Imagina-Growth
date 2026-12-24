<?php

use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Messaging\Http\Api\ApiEmailChannelController;
use App\Domain\Messaging\Http\Api\ChannelController;
use App\Domain\Messaging\Http\Api\ChannelTokenController;
use App\Domain\Messaging\Http\Api\ChannelUsageController;
use App\Domain\Messaging\Http\Api\CheckTemplateController;
use App\Domain\Messaging\Http\Api\ContactMessagesController;
use App\Domain\Messaging\Http\Api\ImaginaWhatsLinkController;
use App\Domain\Messaging\Http\Api\MailboxController;
use App\Domain\Messaging\Http\Api\OtherAssistantController;
use App\Domain\Messaging\Http\Api\SmsChannelController;
use App\Domain\Messaging\Http\Api\SocialChannelController;
use App\Domain\Messaging\Http\Api\SuppressionController;
use App\Domain\Messaging\Http\Api\WaTemplateController;
use Illuminate\Support\Facades\Route;

// M07: canales, plantillas de WhatsApp, supresión y mensajes del contacto (incluido en /api/w/{workspace}).
Route::get('channels', [ChannelController::class, 'index']);
Route::post('channels/email', [ChannelController::class, 'storeEmail']);
Route::post('channels/whatsapp/manual', [ChannelController::class, 'whatsappManual']);
Route::post('channels/whatsapp/zender', [ChannelController::class, 'zender']);
Route::post('channels/whatsapp/imagina-whats/authorize', [ChannelController::class, 'imaginaWhatsAuthorize'])->middleware('throttle:20,1');
Route::post('channels/whatsapp/imagina-whats/check', [ChannelController::class, 'imaginaWhatsCheck']);
Route::post('channels/whatsapp/imagina-whats', [ChannelController::class, 'imaginaWhats']);
Route::post('channels/sms/twilio', [ChannelController::class, 'twilio']);
// 0.58.0 SMS
Route::post('channels/sms/infobip', [SmsChannelController::class, 'infobip'])->middleware('throttle:20,1');
Route::post('channels/sms/bulkgate', [SmsChannelController::class, 'bulkgate'])->middleware('throttle:20,1');
// 0.67.0 (auditoría C4/D2): «Regenerar la URL» del aviso de Infobip o BulkGate.
Route::post('channels/{channel}/webhook-token', [SmsChannelController::class, 'rotateWebhookToken'])->middleware('throttle:10,1,igr-sms-webhook-token');
Route::post('channels/messenger', [SocialChannelController::class, 'messenger']);
Route::post('channels/instagram', [SocialChannelController::class, 'instagram']);
Route::get('channels/{channel}/dns', [ChannelController::class, 'dns']);
Route::post('channels/{channel}/sync', [ChannelController::class, 'sync']);
// 0.77.0: «Cambiar token» de WhatsApp, Messenger o Instagram conectados a mano.
Route::post('channels/{channel}/token', ChannelTokenController::class)->middleware('throttle:20,1,igr-channel-token');
// Volver a vincular el celular de Imagina Whats (0.77.0): la ventana pregunta cada tres segundos.
Route::post('channels/{channel}/relink', [ImaginaWhatsLinkController::class, 'start'])->middleware('throttle:10,1,igr-channel-relink');
Route::get('channels/{channel}/relink', [ImaginaWhatsLinkController::class, 'show'])->middleware('throttle:40,1,igr-channel-relink-poll');
Route::post('channels/{channel}/imagina-whats-webhook', [ChannelController::class, 'imaginaWhatsWebhook'])->middleware('throttle:20,1');
// Zender: el secreto del aviso que genera Zender y el dueño pega aquí (revisión 2026-12).
Route::post('channels/{channel}/zender-webhook', [ChannelController::class, 'zenderWebhook'])->middleware('throttle:20,1');
Route::post('channels/{channel}/test', [ChannelController::class, 'test']);
Route::patch('channels/{channel}', [ChannelController::class, 'update']);
// 0.87.0: «No avisarme más» de otro asistente que contesta en el número.
Route::post('channels/{channel}/other-assistant', OtherAssistantController::class);
Route::delete('channels/{channel}', [ChannelController::class, 'destroy']);
Route::get('channels/{channel}/usage', ChannelUsageController::class);
// 0.58.0 correo: Brevo, Mailgun, Postmark, Resend o SendGrid con la cuenta propia del cliente.
Route::post('channels/email/api', [ApiEmailChannelController::class, 'store'])->middleware('throttle:20,1');
Route::post('channels/{channel}/webhook-secret', [ApiEmailChannelController::class, 'webhookSecret'])->middleware('throttle:20,1');

// 0.96.0: las direcciones que reciben correos («Recibir correos aquí»). Quitarla es `DELETE channels/{account_id}`; la pantalla de conectar
// pregunta cada tres segundos si ya llegó el código de Gmail o el correo de prueba.
Route::get('mailboxes', [MailboxController::class, 'index']);
Route::post('mailboxes', [MailboxController::class, 'store'])->middleware(['throttle:20,1,igr-mailbox', RequirePlanModule::class.':inbox']);
Route::post('mailboxes/check', [MailboxController::class, 'check'])->middleware('throttle:30,1,igr-mailbox-check');
Route::patch('mailboxes/{mailbox}', [MailboxController::class, 'update'])->middleware('throttle:30,1,igr-mailbox-edit');
Route::get('mailboxes/{mailbox}/live', [MailboxController::class, 'live'])->middleware('throttle:60,1,igr-mailbox-live');
Route::post('mailboxes/{mailbox}/confirmed', [MailboxController::class, 'confirmed']);

Route::get('wa-templates', [WaTemplateController::class, 'index']);
Route::post('wa-templates', [WaTemplateController::class, 'store']);
// 0.90.0: el mensaje con el código para comprobar quién es en el chat de la web (lo escribe Meta).
Route::post('wa-templates/check-code', CheckTemplateController::class)->middleware('throttle:10,1');
Route::put('wa-templates/{template}', [WaTemplateController::class, 'update']);
Route::delete('wa-templates/{template}', [WaTemplateController::class, 'destroy']);

Route::get('suppressions', [SuppressionController::class, 'index']);
Route::post('suppressions', [SuppressionController::class, 'store']);
Route::post('suppressions/registry', [SuppressionController::class, 'registry']);
Route::delete('suppressions/{suppression}', [SuppressionController::class, 'destroy'])->whereNumber('suppression');

Route::get('contacts/{contact}/messages', ContactMessagesController::class);
