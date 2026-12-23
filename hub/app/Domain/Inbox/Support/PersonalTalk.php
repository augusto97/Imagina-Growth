<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Data\InboundClassification;
use App\Domain\Messaging\Models\Conversation;

/**
 * ¿La charla es personal y la IA se calla? (0.84.0, docs/inteligencia.md §6.6). Solo con una lectura segura (`CONFIDENCE`): la
 * persona está marcada como familia, equipo o proveedor, o la IA leyó el mensaje con su contexto y lo dice. Una palabra suelta
 * («mamá», «¿cómo estás?», «el sábado») la escribe cualquier cliente: la IA atiende y, si suena a familia, espera unos segundos a
 * que se termine de leer (`unread`).
 */
final class PersonalTalk
{
    public const CONFIDENCE = 0.8;

    /** Lo que espera la bienvenida cuando suena a familia y todavía no se lee con contexto. */
    public const READ_SECONDS = 15;

    public static function sure(?InboundClassification $read): bool
    {
        return $read !== null && $read->intent === 'personal' && $read->confidence >= self::CONFIDENCE;
    }

    /** Lo que guarda el chat (`intent`, `intent_confidence`) dice con seguridad que es personal. */
    public static function read(?string $intent, float|string|null $confidence): bool
    {
        return $intent === 'personal' && (float) ($confidence ?? 0) >= self::CONFIDENCE;
    }

    /** El chat quedó leído como personal. Si alguien del equipo dijo «No, es cliente», eso manda. */
    public static function inChat(Conversation $conversation): bool
    {
        return self::read($conversation->intent, $conversation->intent_confidence)
            && ($conversation->contact_id === null || Contact::query()->whereKey($conversation->contact_id)->value('relationship') !== ContactRelationship::CUSTOMER);
    }

    /** Suena a familia por las palabras y todavía no se ha leído con su contexto (`ClassifyInboundMessage`). */
    public static function unread(Conversation $conversation): bool
    {
        return $conversation->intent === 'personal' && $conversation->intent_confidence === null;
    }
}
