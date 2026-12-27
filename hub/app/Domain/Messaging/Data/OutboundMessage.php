<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Data;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use Carbon\CarbonImmutable;

/**
 * Un mensaje por enviar (hub/CLAUDE.md §8). Lo arman los flujos, las campañas y
 * los avisos del sistema; lo procesa MessageDispatcher.
 *
 * - `idempotencyKey` es obligatorio para flujos y campañas: `run:{run_id}:{node_id}:{attempt}`
 *   o `campaign:{campaign_id}:{contact_id}`. Con la misma clave nunca se envía dos veces.
 * - `context` son los datos de la plantilla además del contacto: `carrito`, `cupon`,
 *   `pedido`, `enlaces`… (los nombres de RenderContext::VARIABLES).
 * - `to`: destino explícito (correo o E.164) para avisos al equipo y el modo prueba;
 *   con `to` no se mira el consentimiento del contacto, pero sí la ventana legal.
 * - `secret` (0.90.0): lo que va donde el contenido trae `SecretText::MASK` y no se guarda en `messages`; vale `secretSeconds`.
 * - `withoutCoupon` (0.94.0): el tipo del cupón que no se le dio a esta persona porque compra sin descuento. El correo, el SMS o el
 *   WhatsApp de solo texto sale sin lo que habla de él (`WithoutCoupon`).
 * - `chatWhenOpen` (0.94.0): si al salir la persona tiene el chat abierto, esta plantilla de WhatsApp sale como mensaje del chat
 *   (`OpenChatMessage`), que cuesta menos.
 */
final class OutboundMessage
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly ?string $contactId,
        public readonly Channel $channel,
        public readonly MessageKind $kind,
        public readonly string $sourceType,             // flow | campaign | inbox | api | system
        public readonly ?string $sourceId = null,
        public readonly ?string $templateId = null,
        public readonly array $context = [],
        public readonly ?string $idempotencyKey = null,
        public readonly ?string $channelAccountId = null, // null: la cuenta por defecto del canal; con una plantilla de WhatsApp, la del último chat (`WhatsAppSender`)
        public readonly ?string $flowId = null,
        public readonly ?string $campaignId = null,
        public readonly ?string $to = null,
        public readonly bool $isTest = false,
        public readonly ?CarbonImmutable $notBefore = null,
        public readonly bool $humanAgent = false, // Fase 5: respuesta escrita por una persona de la bandeja (HUMAN_AGENT de Messenger e Instagram)
        public readonly ?string $secret = null,
        public readonly int $secretSeconds = 600,
        public readonly bool $reminder = false, // 0.93.0: una automatización recuerda un pago; aunque sea un aviso, sin baja y en horario legal (`Flows\Support\MoneyReminder`)
        public readonly ?CarbonImmutable $writtenAt = null, // 0.88.0: la hora del clic, si esperó unos segundos por si lo deshacían (`HeldSends`); con ella queda en el chat
        public readonly ?string $withoutCoupon = null,
        public readonly bool $chatWhenOpen = false,
        public readonly ?string $conversationId = null, // 0.96.0: el chat, si no lo dice `sourceId`. Una persona puede tener varios en una dirección de correo: uno por hilo
    ) {}

    /** De qué chat es, si es de uno: lo que manda la bandeja (`inbox`) lleva su ID en `sourceId`. */
    public function chatId(): ?string
    {
        return $this->conversationId ?? ($this->sourceType === 'inbox' ? $this->sourceId : null);
    }
}
