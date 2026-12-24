<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Support\VisitOutcome;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * De qué anuncio vino cada cita (0.94.0, docs/diseno/para-la-agencia.md §4): el último que trajo a esa persona **antes de pedirla** y dentro
 * de la ventana de atribución (`MoneyGenerated::clickDays`, la misma de las ventas). Cada cita es de un solo anuncio, o de ninguno.
 *
 * - Cuenta quien ya era cliente: si un anuncio lo trajo de vuelta, esa cita es de ese anuncio. Sin uno nuevo en la ventana, de ninguno.
 * - Reprogramarla no cambia nada: es la misma cita, y se pidió cuando se pidió.
 * - Las citas de un paquete son del anuncio que trajo la compra, aunque se agenden meses después (`package_purchases.created_at`).
 * - Quien cancela y vuelve a agendar en `REBOOK_DAYS` días sigue siendo del anuncio que lo trajo la primera vez, salvo que otro lo haya
 *   traído de nuevo. La cancelada no cuenta como cita, así que nadie la paga dos veces.
 */
final class AppointmentOrigin
{
    public const REBOOK_DAYS = 30;

    public function __construct(private readonly AdTouches $touches) {}

    /**
     * @param  list<BookedVisit>  $visits  de la más vieja a la más nueva
     * @return array<string, AdTouch|null> cita → el anuncio que la trajo
     */
    public function handle(Workspace $workspace, array $visits): array
    {
        if ($visits === []) {
            return [];
        }
        $window = MoneyGenerated::clickDays($workspace) * 86400;
        $since = min(array_map(fn (BookedVisit $v): int => $v->askedAt, $visits));
        $before = $this->cancelledBefore($workspace, $visits, $since);
        $bought = $this->purchases($visits);

        /** @var array<string, array{0: int, 1: int}> $people */
        $people = [];
        $moments = [];
        foreach ([...$before, ...$visits] as $v) {
            [$who, $at] = $bought[$v->purchaseId ?? ''] ?? [$v->contactId, $v->askedAt];
            $moments[$v->id] = [$who, $at];
            $people[$who] = isset($people[$who]) ? [min($people[$who][0], $at), max($people[$who][1], $at)] : [$at, $at];
        }
        ['people' => $touches, 'own' => $links] = $this->touches->load($workspace, $people, $window, $since - self::REBOOK_DAYS * 86400);

        $origins = [];
        /** @var array<string, array{0: int, 1: AdTouch|null}> $dropped persona → su última cita cancelada: cuándo la pidió y qué la trajo */
        $dropped = [];
        foreach ([...$before, ...$visits] as $v) {
            [$who, $at] = $moments[$v->id];
            $origin = self::last($touches[$who] ?? [], $at, $window, $this->ownLink($v, $links[$v->id] ?? null));
            $last = $dropped[$v->contactId] ?? null;
            if ($origin === null && $v->purchaseId === null && $last !== null && $v->askedAt - $last[0] <= self::REBOOK_DAYS * 86400) {
                $origin = $last[1];
            }
            if ($v->outcome === VisitOutcome::CANCELLED) {
                $dropped[$v->contactId] = [$v->askedAt, $origin];
            }
            $origins[$v->id] = $origin;
        }

        return array_diff_key($origins, array_fill_keys(array_map(fn (BookedVisit $v): string => $v->id, $before), true));
    }

    /**
     * El último anuncio antes de ese momento y dentro de la ventana. En el mismo segundo vale: el chat y la cita que hizo el agente.
     *
     * @param  list<AdTouch>  $touches
     * @param  AdTouch|null  $own  el del enlace con el que se hizo: el clic fue justo antes de pedirla
     */
    public static function last(array $touches, int $at, int $window, ?AdTouch $own = null): ?AdTouch
    {
        $best = $own;
        $from = $at - $window;
        foreach ($touches as $t) {
            // A la misma hora gana el que dice cuál anuncio fue.
            if ($t->at <= $at && $t->at >= $from && ($best === null || $t->at > $best->at || ($t->at === $best->at && ($t->ad !== null || $best->ad === null)))) {
                $best = $t;
            }
        }

        return $best;
    }

    /**
     * El clic que traía el enlace con el que se hizo esa misma cita, a la hora en que se pidió: el del apartado o el del lead que nació con ella
     * (un instante después, aunque el clic fue de antes). Un lead que ya existía conserva el origen de cuando nació y no dice nada de esta.
     */
    private function ownLink(BookedVisit $visit, ?AdTouch $lead): ?AdTouch
    {
        $touch = $visit->link !== null ? $this->touches->fromLink($visit->link, $visit->askedAt) : null;

        return $touch ?? ($lead === null ? null : new AdTouch($visit->askedAt, $lead->platform, $lead->campaign, $lead->ad, $lead->via));
    }

    /**
     * Las que esas personas cancelaron poco antes del periodo: la que agendaron después hereda su anuncio.
     *
     * @param  list<BookedVisit>  $visits
     * @return list<BookedVisit>
     */
    private function cancelledBefore(Workspace $workspace, array $visits, int $since): array
    {
        $people = array_fill_keys(array_map(fn (BookedVisit $v): string => $v->contactId, $visits), true);
        $out = [];
        foreach (DB::table('appointments')->where('workspace_id', $workspace->id)->where('status', 'cancelled')->whereNull('package_purchase_id')
            ->where('created_at', '>=', gmdate('Y-m-d H:i:s', $since - self::REBOOK_DAYS * 86400))->where('created_at', '<', gmdate('Y-m-d H:i:s', $since))
            ->orderBy('created_at')->orderBy('id')->select(['id', 'contact_id'])->selectRaw('UNIX_TIMESTAMP(created_at) AS at')->get() as $r) {
            if (isset($people[(string) $r->contact_id])) {
                $out[] = new BookedVisit((string) $r->id, (string) $r->contact_id, (int) $r->at, VisitOutcome::CANCELLED, false, null, null);
            }
        }

        return $out;
    }

    /**
     * @param  list<BookedVisit>  $visits
     * @return array<string, array{0: string, 1: int}> compra → quién la hizo y cuándo
     */
    private function purchases(array $visits): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (BookedVisit $v): ?string => $v->purchaseId, $visits))));
        $out = [];
        foreach (array_chunk($ids, 1000) as $some) {
            foreach (DB::table('package_purchases')->whereIn('id', $some)->select(['id', 'contact_id'])->selectRaw('UNIX_TIMESTAMP(created_at) AS at')->get() as $r) {
                $out[(string) $r->id] = [(string) $r->contact_id, (int) $r->at];
            }
        }

        return $out;
    }
}
