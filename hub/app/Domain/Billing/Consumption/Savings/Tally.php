<?php

declare(strict_types=1);

namespace App\Domain\Billing\Consumption\Savings;

/**
 * Suma lo que costaron unos mensajes y lo que se ahorraría con ellos, con la tarifa del país de cada persona (0.94.0). El ahorro de un mensaje
 * nunca pasa de lo que costó.
 *
 * @phpstan-import-type Rate from SavingTip
 */
final class Tally
{
    public int $messages = 0;

    private float $usd = 0.0;

    private ?float $local = 0.0;

    private float $saved = 0.0;

    /** @var array<string, Rate> */
    private array $rates = [];

    public function __construct(private readonly SavingRates $table) {}

    /**
     * @param  array{country: string, messages: int, usd: float, local: float|null}  $row
     * @param  string|null  $instead  como qué saldría (null: no se manda)
     * @return bool si ahí se ahorra algo; si no, no cuenta
     */
    public function add(array $row, string $category, ?string $instead): bool
    {
        $change = $this->table->change($row['country'], $category, $instead);
        $each = $change['from'] - $change['to'];
        if ($each <= 0.0 || $row['usd'] <= 0.0) {
            return false;
        }
        $this->messages += $row['messages'];
        $this->usd += $row['usd'];
        $this->local = $this->local === null || $row['local'] === null ? null : $this->local + $row['local'];
        $this->saved += min($row['usd'], $each * $row['messages']);
        $key = $row['country'];
        $this->rates[$key] = ['country' => $key, 'messages' => ($this->rates[$key]['messages'] ?? 0) + $row['messages'], ...$change];

        return true;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{messages: int, cost: array{usd: float, local: float|null}, share: float, rates: list<Rate>, facts: array<string, mixed>}|null
     */
    public function found(array $facts): ?array
    {
        if ($this->messages === 0) {
            return null;
        }
        $rates = array_values($this->rates);
        usort($rates, fn (array $a, array $b): int => $b['messages'] <=> $a['messages']);

        return ['messages' => $this->messages, 'cost' => ['usd' => $this->usd, 'local' => $this->local], 'share' => $this->saved / $this->usd, 'rates' => $rates, 'facts' => $facts];
    }
}
