<?php

declare(strict_types=1);

namespace App\Domain\Flows\Support;

use App\Domain\Flows\Models\FlowRun;
use App\Domain\Messaging\Models\Conversation;

/**
 * En qué chat actúan los pasos de una automatización (0.93.0): en el que la hizo empezar, si empezó por un chat («nadie contesta»); si no,
 * en el último de la persona. Quien escribió por WhatsApp y por Instagram tiene dos: cerrar o asignar el otro sería peor que nada.
 */
final class RunChat
{
    public static function of(FlowRun $run): ?Conversation
    {
        $id = ((array) (($run->context ?? [])['props'] ?? []))['conversation_id'] ?? null;
        $own = is_string($id) ? Conversation::findByPublicId($id) : null;

        return $own ?? Conversation::query()->where('contact_id', $run->contact_id)->orderByDesc('last_message_at')->orderByDesc('updated_at')->first();
    }
}
