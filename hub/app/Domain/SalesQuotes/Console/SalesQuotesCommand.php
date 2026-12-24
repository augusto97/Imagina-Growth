<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Console;

use App\Domain\SalesQuotes\Jobs\AcceptPaidQuote;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El reloj de las cotizaciones, cada 15 minutos (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): vence las que pasaron su día sin
 * respuesta, avisa las que se vencen mañana y retoma el pago que no alcanzó a aceptar la suya. Una falla con una no detiene las demás.
 */
final class SalesQuotesCommand extends Command
{
    /** Desde las 9 de la mañana del día antes hasta el final del día en que vence, con cualquier diferencia de hora. */
    private const SOON_HOURS = 40;

    /** Cuántos días atrás busca un pago que la cotización no vio. */
    private const REPAIR_DAYS = 30;

    protected $signature = 'igr:sales-quotes:tick {--limit=2000 : Cuántas revisa por vuelta}';

    protected $description = 'Vence las cotizaciones sin respuesta y avisa las que están por vencer';

    public function handle(CurrentWorkspace $current, QuoteDesk $desk): int
    {
        $waiting = fn (): Builder => SalesQuote::withoutWorkspaceScope()->whereIn('status', SalesQuote::WAITING);
        $expired = $this->each($current, 'expire', $waiting()->where('expires_at', '<', now()), fn (SalesQuote $q): bool => $desk->expire($q)->status === 'expired');
        $warned = $this->each($current, 'warn', $waiting()->whereNull('warned_at')->where('sent_at', '<=', now()->subHours(QuoteDesk::WARN_AFTER_HOURS))
            ->whereBetween('expires_at', [now(), now()->addHours(self::SOON_HOURS)]), fn (SalesQuote $q): bool => $desk->warn($q)->warned_at !== null);
        $this->line(sprintf('%d vencidas, %d por vencer, %d retomadas.', $expired, $warned, $this->repair()));

        return self::SUCCESS;
    }

    /**
     * @param  Builder<SalesQuote>  $query
     * @param  callable(SalesQuote): bool  $work
     */
    private function each(CurrentWorkspace $current, string $what, Builder $query, callable $work): int
    {
        $done = 0;
        foreach ($query->orderBy('expires_at')->limit(max(1, (int) $this->option('limit')))->get()->groupBy('workspace_id') as $workspaceId => $quotes) {
            $workspace = Workspace::query()->find((string) $workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($quotes, $what, $work, &$done): void {
                foreach ($quotes as $quote) {
                    KeepGoing::run('sales_quotes.'.$what, function () use ($quote, $work, &$done): void {
                        $done += $work($quote) ? 1 : 0;
                    }, ['workspace' => $quote->workspace_id, 'quote' => $quote->id]);
                }
            });
        }

        return $done;
    }

    /** Un cobro pagado cuya cotización sigue sin aceptar. */
    private function repair(): int
    {
        $rows = DB::table('payment_links as l')->join('sales_quotes as q', fn ($j) => $j->on('q.workspace_id', '=', 'l.workspace_id')->on('q.id', '=', 'l.sales_quote_id'))
            ->where('l.status', 'paid')->where('l.paid_at', '>=', now()->subDays(self::REPAIR_DAYS))->where('l.updated_at', '<=', now()->subMinutes(2))
            ->whereIn('q.status', ['sent', 'viewed', 'declined', 'expired'])->limit(100)->get(['l.workspace_id', 'l.id']);
        foreach ($rows as $row) {
            AcceptPaidQuote::dispatch((string) $row->workspace_id, (string) $row->id);
        }

        return $rows->count();
    }
}
