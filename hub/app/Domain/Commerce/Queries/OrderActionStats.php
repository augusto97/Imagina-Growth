<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Queries;

use App\Domain\Commerce\Models\OrderAction;
use App\Support\Money\Decimal;

/**
 * Lo que dejaron los pedidos desde el chat en los últimos `DAYS` días (0.48.0), en una consulta: cuántas preguntas por
 * tipo y cómo terminaron, y del pago anticipado cuántos se ofrecieron, aceptaron y pagaron y cuánto se cobró antes de
 * despachar (el total pagado, con el descuento ya restado). Solo cifras.
 */
final class OrderActionStats
{
    public const DAYS = 30;

    /**
     * @return array{days: int, cancel: array{asked: int, done: int}, address: array{asked: int, done: int}, prepay: array{offered: int, accepted: int, paid: int, reverted: int, paid_total: string, discount_total: string, currency: string|null}}
     */
    public static function for(string $workspaceId): array
    {
        $rows = OrderAction::query()->where('workspace_id', $workspaceId)->where('created_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('kind', 'status')
            ->selectRaw('kind, status, COUNT(*) AS n, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(discount), 0) AS discount, MAX(currency) AS currency')
            ->get();
        $out = [
            'days' => self::DAYS,
            'cancel' => ['asked' => 0, 'done' => 0],
            'address' => ['asked' => 0, 'done' => 0],
            'prepay' => ['offered' => 0, 'accepted' => 0, 'paid' => 0, 'reverted' => 0, 'paid_total' => '0', 'discount_total' => '0', 'currency' => null],
        ];
        $currency = null;
        foreach ($rows as $row) {
            $kind = (string) $row->getAttribute('kind');
            $status = (string) $row->getAttribute('status');
            $n = (int) $row->getAttribute('n');
            if ($kind === 'prepay') {
                $out['prepay']['offered'] += $status === 'failed' ? 0 : $n;
                $out['prepay']['accepted'] += in_array($status, ['link_sent', 'paid', 'reverted'], true) ? $n : 0;
                $out['prepay']['reverted'] += $status === 'reverted' ? $n : 0;
                $currency ??= is_string($row->getAttribute('currency')) ? $row->getAttribute('currency') : null;
                if ($status === 'paid') {
                    $out['prepay']['paid'] += $n;
                    $out['prepay']['discount_total'] = Decimal::add($out['prepay']['discount_total'], (string) $row->getAttribute('discount'));
                    $out['prepay']['paid_total'] = Decimal::sub(Decimal::add($out['prepay']['paid_total'], (string) $row->getAttribute('total')), (string) $row->getAttribute('discount'));
                }

                continue;
            }
            if ($kind === 'cancel' || $kind === 'address') {
                $out[$kind]['asked'] += $status === 'failed' ? 0 : $n;
                $out[$kind]['done'] += $status === 'done' ? $n : 0;
            }
        }
        $out['prepay']['currency'] = $currency;

        return $out;
    }
}
