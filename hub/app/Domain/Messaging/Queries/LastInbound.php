<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Queries;

use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Message;

/**
 * Lo último que escribió cada persona, por cualquier canal, recortado (0.27.0, K3 y K4): lo que «Hoy» y «Escribirles uno
 * por uno» muestran para responder sabiendo de qué se habla. Una consulta para todos (el índice `workspace_id, contact_id,
 * created_at`); el texto descifrado nunca sale entero.
 */
final class LastInbound
{
    public const CLIP = 160;

    /**
     * @param  list<string|null>  $contactIds
     * @return array<string, array{text: string|null, type: string, at: string|null, channel: string|null}> por id interno del contacto
     */
    public static function forContacts(array $contactIds): array
    {
        $ids = array_values(array_unique(array_filter($contactIds, fn ($id) => is_string($id) && $id !== '')));
        if ($ids === []) {
            return [];
        }
        $latest = Message::query()->whereIn('contact_id', $ids)->where('direction', 'in')
            ->selectRaw('contact_id, MAX(created_at) as last_at')->groupBy('contact_id');
        $rows = Message::query()
            ->joinSub($latest, 'li', fn ($join) => $join->on('messages.contact_id', '=', 'li.contact_id')->on('messages.created_at', '=', 'li.last_at'))
            ->where('messages.direction', 'in')->orderBy('messages.id')->get(['messages.*']);

        $out = [];
        foreach ($rows as $m) {
            $payload = (array) $m->payload;
            $text = is_string($payload['text'] ?? null) ? self::clip((string) $payload['text']) : null;
            $out[(string) $m->contact_id] = [
                'text' => $text !== '' ? $text : null,
                'type' => is_string($payload['type'] ?? null) ? (string) $payload['type'] : 'text',
                'at' => $m->created_at?->toIso8601String(),
                'channel' => $m->channel instanceof Channel ? $m->channel->value : null,
            ];
        }

        return $out;
    }

    /** Una sola línea, con «…» si se cortó. */
    public static function clip(string $text, int $max = self::CLIP): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($flat) > $max ? rtrim(mb_substr($flat, 0, $max - 1)).'…' : $flat;
    }
}
