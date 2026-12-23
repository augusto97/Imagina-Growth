<?php

declare(strict_types=1);

namespace App\Domain\Billing\Invoices;

use App\Domain\Billing\Jobs\SendInvoiceJob;
use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Workspaces\Models\Account;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * El envío de las facturas del mes (0.84.0, P18): cada correo sale por la cola (`SendInvoiceJob`) y aquí se ve en qué va. Guarda solo
 * cuáles son y cuáles no salieron; si salió lo dice la factura misma, así que perder esto (un día) no pierde nada: las que falten
 * siguen en borrador en la lista.
 */
final class InvoiceRun
{
    /** La cuenta no tiene a quién escribirle. */
    public const NO_EMAIL = 'no_email';

    /** El correo no salió en ningún intento. */
    public const MAIL = 'mail';

    private const KEY = 'igr:billing:invoices-run';

    private const KEEP_SECONDS = 86400;

    /**
     * Deja las facturas en la cola. Lo que falte de un envío anterior sigue a la vista.
     *
     * @param  list<string>  $invoiceIds
     */
    public static function start(array $invoiceIds): void
    {
        if ($invoiceIds === []) {
            return;
        }
        $waiting = self::waiting();
        foreach ($invoiceIds as $id) {
            Cache::forget(self::failedKey($id));
        }
        Cache::put(self::KEY, ['ids' => array_values(array_unique([...$waiting, ...$invoiceIds])), 'since' => now()->getTimestamp()], self::KEEP_SECONDS);
        foreach ($invoiceIds as $id) {
            SendInvoiceJob::dispatch($id);
        }
    }

    public static function failed(string $invoiceId, string $reason): void
    {
        Cache::put(self::failedKey($invoiceId), $reason, self::KEEP_SECONDS);
    }

    /** Vuelve a intentar las que no salieron y siguen en borrador. */
    public static function retry(): void
    {
        self::start(array_keys(self::unsent(self::waiting())));
    }

    /**
     * @return array{total: int, sent: int, sending: int, since: string, failed: list<array{id: string, number: string, account: string, reason: string}>}|null
     *                                                                                                                                                          null: no hay ningún envío reciente
     */
    public static function progress(): ?array
    {
        $ids = self::ids();
        $invoices = $ids === [] ? null : BillingInvoice::query()->whereIn('id', $ids)->orderBy('number')->get();
        if ($invoices === null || $invoices->isEmpty()) {
            return null;
        }
        $waiting = $invoices->where('status', 'draft');
        $unsent = self::unsent(self::strings($waiting->pluck('id')->all()));
        $names = Account::query()->whereIn('id', $waiting->pluck('account_id')->unique()->all())->pluck('name', 'id');
        $failed = [];
        foreach ($waiting as $invoice) {
            if (isset($unsent[$invoice->id])) {
                $failed[] = ['id' => $invoice->publicId(), 'number' => $invoice->number, 'account' => (string) ($names[$invoice->account_id] ?? ''), 'reason' => $unsent[$invoice->id]];
            }
        }

        return [
            'total' => $invoices->count(),
            'sent' => $invoices->count() - $waiting->count(),
            'sending' => $waiting->count() - count($failed),
            'since' => CarbonImmutable::createFromTimestamp((int) (Cache::get(self::KEY)['since'] ?? now()->getTimestamp()))->toIso8601String(),
            'failed' => $failed,
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, string> por qué no salió cada una
     */
    private static function unsent(array $ids): array
    {
        $marks = $ids === [] ? [] : Cache::many(array_map(self::failedKey(...), $ids));
        $out = [];
        foreach ($ids as $id) {
            if (is_string($marks[self::failedKey($id)] ?? null)) {
                $out[$id] = $marks[self::failedKey($id)];
            }
        }

        return $out;
    }

    /** @return list<string> las del último envío que siguen en borrador */
    private static function waiting(): array
    {
        return self::strings(BillingInvoice::query()->whereIn('id', self::ids())->where('status', 'draft')->pluck('id')->all());
    }

    /** @return list<string> */
    private static function ids(): array
    {
        $run = Cache::get(self::KEY);

        return is_array($run) && is_array($run['ids'] ?? null) ? self::strings($run['ids']) : [];
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    private static function strings(array $ids): array
    {
        return array_values(array_map(fn (mixed $id): string => is_scalar($id) ? (string) $id : '', $ids));
    }

    private static function failedKey(string $invoiceId): string
    {
        return 'igr:billing:invoice-unsent:'.$invoiceId;
    }
}
