<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push\Queries;

use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Las cifras de «Avisos del navegador» (0.57.0, `GET onsite/push`): de los últimos `DAYS` días, siempre con el
 * `workspace_id`. Suscripciones activas hoy, las nuevas por dónde aceptaron, las bajas y las vencidas; los avisos
 * enviados y tocados (`messages` del canal `push`) y las ventas atribuidas a un aviso (`orders.attributed_message_id`,
 * pedidos pagados creados en el periodo, como el tablero de Mensajería). `rate_limited_at`: el último 429 de un
 * servicio de push a alguno de los sitios.
 */
final class PushStats
{
    public const DAYS = 30;

    /**
     * @return array{days: int, active: int, new: array{cart: int, watch: int, prompt: int}, unsubscribed: int, expired: int, sent: int, clicked: int, sales: array{count: int, amount: string, currency: string}, rate_limited_at: string|null}
     */
    public static function for(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $from = $now->subDays(self::DAYS);
        $subs = fn () => DB::table('shopper_push_subscriptions')->where('workspace_id', $workspace->id);
        $new = $subs()->where('created_at', '>=', $from)->groupBy('source')->selectRaw('source, COUNT(*) AS n')->pluck('n', 'source');
        $ended = $subs()->whereIn('status', ['unsubscribed', 'expired'])->where('ended_at', '>=', $from)
            ->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status');
        $messages = DB::table('messages')->where('workspace_id', $workspace->id)->where('channel', 'push')->where('direction', 'out')
            ->where('created_at', '>=', $from)
            ->selectRaw("SUM(CASE WHEN sent_at IS NOT NULL OR status IN ('sent','delivered','read') THEN 1 ELSE 0 END) AS sent,
                SUM(CASE WHEN clicked_at IS NOT NULL THEN 1 ELSE 0 END) AS clicked")->first();
        $sales = DB::table('orders as o')->join('messages as m', function ($j) use ($workspace) {
            $j->on('m.id', '=', 'o.attributed_message_id')->where('m.workspace_id', $workspace->id)->where('m.channel', 'push');
        })->where('o.workspace_id', $workspace->id)->where('o.is_paid', true)->where('o.created_at', '>=', $from)
            ->selectRaw('COUNT(*) AS n, COALESCE(SUM(o.total_ws), 0) AS amount')->first();

        return [
            'days' => self::DAYS,
            'active' => $subs()->where('status', 'active')->count(),
            'new' => ['cart' => (int) ($new['cart'] ?? 0), 'watch' => (int) ($new['watch'] ?? 0), 'prompt' => (int) ($new['prompt'] ?? 0)],
            'unsubscribed' => (int) ($ended['unsubscribed'] ?? 0),
            'expired' => (int) ($ended['expired'] ?? 0),
            'sent' => (int) ($messages->sent ?? 0),
            'clicked' => (int) ($messages->clicked ?? 0),
            'sales' => [
                'count' => (int) ($sales->n ?? 0),
                'amount' => number_format((float) ($sales->amount ?? 0), 2, '.', ''),
                'currency' => (string) ($workspace->currency ?: 'COP'),
            ],
            'rate_limited_at' => ShopperPushAccounts::rateLimitedAt($workspace),
        ];
    }
}
