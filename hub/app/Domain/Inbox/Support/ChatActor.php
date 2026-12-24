<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Support\Ids\PrefixedId;

/**
 * Quién le hizo algo a un chat cuando no fue una persona, sino una automatización (0.93.0). Las puertas de la bandeja (`UpdateConversation`,
 * `AssignConversation`, `SnoozeChat`) reciben `flow:<id>`; en la historia queda `flow`, como desde la 0.81.0, y cuál fue en `data.flow`
 * (`ConversationEvent::record`): así el chat dice «La automatización “Nadie contesta” cerró el chat».
 */
final class ChatActor
{
    public const FLOW = 'flow';

    public static function flow(string $flowId): string
    {
        return self::FLOW.':'.$flowId;
    }

    /** El id de la automatización, o null si fue otro. */
    public static function flowId(string $actor): ?string
    {
        $id = str_starts_with($actor, self::FLOW.':') ? substr($actor, strlen(self::FLOW) + 1) : '';

        return PrefixedId::isUlid($id) ? $id : null;
    }

    /** Como se guarda en una columna que solo distingue personas, IA y lo demás: `flow`, sin cuál. */
    public static function stored(string $actor): string
    {
        return self::flowId($actor) !== null ? self::FLOW : $actor;
    }

    /** ¿Lo hizo alguien del equipo? En el panel o contestando desde el celular. */
    public static function isTeam(string $actor): bool
    {
        return PrefixedId::isUlid($actor) || $actor === BusinessAppMessages::ACTOR;
    }
}
