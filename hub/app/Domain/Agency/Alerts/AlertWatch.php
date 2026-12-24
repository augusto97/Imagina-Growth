<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Agency\Jobs\DeliverAgencyAlerts;
use App\Domain\Agency\Models\AgencyAlert;
use App\Support\Console\KeepGoing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Cada minuto (`igr:agency:alerts`): mira si lo que se le cayó a los clientes de una agencia ya volvió y le cuenta a cada agencia, junto,
 * lo que falte (0.87.0). Sin nada caído son dos consultas.
 *
 * `tell_at` es lo que falta contar y desde cuándo: que se cayó si sigue abierta, que volvió si ya se cerró. Se vacía al contarlo.
 */
final class AlertWatch
{
    private const TASK = 'igr:agency:alerts';

    /** Lo que volvió antes de contarse se cierra sin decir nada; lo que se cayó otra vez antes de contar que volvió sigue siendo la misma caída. */
    public function look(): void
    {
        $this->all()->where(fn ($q) => $q->whereNull('closed_at')->orWhereNotNull('tell_at'))->chunkById(200, function (Collection $alerts): void {
            $states = AlertStates::of($alerts);
            KeepGoing::each(self::TASK, $alerts, fn (AgencyAlert $a) => $this->settle($a, $states[$a->id]), fn (AgencyAlert $a) => ['alert' => $a->id, 'workspace' => $a->workspace_id]);
        });
    }

    /** Las agencias a las que ya les toca reciben todo lo suyo de una vez, y como mucho un aviso cada quince minutos. */
    public function tell(): void
    {
        $due = $this->all()->whereNotNull('tell_at')->where('tell_at', '<=', now())->distinct()->pluck('account_id')->all();
        if ($due === []) {
            return;
        }
        $recent = $this->all()->whereIn('account_id', $due)->where('told_at', '>', now()->subMinutes(AgencyAlerts::BETWEEN_MINUTES))->distinct()->pluck('account_id')->all();
        KeepGoing::each(self::TASK, array_values(array_diff($due, $recent)), fn (string $accountId) => $this->hand($accountId), fn (string $accountId) => ['account' => $accountId]);
    }

    private function settle(AgencyAlert $alert, string $state): void
    {
        $row = $this->all()->whereKey($alert->id);
        if ($alert->closed_at !== null) {
            if ($state === AlertStates::DOWN) {
                try {
                    $row->whereNotNull('tell_at')->update(['closed_at' => null, 'tell_at' => null, 'open_key' => AgencyAlert::openKey($alert->workspace_id, $alert->topic, $alert->subject)]);
                } catch (UniqueConstraintViolationException) {
                    $this->all()->whereKey($alert->id)->update(['tell_at' => null]); // ya hay otra abierta de lo mismo
                }
            } elseif ($state === AlertStates::GONE) {
                $row->update(['tell_at' => null]);
            }

            return;
        }
        if ($state === AlertStates::DOWN && $alert->opened_at->greaterThan(now()->subDays(AgencyAlerts::FOLLOW_DAYS))) {
            return;
        }
        $row->whereNull('closed_at')->update(['closed_at' => now(), 'open_key' => null,
            'tell_at' => $state === AlertStates::BACK && $alert->told_at !== null ? now()->addMinutes(AgencyAlerts::WAIT_MINUTES) : null]);
    }

    /** Se marca como contado y se encola en el mismo paso: si la cola no lo recibe, vuelve a intentarse en el minuto siguiente. */
    private function hand(string $accountId): void
    {
        DB::transaction(function () use ($accountId): void {
            [$ids, $down, $back] = [[], [], []];
            foreach ($this->all()->where('account_id', $accountId)->whereNotNull('tell_at')->orderBy('opened_at')->orderBy('id')->lockForUpdate()->get(['id', 'closed_at']) as $alert) {
                $ids[] = $alert->id;
                if ($alert->closed_at === null) {
                    $down[] = $alert->id;
                } else {
                    $back[] = $alert->id;
                }
            }
            if ($ids === []) {
                return;
            }
            $this->all()->whereKey($ids)->update(['told_at' => now(), 'tell_at' => null]);
            DeliverAgencyAlerts::dispatch($accountId, $down, $back, now()->getTimestamp());
        });
    }

    /** @return Builder<AgencyAlert> de todos los negocios: esta tarea es de la plataforma */
    private function all(): Builder
    {
        return AgencyAlert::withoutWorkspaceScope();
    }
}
