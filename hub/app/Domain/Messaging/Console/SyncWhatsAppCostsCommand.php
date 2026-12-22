<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaMetaCost;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cada noche (0.80.0): lo que Meta dice que cobra por los mensajes de cada número oficial, para mostrarlo en «Consumo» junto
 * al estimado (`WaMetaCost`). Trae el mes en curso y el anterior, que Meta todavía ajusta; la primera vez, los que se pueden
 * elegir en la pantalla. Si un número falla, queda lo último que se trajo y sigue con el otro.
 */
final class SyncWhatsAppCostsCommand extends Command
{
    /** Meses de la primera vez, con el actual: Meta guarda un año. */
    private const FIRST_MONTHS = 12;

    protected $signature = 'igr:whatsapp:costs';

    protected $description = 'Trae de Meta lo que cobra por los mensajes de los números oficiales de WhatsApp';

    public function handle(MetaCloudDriver $meta, CurrentWorkspace $current): int
    {
        $ok = $failed = 0;
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->whereIn('status', ChannelAccount::CONNECTED)->orderBy('id')
            ->each(function (ChannelAccount $account) use ($meta, $current, &$ok, &$failed): void {
                $workspace = Workspace::query()->find($account->workspace_id);
                $phone = ChannelAccount::digits($account->identity);
                if ($workspace === null || $phone === null) {
                    return;
                }
                try {
                    $current->run($workspace, fn () => $this->sync($workspace, $account, $phone, $meta));
                    $ok++;
                } catch (Throwable $e) {
                    report_if(! $e instanceof \RuntimeException, $e);
                    $failed++;
                }
            });
        $this->line("Números al día: {$ok}; sin respuesta de Meta: {$failed}");

        return self::SUCCESS;
    }

    private function sync(Workspace $workspace, ChannelAccount $account, string $phone, MetaCloudDriver $meta): void
    {
        $now = CarbonImmutable::now($workspace->timezone ?: 'America/Bogota');
        $known = WaMetaCost::query()->where('phone', $phone)->exists();
        $from = $now->startOfMonth()->subMonthsNoOverflow($known ? 1 : self::FIRST_MONTHS - 1);
        $billed = $meta->billed($account, $phone, $from, $now);
        // El mes en curso siempre queda, aunque vaya en cero: así se ve que Meta sí respondió.
        $months = [$now->format('Y-m') => ['messages' => 0, 'cost' => 0.0]];
        foreach ($billed['days'] as $day) {
            // El día de Meta va en la zona de la cuenta de WhatsApp: cuenta en el mes donde cae su mitad.
            $month = $day['middle']->setTimezone($now->getTimezone())->format('Y-m');
            $row = $months[$month] ?? ['messages' => 0, 'cost' => 0.0];
            $months[$month] = ['messages' => $row['messages'] + $day['messages'], 'cost' => $row['cost'] + (float) $day['cost']];
        }
        $shown = $billed['days'] === [] || array_filter($billed['days'], fn (array $d): bool => $d['cost'] !== null) !== [];
        foreach ($months as $month => $row) {
            WaMetaCost::query()->updateOrCreate(['workspace_id' => $workspace->id, 'phone' => $phone, 'month' => $month], [
                'messages' => $row['messages'], 'cost' => $shown ? round($row['cost'], 4) : null, 'currency' => $billed['currency'], 'synced_at' => now(),
            ]);
        }
    }
}
