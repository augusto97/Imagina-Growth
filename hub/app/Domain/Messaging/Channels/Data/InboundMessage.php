<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Data;

use Carbon\CarbonImmutable;

/**
 * Mensaje entrante de WhatsApp o SMS. Una reacción (`type = reaction`, 0.10.2) lleva el emoji en `text` (vacío si la
 * quitó) y el mensaje al que reaccionó en `contextMessageId`. `text` solo se usa en memoria (palabras de
 * baja, token `wa_ref`): nunca se guarda en ClickHouse.
 */
final class InboundMessage
{
    public function __construct(
        public readonly string $from,                  // E.164 (vacío si WhatsApp solo trae el BSUID); en Messenger e Instagram, el PSID o IGSID
        public readonly string $providerMessageId,
        public readonly string $type,                  // text | button | interactive | image | …
        public readonly CarbonImmutable $at,
        public readonly ?string $text = null,
        public readonly ?string $buttonPayload = null,
        public readonly ?string $contextMessageId = null, // el mensaje al que responde (wamid)
        public readonly ?string $ctwaClid = null,
        public readonly ?string $referralSourceType = null,
        public readonly ?string $referralSourceId = null,
        public readonly ?string $profileName = null,
        public readonly ?string $recipientId = null,   // phone_number_id o número que recibió
        public readonly ?string $mediaId = null,       // Fase 4: id del adjunto en el proveedor (imagen, audio, video, documento, sticker)
        public readonly ?string $mediaMime = null,
        public readonly ?string $caption = null,       // texto que acompaña al adjunto
        public readonly ?string $mediaUrl = null,      // Fase 5: Messenger e Instagram mandan la URL del adjunto (caduca), no un id
        /** @var array<string, mixed>|null Ubicación compartida (0.10.2, `SharedContent::location`). */
        public readonly ?array $location = null,
        /** @var list<array<string, mixed>>|null Tarjetas de contacto (0.10.2, `SharedContent::contacts`). */
        public readonly ?array $contacts = null,
        /** La transcripción de una nota de voz que ya trae el proveedor (Imagina Whats; 0.16.0, `MediaUnderstanding`). */
        public readonly ?string $transcript = null,
        /**
         * @var array<string, mixed>|null La respuesta de un formulario de WhatsApp (0.52.0, `nfm_reply`): el
         *                                `response_json` ya leído, con su `flow_token`. Solo en memoria hasta
         *                                `ChatFormReplies`, que la guarda cifrada.
         */
        public readonly ?array $formReply = null,
        /** El BSUID de WhatsApp (0.69.9, `from_user_id`): viene siempre; `from` falta si la persona solo usa nombre de usuario. */
        public readonly ?string $userId = null,
        /**
         * Messenger e Instagram (0.69.9, `entry[].standby`): el chat lo controla otra app (la bandeja de Meta Business
         * Suite o su agente de IA). Llega a la bandeja para que el equipo lo vea, pero ni la IA ni la respuesta
         * automática contestan: Meta no deja enviar mientras no se tenga el control.
         */
        public readonly bool $standby = false,
        /** El nombre del archivo de un documento (0.77.0): el aviso del celular dice «Documento: cotización.pdf». */
        public readonly ?string $mediaName = null,
        /** @var array<string, mixed>|null El pedido del catálogo de WhatsApp (0.80.0, `SharedContent::order`). */
        public readonly ?array $order = null,
        /** @var array<string, mixed>|null El anuncio del que llegó: título, texto, enlace e imagen (0.80.0, `SharedContent::ad`). */
        public readonly ?array $ad = null,
        /** De quién es el mensaje citado (0.79.0): `business` o `customer`. Sirve cuando ese mensaje no está en la bandeja. */
        public readonly ?string $contextFrom = null,
    ) {}

    /** El mismo mensaje con la opción elegida (una respuesta escrita a opciones numeradas, NumberedOptions). */
    public function withButtonPayload(string $payload): self
    {
        return new self($this->from, $this->providerMessageId, $this->type, $this->at, $this->text, $payload, $this->contextMessageId,
            $this->ctwaClid, $this->referralSourceType, $this->referralSourceId, $this->profileName, $this->recipientId,
            $this->mediaId, $this->mediaMime, $this->caption, $this->mediaUrl, $this->location, $this->contacts, $this->transcript, $this->formReply, $this->userId,
            $this->standby, $this->mediaName, $this->order, $this->ad, $this->contextFrom);
    }

    /**
     * El mismo mensaje con el origen de un `referral` que llegó solo (0.69.9): un anuncio, un enlace m.me o ig.me o
     * un botón del sitio en un chat que ya existía. Se atribuye al primer mensaje que escribe después.
     *
     * @param  array<string, mixed>|null  $ad
     */
    public function withReferral(string $sourceType, ?string $sourceId, ?array $ad = null): self
    {
        return new self($this->from, $this->providerMessageId, $this->type, $this->at, $this->text, $this->buttonPayload, $this->contextMessageId,
            $this->ctwaClid, $sourceType, $sourceId, $this->profileName, $this->recipientId,
            $this->mediaId, $this->mediaMime, $this->caption, $this->mediaUrl, $this->location, $this->contacts, $this->transcript, $this->formReply, $this->userId,
            $this->standby, $this->mediaName, $this->order, $ad ?? $this->ad, $this->contextFrom);
    }

    /** El mismo mensaje con otro texto y otra opción (la respuesta de un formulario ya traducida, 0.52.0). */
    public function withText(?string $text, ?string $payload): self
    {
        return new self($this->from, $this->providerMessageId, $this->type, $this->at, $text, $payload, $this->contextMessageId,
            $this->ctwaClid, $this->referralSourceType, $this->referralSourceId, $this->profileName, $this->recipientId,
            $this->mediaId, $this->mediaMime, $this->caption, $this->mediaUrl, $this->location, $this->contacts, $this->transcript, $this->formReply, $this->userId,
            $this->standby, $this->mediaName, $this->order, $this->ad, $this->contextFrom);
    }
}
