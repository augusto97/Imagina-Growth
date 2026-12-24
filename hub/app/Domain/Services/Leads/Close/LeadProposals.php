<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use Carbon\CarbonImmutable;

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
     * Lo que dejó la última lectura del chat. En qué va y el motivo son de **esa** lectura: si ya no se lee nada, se quitan. Los campos propios se
     * conservan hasta que alguien los confirme. Una lectura más vieja que la guardada (la de otro chat que se demoró) no la pisa.
     *
     * @param  array{line: array<string, mixed>|null, lost: array{key: string, quote: string}|null, custom: array<string, array{value: string|int|float|bool, quote: string}>}|null  $reading
     */
    public static function remember(Lead $lead, ?array $reading, CarbonImmutable $until): void
    {
        $before = is_string($lead->status_line['until'] ?? null) ? CarbonImmutable::parse($lead->status_line['until']) : null;
        if ($reading === null || ($before !== null && $before->gt($until))) {
            return;
        }
        $lead->status_line = $reading['line'] !== null ? $reading['line'] + ['until' => $until->toIso8601String()] : null;
        $custom = $reading['custom'] + (array) ($lead->proposals['custom'] ?? []);
        $lead->proposals = array_filter(['lost' => $reading['lost'], 'custom' => $custom]) ?: null;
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

    /**
     * Lo que se leyó de lo que la persona escribió, para cuando pide sus datos (`ExportContactData`): cada cosa con la frase de donde salió.
     *
     * @param  array<string, mixed>|null  $line
     * @param  array<string, mixed>|null  $proposals
     * @return list<array{about: string, value: string|null, quote: string|null}>
     */
    public static function export(?array $line, ?array $proposals, LostReasons $reasons): array
    {
        $text = fn (mixed $v): ?string => is_scalar($v) && (string) $v !== '' ? (string) $v : null;
        $lost = (array) ($proposals['lost'] ?? []);
        $rows = [['about' => 'status', 'value' => $text($line['what'] ?? null), 'quote' => $text($line['quote'] ?? null)],
            ['about' => 'lost_reason', 'value' => $reasons->label($text($lost['key'] ?? null)), 'quote' => $text($lost['quote'] ?? null)]];
        foreach ((array) ($proposals['custom'] ?? []) as $key => $item) {
            $rows[] = ['about' => (string) $key, 'value' => $text(((array) $item)['value'] ?? null), 'quote' => $text(((array) $item)['quote'] ?? null)];
        }

        return array_values(array_filter($rows, fn (array $r): bool => $r['quote'] !== null));
    }
}
