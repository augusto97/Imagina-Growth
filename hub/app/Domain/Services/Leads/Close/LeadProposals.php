<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;

/**
 * Lo que la IA leyó en el chat y nadie ha confirmado (0.92.0): **la** forma de `leads.proposals`. Cada cosa lleva la frase del cliente de
 * donde salió; sin frase no hay propuesta (`Brief\BriefExtractor`). No es un dato del lead: solo se muestra para confirmarlo.
 *
 * - `lost`: por qué no compró, con una clave de la lista del negocio.
 * - `custom`: los campos propios que pide alguna etapa.
 */
final class LeadProposals
{
    /** @return array{value: string|int|float|bool, quote: string, from: 'customer'}|null */
    public static function custom(Lead $lead, string $key): ?array
    {
        $item = ((array) ($lead->proposals['custom'] ?? []))[$key] ?? null;

        return is_array($item) && is_scalar($item['value'] ?? null) && is_string($item['quote'] ?? null) ? ['value' => $item['value'], 'quote' => $item['quote'], 'from' => 'customer'] : null;
    }

    /** @return array{key: string, quote: string}|null el motivo que se lee en el chat, para que venga marcado */
    public static function lost(Lead $lead): ?array
    {
        $item = $lead->proposals['lost'] ?? null;

        return is_array($item) && is_string($item['key'] ?? null) && is_string($item['quote'] ?? null) ? ['key' => $item['key'], 'quote' => $item['quote']] : null;
    }

    /**
     * Lo que ya se confirmó, o se borró, deja de proponerse.
     *
     * @param  list<string>  $keys
     */
    public static function forget(Lead $lead, array $keys): void
    {
        $all = (array) ($lead->proposals ?? []);
        $custom = array_diff_key((array) ($all['custom'] ?? []), array_flip($keys));
        unset($all['custom']);
        $lead->proposals = ($all + ($custom !== [] ? ['custom' => $custom] : [])) ?: null;
    }
}
