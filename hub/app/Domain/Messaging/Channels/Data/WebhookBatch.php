<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

/**
 * Todo lo que trae un webhook. `account` ayuda cuando el proveedor manda un solo
 * webhook para varias cuentas (Meta: phone_number_id en cada cambio).
 *
 * Coexistencia de WhatsApp (lote 4): `echoes` (lo que el negocio escribe desde la app del celular), `history` (el
 * historial copiado al conectar, por partes), `historyMedia` (los adjuntos de las dos últimas semanas del historial),
 * `contacts` (la libreta de la app) y `accountUpdates` (Meta quitó el número o la cuenta, o lo está reconectando; `at` es
 * la hora del aviso). Desde la 0.77.0 también cuando la restringe o la suspende: `blocks` es lo que no puede hacer y hasta
 * cuándo (`WhatsAppRestriction`) y `ban`, si la suspendió o la devolvió.
 *
 * `optOuts`: personas que se dieron de baja en el proveedor (Imagina Whats `contact.unsubscribed`): se revoca su
 * marketing de WhatsApp en el hub.
 *
 * `emailOptOuts`: personas que se dieron de baja del correo en el proveedor (Postmark `SubscriptionChange`: su enlace de
 * baja o el botón del buzón en un stream de Broadcast; SendGrid y Mailgun, cuando no envían un correo por eso): se revoca su marketing por correo en el hub. Solo bajas, nunca
 * una reactivación.
 *
 * `preferences`: la persona detuvo (`stop`) o reanudó (`resume`) el marketing de la empresa desde WhatsApp (Meta
 * `user_preferences`, 0.45.0; `Messaging\Support\MetaMarketingPreference`).
 *
 * `calls`: llamadas de WhatsApp de un número oficial (0.35.0): `connect` y `terminate` (docs/diseno/llamadas-whatsapp.md);
 * desde la 0.36.0 también los avances (`status`) de las que hace el negocio. `callPermissions`: la respuesta de una
 * persona al permiso para llamarla.
 *
 * `userChanges` (0.69.9): la persona cambió su número o su BSUID de WhatsApp (mensaje `system`).
 */
final class WebhookBatch
{
    /**
     * @param  list<array{account: string|null, update: StatusUpdate}>  $statuses
     * @param  list<array{account: string|null, message: InboundMessage}>  $inbound
     * @param  list<array{account: string|null, meta_template_id: string|null, name: string|null, language: string|null, status: string|null, reason: string|false|null, category: string|null, quality: string|null, refresh: bool}>  $templates
     * @param  list<array{account: string|null, quality: string|null, tier: string|null, display_phone_number?: string|null}>  $quality
     * @param  list<array{account: string|null, message: BusinessAppMessage}>  $echoes
     * @param  list<array{account: string|null, phase: int|null, chunk: int|null, progress: int|null, declined: bool, messages: list<BusinessAppMessage>}>  $history
     * @param  list<array{account: string|null, message: BusinessAppMessage}>  $historyMedia
     * @param  list<array{account: string|null, contacts: list<array{phone: string|null, user_id: string|null, full_name: string|null, first_name: string|null, action: string}>}>  $contacts
     * @param  list<array{waba: string, event: string, reason: string|null, at: int|null, blocks?: array<string, int|null>, ban?: string|null}>  $accountUpdates
     * @param  list<array{account: string|null, phone: string}>  $optOuts
     * @param  list<array{account: string|null, call: CallEvent}>  $calls
     * @param  list<array{account: string|null, reply: CallPermissionReply}>  $callPermissions
     * @param  list<array{account: string|null, phone: string|null, user_id: string|null, value: 'stop'|'resume', at: int|null}>  $preferences
     * @param  list<array{account: string|null, old_phone: string|null, new_phone: string|null, old_user_id: string|null, user_id: string|null}>  $userChanges
     * @param  list<array{email: string, provider_message_id: string|null}>  $emailOptOuts
     */
    public function __construct(
        public array $statuses = [],
        public array $inbound = [],
        public array $templates = [],
        public array $quality = [],
        public ?string $challenge = null,
        public array $echoes = [],
        public array $history = [],
        public array $historyMedia = [],
        public array $contacts = [],
        public array $accountUpdates = [],
        public array $optOuts = [],
        public array $calls = [],
        public array $callPermissions = [],
        public array $preferences = [],
        public array $userChanges = [],
        public array $emailOptOuts = [],
    ) {}
}
