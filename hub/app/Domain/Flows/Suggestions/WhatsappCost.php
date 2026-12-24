<?php

declare(strict_types=1);

namespace App\Domain\Flows\Suggestions;

use App\Domain\Campaigns\Support\WaRateCard;
use App\Domain\Messaging\Support\WhatsAppSender;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/**
 * Lo que cobraría Meta por el WhatsApp que una mejora agrega (0.89.0): cada mensaje, y al mes con las personas del último mes. Las tarifas son
 * las de «Consumo» y las campañas (`WaRateCard`). Con un número que no es el oficial, Meta no cobra y no se dice nada.
 *
 * @phpstan-type Cost array{people: int, unit: array{usd: float, local: float|null}, month: array{usd: float, local: float|null}, currency: string, fx: array<string, mixed>|null}
 */
final class WhatsappCost
{
    public function __construct(private readonly ExchangeRates $fx) {}

    /**
     * @param  array<string, int>  $countries  personas al mes por país
     * @return Cost|null
     */
    public function of(Workspace $workspace, array $countries, bool $marketing = true): ?array
    {
        $people = array_sum($countries);
        if ($people === 0 || (new WhatsAppSender($workspace->id))->choices() === []) {
            return null;
        }
        $now = CarbonImmutable::now();
        $usd = 0.0;
        foreach ($countries as $country => $n) {
            $usd += $n * (WaRateCard::rate($country, $marketing ? 'marketing' : 'utility', $now) ?? 0.0);
        }
        $currency = (string) ($workspace->currency ?: 'USD');
        $rate = $this->fx->perUsd($currency, $now);
        $money = fn (float $amount): array => ['usd' => round($amount, 4), 'local' => $rate !== null ? round($amount * $rate, 2) : null];

        return ['people' => $people, 'unit' => $money($usd / $people), 'month' => $money($usd), 'currency' => $currency, 'fx' => $rate !== null ? $this->fx->conversionMeta(['USD'], $currency) : null];
    }
}
