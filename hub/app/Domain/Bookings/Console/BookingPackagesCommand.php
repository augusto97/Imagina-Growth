<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Console;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\ApplyPackagePayment;
use App\Domain\Bookings\Packages\PackageEvents;
use App\Domain\Bookings\Packages\PackageExpiry;
use App\Domain\Bookings\Packages\PackageLedger;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Los paquetes de sesiones, cada hora (0.83.0, docs/diseno/paquetes-sesiones.md §6.1): vence los que ya pasaron su fecha, avisa los que
 * están por vencer (`package.expiring`, una vez por aviso de `PackageExpiry::MARKS`) y repite lo que se haya quedado a medias si un
 * pago entró, o lo devolvieron, y la compra no se enteró. Una falla con uno no detiene los demás.
 */
final class BookingPackagesCommand extends Command
{
    /** Cuántos días atrás busca un pago que la compra no vio. */
    private const REPAIR_DAYS = 30;

    protected $signature = 'igr:bookings:packages {--limit=2000 : Cuántos revisa por vuelta}';

    protected $description = 'Vence los paquetes de sesiones y avisa los que están por vencer';

    public function handle(CurrentWorkspace $current, PackageLedger $ledger): int
    {
        $done = ['expired' => 0, 'expiring' => 0];
        $this->each($current, PackagePurchase::withoutWorkspaceScope()->where('status', 'active')->where('expires_at', '<=', now()),
            function (Workspace $ws, PackagePurchase $p) use ($ledger, &$done): void {
                $done['expired'] += $ledger->expire($p) ? 1 : 0;
            });
        $soon = PackagePurchase::withoutWorkspaceScope()->where('status', 'active')->where('expires_at', '>', now())->where(function (Builder $q): void {
            foreach (PackageExpiry::MARKS as $days) {
                $q->orWhere(fn (Builder $q) => $q->where('expires_at', '<', now()->addDays($days + 1))->where(fn (Builder $q) => $q->whereNull('expiring_mark')->orWhere('expiring_mark', '>', $days)));
            }
        });
        $this->each($current, $soon, function (Workspace $ws, PackagePurchase $p) use ($ledger, &$done): void {
            $days = $p->expires_at !== null ? PackageExpiry::mark($p->expires_at) : null;
            if ($days !== null && $ledger->announced($p, $days)) {
                PackageEvents::expiring($ws, $p, $days);
                $done['expiring']++;
            }
        });
        $repaired = $this->repair();
        $this->line(sprintf('%d vencidos, %d por vencer, %d retomados.', $done['expired'], $done['expiring'], $repaired));

        return self::SUCCESS;
    }

    /**
     * @param  Builder<PackagePurchase>  $query
     * @param  callable(Workspace, PackagePurchase): void  $work
     */
    private function each(CurrentWorkspace $current, Builder $query, callable $work): void
    {
        foreach ($query->orderBy('expires_at')->limit(max(1, (int) $this->option('limit')))->get()->groupBy('workspace_id') as $workspaceId => $group) {
            $workspace = Workspace::query()->find((string) $workspaceId);
            if ($workspace === null) {
                continue;
            }
            $current->run($workspace, function () use ($workspace, $group, $work): void {
                foreach ($group as $purchase) {
                    try {
                        $work($workspace, $purchase);
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });
        }
    }

    /** Pagados que no se activaron y devueltos que siguen sirviendo. */
    private function repair(): int
    {
        $rows = DB::table('payment_links as l')->join('package_purchases as p', fn ($j) => $j->on('p.workspace_id', '=', 'l.workspace_id')->on('p.id', '=', 'l.package_purchase_id'))
            ->where('l.updated_at', '>=', now()->subDays(self::REPAIR_DAYS))->where('l.updated_at', '<=', now()->subMinutes(2))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('l.status', 'paid')->where('p.status', 'pending'))
                ->orWhere(fn ($q) => $q->where('l.status', 'refunded')->whereNotIn('p.status', ['pending', 'refunded'])))
            ->limit(100)->get(['l.workspace_id', 'l.id']);
        foreach ($rows as $row) {
            ApplyPackagePayment::dispatch((string) $row->workspace_id, (string) $row->id);
        }

        return $rows->count();
    }
}
