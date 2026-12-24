<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Services\Leads\Models\LeadPipeline;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * «Para llegar aquí hace falta…» (0.92.0, docs/diseno/venta-en-el-chat.md §3): **la** forma de `lead_pipelines.stage_rules.asks`. Por la
 * clave de la etapa, los datos que pide: `field` (los de `BASIC` o `custom.<clave>`), si es obligatorio (`must`) o «por si lo sabes», y
 * desde cuándo se pide (`since`): a los leads que ya estaban en la etapa no se les señala lo que se empezó a pedir después.
 *
 * Nace vacío: sin esto, mover un lead es como siempre. Perdido no pide datos (tiene su motivo). Un campo propio que se borró se ignora.
 *
 * @phpstan-type Ask array{field: string, must: bool, since: string|null}
 */
final class StageAsks
{
    /** Datos por etapa: más que esto ya es un formulario. */
    public const MAX = 8;

    public const BASIC = ['value', 'service', 'next_step', 'need', 'city', 'timing', 'budget'];

    public const CUSTOM = 'custom.';

    /**
     * @param  list<array{key: string, label: string, kind: string}>  $stages
     * @return array<string, list<Ask>>
     */
    public static function normalize(mixed $saved, array $stages): array
    {
        $in = is_array($saved) ? $saved : [];
        $out = [];
        foreach ($stages as $stage) {
            $asks = $stage['kind'] === 'lost' ? [] : self::clean($in[$stage['key']] ?? null);
            if ($asks !== []) {
                $out[$stage['key']] = $asks;
            }
        }

        return $out;
    }

    /** @return array<string, list<Ask>> */
    public static function of(LeadPipeline $pipeline): array
    {
        $rules = $pipeline->getAttribute('stage_rules');

        return self::normalize(is_array($rules) ? ($rules['asks'] ?? null) : null, $pipeline->stages);
    }

    /** @return list<Ask> */
    public static function for(LeadPipeline $pipeline, string $stage): array
    {
        return self::of($pipeline)[$stage] ?? [];
    }

    /**
     * Los datos de esas etapas, sin tocar los de las demás. Lo que ya se pedía como obligatorio conserva desde cuándo.
     *
     * @param  array<string, list<array{field: string, must: bool}>>  $changes
     * @return array<string, list<Ask>>
     */
    public static function with(LeadPipeline $pipeline, array $changes, CarbonInterface $now): array
    {
        $current = self::of($pipeline);
        foreach ($changes as $stage => $asks) {
            $before = array_column($current[$stage] ?? [], null, 'field');
            $current[$stage] = array_map(function (array $ask) use ($before, $now): array {
                $old = $before[$ask['field']] ?? null;
                $since = $old !== null && $old['must'] === $ask['must'] ? $old['since'] : null;

                return ['field' => $ask['field'], 'must' => $ask['must'], 'since' => $since ?? $now->copy()->startOfSecond()->toIso8601String()];
            }, $asks);
        }

        return self::normalize($current, $pipeline->stages);
    }

    /**
     * ¿Se le puede señalar a quien entró a la etapa en ese momento? Solo si ya se pedía.
     *
     * @param  Ask  $ask
     */
    public static function applies(array $ask, ?CarbonInterface $entered): bool
    {
        $since = $ask['since'] !== null ? Carbon::parse($ask['since']) : null;

        return $since === null || $entered === null || $entered->gte($since);
    }

    /** @return string|null la clave del campo propio, o null si es uno de los de siempre */
    public static function customKey(string $field): ?string
    {
        return str_starts_with($field, self::CUSTOM) ? substr($field, strlen(self::CUSTOM)) : null;
    }

    /** El nombre de un dato de los de siempre, como sale en la ficha. */
    public static function label(string $field): string
    {
        return (string) match ($field) {
            'value' => __('Valor'),
            'service' => __('Servicio'),
            'next_step' => __('Próximo paso'),
            'need' => __('Qué necesita'),
            'city' => __('Ciudad'),
            'timing' => __('Para cuándo'),
            'budget' => __('Presupuesto'),
            default => $field,
        };
    }

    /** @return list<Ask> sin repetidos: si un dato viene dos veces, gana el obligatorio */
    private static function clean(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $ask) {
            $field = is_array($ask) ? ($ask['field'] ?? null) : null;
            if (! is_string($field) || ! self::known($field)) {
                continue;
            }
            $must = (bool) ($ask['must'] ?? false);
            if (isset($out[$field]) && ($out[$field]['must'] || ! $must)) {
                continue;
            }
            $out[$field] = ['field' => $field, 'must' => $must, 'since' => is_string($ask['since'] ?? null) ? $ask['since'] : null];
        }

        return array_slice(array_values($out), 0, self::MAX);
    }

    private static function known(string $field): bool
    {
        $custom = self::customKey($field);

        return $custom !== null ? preg_match(ContactField::KEY, $custom) === 1 : in_array($field, self::BASIC, true);
    }
}
