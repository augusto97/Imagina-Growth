<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Support\Money\Decimal;

/**
 * Lo que el agente puede cobrar (0.80.0, `ai_agent_settings.charges`, inteligencia.md §6.21): una lista que carga el negocio
 * con el concepto y el valor de cada cobro. La IA elige de la lista y nunca escribe un valor. Apagado de fábrica, con un
 * tope por persona y otro por negocio cada 24 horas.
 */
final class AgentCharges
{
    public const ITEMS_MAX = 30;

    public const CONCEPT_MAX = 80;

    public const WHEN_MAX = 200;

    public const PER_PERSON_MAX = 5;

    public const PER_DAY_MAX = 200;

    /** El nombre corto con el que la IA elige un cobro. */
    public const KEY = '/^[a-z0-9_]{1,32}$/';

    /**
     * `currency`: la moneda en la que se escribieron los valores (la de la cuenta de cobros de ese momento). Si después la
     * cuenta cobra en otra, la IA no cobra hasta que alguien los revise.
     *
     * @return array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array{key: string, concept: string, amount: string, kind: string, when: string|null}>}
     */
    public static function normalize(mixed $saved): array
    {
        $c = is_array($saved) ? $saved : [];
        $items = [];
        $keys = [];
        foreach (array_values((array) ($c['items'] ?? [])) as $i => $item) {
            $concept = is_array($item) ? self::clean($item['concept'] ?? '', self::CONCEPT_MAX) : '';
            $amount = is_array($item) && is_numeric($item['amount'] ?? null) ? Decimal::of((string) $item['amount']) : '0';
            if ($concept === '' || (float) $amount <= 0 || count($items) >= self::ITEMS_MAX) {
                continue;
            }
            $key = is_string($item['key'] ?? null) && preg_match(self::KEY, $item['key']) === 1 ? $item['key'] : 'c'.($i + 1);
            while (isset($keys[$key])) {
                $key = mb_substr($key, 0, 28).'_'.($i + 1);
            }
            $keys[$key] = true;
            $items[] = ['key' => $key, 'concept' => $concept, 'amount' => $amount, 'kind' => in_array($item['kind'] ?? null, PaymentLink::KINDS, true) ? (string) $item['kind'] : 'payment',
                'when' => self::clean($item['when'] ?? '', self::WHEN_MAX) ?: null];
        }
        $currency = is_string($c['currency'] ?? null) && preg_match('/^[A-Z]{3}$/', $c['currency']) === 1 ? $c['currency'] : null;

        return ['enabled' => (bool) ($c['enabled'] ?? false), 'currency' => $currency, 'per_person' => max(1, min(self::PER_PERSON_MAX, (int) ($c['per_person'] ?? 2))),
            'per_day' => max(1, min(self::PER_DAY_MAX, (int) ($c['per_day'] ?? 20))), 'items' => $items];
    }

    /**
     * La cuenta con la que cobra la IA: la preferida del negocio, si cobra en la moneda de la lista. Null: no puede cobrar.
     *
     * @param  array{enabled: bool, currency: string|null, per_person: int, per_day: int, items: list<array<string, mixed>>}  $rules
     */
    public static function account(array $rules): ?PaymentAccount
    {
        $account = $rules['enabled'] && $rules['items'] !== [] ? PaymentAccount::preferred() : null;

        return $account !== null && $account->currency === $rules['currency'] ? $account : null;
    }

    private static function clean(mixed $text, int $max): string
    {
        return is_scalar($text) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $text)), 0, $max) : '';
    }
}
