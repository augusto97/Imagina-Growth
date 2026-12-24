<?php

declare(strict_types=1);

namespace App\Domain\Agency\Earnings;

use App\Domain\Agency\Models\AgencyClientPrice;
use App\Domain\Agency\Support\AgencyHome;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * La única puerta para escribir `agency_client_prices` (0.94.0): poner lo que se le cobra a un cliente, cambiarlo, dejar de cobrarle y marcar «Ya le
 * cobré». Quien la llama ya preguntó en `EarningsDoor`.
 *
 * - **Un precio vale desde su fecha.** El primero, desde el día 1 de este mes (o desde que llegó el cliente); un cambio, desde hoy; con «Cambiar
 *   también el de este mes», desde el día 1. Nunca antes: el mes pasado no cambia. Corregirlo el mismo día no deja un cambio.
 * - **El registro de actividad** (el de la agencia, nunca el del cliente) dice que cambió, no cuánto.
 *
 * @phpstan-type Terms array{amount: string, currency: string, every: string, day: int, month: int|null}
 */
final class ClientPrices
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param  Terms  $terms */
    public function set(string $accountId, Workspace $client, array $terms, bool $thisMonth, User $by): void
    {
        $zone = AgencyCalendar::timezone($accountId);
        $today = CarbonImmutable::now($zone)->toDateString();
        $month = substr($today, 0, 7);
        $action = DB::transaction(function () use ($accountId, $client, $terms, $thisMonth, $zone, $today, $month): ?string {
            $rows = $this->lock($accountId, $client);
            $open = $rows->first(fn (AgencyClientPrice $p): bool => $p->ends_on === null);
            $old = $open ?? $rows->last();
            $terms['month'] = $terms['every'] === AgencyClientPrice::MONTH ? null : ($terms['month'] ?? self::nextMonth($terms['day'], $today));
            // El día 1 de este mes, o el día en que llegó el cliente.
            $first = max($month.'-01', (string) $client->created_at?->setTimezone($zone)->toDateString());
            $from = match (true) {
                $rows->isEmpty() => $first,
                $open !== null && self::savedOn($open, $zone) === $today => $open->starts_on->toDateString(),
                default => $today,
            };
            if ($thisMonth && $first < $from) {
                $from = $first;
            }
            if ($open !== null && self::same($open, $terms) && $open->starts_on->toDateString() <= $from) {
                return null; // ya era así
            }

            $price = new AgencyClientPrice(['account_id' => $accountId, 'client_id' => $client->id, 'starts_on' => $from] + $terms);
            $price->forceFill($this->marks($price, $old, $rows, $month, $today));
            foreach ($rows as $row) {
                if ($row->starts_on->toDateString() >= $from) {
                    $row->delete();
                } elseif ($row->ends_on === null || $row->ends_on->toDateString() > $from) {
                    $row->forceFill(['ends_on' => $from])->save();
                }
            }
            $price->save();

            return $open === null ? 'set' : 'changed';
        });
        match ($action) {
            'set' => $this->audit->handle('agency.client_price_set', ...$this->entry($accountId, $client, $by)),
            'changed' => $this->audit->handle('agency.client_price_changed', ...$this->entry($accountId, $client, $by)),
            default => null,
        };
    }

    /** Deja de cobrarle desde hoy (pausa). Si el precio se acababa de poner por primera vez, se quita como si nada. */
    public function pause(string $accountId, Workspace $client, User $by): void
    {
        $zone = AgencyCalendar::timezone($accountId);
        $today = CarbonImmutable::now($zone)->toDateString();
        $paused = DB::transaction(function () use ($accountId, $client, $zone, $today): bool {
            $rows = $this->lock($accountId, $client);
            $open = $rows->first(fn (AgencyClientPrice $p): bool => $p->ends_on === null);
            if ($open === null) {
                return false;
            }
            $open->starts_on->toDateString() >= $today || ($rows->count() === 1 && self::savedOn($open, $zone) === $today)
                ? $open->delete()
                : $open->forceFill(['ends_on' => $today])->save();

            return true;
        });
        if ($paused) {
            $this->audit->handle('agency.client_price_paused', ...$this->entry($accountId, $client, $by));
        }
    }

    /**
     * «Ya le cobré» (o no, si se deshace). No cambia ninguna cuenta. False si ese cobro ya no es el que está a la vista.
     *
     * @param  string  $due  AAAA-MM-DD
     */
    public function charged(string $accountId, Workspace $client, string $due, bool $done): bool
    {
        $zone = AgencyCalendar::timezone($accountId);

        return DB::transaction(function () use ($accountId, $client, $due, $done, $zone): bool {
            $charges = new ClientCharges(array_values($this->lock($accountId, $client)->all()), AgencyEarnings::leftOn($client, $zone));
            $charge = $charges->latest(CarbonImmutable::now($zone)->toDateString());
            if ($charge === null || $charge->on !== $due) {
                return false;
            }
            $charge->price->forceFill(['charged_month' => $done ? $charge->month() : CarbonImmutable::parse($charge->month().'-01', 'UTC')->subMonth()->format('Y-m')])->save();

            return true;
        });
    }

    /**
     * Lo que ya se marcó y lo que ya se avisó siguen con el precio nuevo si el cobro es el mismo día. Si no, un cobro de este mes que ya pasó queda
     * como hecho (nadie pone un precio para que la app le reclame lo de antes), y uno de hoy no se avisa: lo está viendo.
     *
     * @param  Collection<int, AgencyClientPrice>  $rows
     * @return array{charged_month: string|null, told_on: string|null}
     */
    private function marks(AgencyClientPrice $price, ?AgencyClientPrice $old, Collection $rows, string $month, string $today): array
    {
        $due = (new ClientCharges([$price]))->chargeIn($month);
        $told = $due?->on === $today ? $today : null;
        if ($old !== null && $old->every === $price->every && $old->day === $price->day && (int) $old->month === (int) $price->month) {
            return ['charged_month' => $old->charged_month, 'told_on' => $told ?? $old->told_on?->toDateString()];
        }
        $before = (new ClientCharges(array_values($rows->all())))->chargeIn($month);
        $settled = $before === null || $before->done() || $before->on > $today;

        return ['charged_month' => $settled && $due !== null && $due->on < $today ? $month : null, 'told_on' => $told];
    }

    /** El mes del próximo cobro, para un trimestre o un año sin mes elegido. */
    private static function nextMonth(int $day, string $today): int
    {
        $first = CarbonImmutable::parse(substr($today, 0, 7).'-01', 'UTC');

        return min($day, $first->daysInMonth) >= (int) substr($today, 8, 2) ? $first->month : $first->addMonth()->month;
    }

    /** @param  Terms  $terms */
    private static function same(AgencyClientPrice $price, array $terms): bool
    {
        return $price->amount === $terms['amount'] && $price->currency === $terms['currency'] && $price->every === $terms['every']
            && $price->day === $terms['day'] && (int) $price->month === (int) $terms['month'];
    }

    private static function savedOn(AgencyClientPrice $price, string $zone): ?string
    {
        return $price->created_at?->setTimezone($zone)->toDateString();
    }

    /**
     * Las filas de ese cliente, por fecha. La cuenta queda en espera mientras tanto: dos dueños que guardan a la vez van uno detrás del otro.
     *
     * @return Collection<int, AgencyClientPrice>
     */
    private function lock(string $accountId, Workspace $client): Collection
    {
        DB::table('accounts')->where('id', $accountId)->lockForUpdate()->first(['id']);

        return AgencyClientPrice::query()->where('account_id', $accountId)->where('client_id', $client->id)->orderBy('starts_on')->lockForUpdate()->get();
    }

    /**
     * El paso, en el registro de la agencia (sin negocio propio, en el de su cuenta): de quién, nunca cuánto.
     *
     * @return array{changes: array<string, string>, workspaceId: string|null, accountId: string, userId: string}
     */
    private function entry(string $accountId, Workspace $client, User $by): array
    {
        return ['changes' => ['business_name' => (string) $client->name], 'workspaceId' => AgencyHome::own($accountId)?->id, 'accountId' => $accountId, 'userId' => $by->id];
    }
}
