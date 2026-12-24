<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

use App\Domain\Bookings\Support\VisitOutcome;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Las citas que se agendaron en un periodo, en una sola lectura (0.94.0): un año son decenas de miles. */
final class BookedVisits
{
    /**
     * Las que se agendaron en `[$from, $to)`, de la más vieja a la más nueva.
     *
     * @return list<BookedVisit>
     */
    public function between(Workspace $workspace, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $now = CarbonImmutable::now()->getTimestamp();
        // La que se apartó y se pagó después nació con el mismo `id` que su apartado (0.79.0): la pidió cuando la apartó, no al entrar el pago.
        $rows = DB::table('appointments as a')->leftJoin('booking_holds as h', fn ($j) => $j->on('h.id', '=', 'a.id')->whereNotNull('a.payment_link_id'))
            ->where('a.workspace_id', $workspace->id)->where('a.created_at', '>=', $from->utc())->where('a.created_at', '<', $to->utc())
            ->orderBy('a.created_at')->orderBy('a.id')
            ->get(['a.id', 'a.contact_id', 'a.status', 'a.package_purchase_id', 'h.source',
                DB::raw('UNIX_TIMESTAMP(COALESCE(h.created_at, a.created_at)) AS asked_at'), DB::raw('UNIX_TIMESTAMP(a.ends_at) AS ends_at')]);
        $said = VisitOutcome::saidMissed($workspace->id, array_values($rows->where('status', 'no_show')->pluck('id')->map(fn ($id): string => (string) $id)->all()));
        $out = [];
        foreach ($rows as $r) {
            $id = (string) $r->id;
            $link = is_string($r->source) ? json_decode($r->source, true) : null;
            $out[] = new BookedVisit($id, (string) $r->contact_id, (int) $r->asked_at, VisitOutcome::of((string) $r->status, (int) $r->ends_at, $now, isset($said[$id])),
                (int) $r->ends_at < $now - VisitOutcome::MARKABLE_DAYS * 86400, $r->package_purchase_id !== null ? (string) $r->package_purchase_id : null, is_array($link) ? $link : null);
        }

        return $out;
    }
}
