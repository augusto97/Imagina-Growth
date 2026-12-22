<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Models\BookingHold;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\ClientIp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Contra quien quiera llenar la agenda sin pagar desde la página (0.79.0, docs/diseno/acciones-chat-citas-pago.md §8.9):
 * pocas horas apartadas a la vez desde una red y, tras varias que vencieron sin pago en 24 horas (de la red o de la
 * persona), se le pide que escriba. La red va en la caché con su huella: no se guarda en el apartado.
 */
final class UnpaidHolds
{
    private const HOURS = 24;

    /** Se recuerdan las últimas de cada red. */
    private const REMEMBER = 50;

    public function networkBlocked(Workspace $workspace, Request $request): bool
    {
        $ids = $this->ids($workspace, $request);
        if ($ids === []) {
            return false;
        }
        $mine = fn (): Builder => BookingHold::query()->whereKey($ids);

        return $mine()->live()->count() >= max(1, (int) config('igr-public.forms.booking_holds_per_network', 2)) || self::tooManyUnpaid($mine());
    }

    public function personBlocked(Contact $contact): bool
    {
        return self::tooManyUnpaid(BookingHold::query()->where('contact_id', $contact->id));
    }

    public function remember(Workspace $workspace, Request $request, BookingHold $hold): void
    {
        Cache::put(self::key($workspace, $request), array_slice([...$this->ids($workspace, $request), $hold->id], -self::REMEMBER), now()->addHours(self::HOURS));
    }

    /** @param Builder<BookingHold> $query */
    private static function tooManyUnpaid(Builder $query): bool
    {
        // Vencidas: también las que ya pasaron de su hora y la tarea todavía no marcó.
        return $query->where('held_until', '>', now()->subHours(self::HOURS))->where('held_until', '<=', now())->whereIn('status', ['held', 'expired'])->count()
            >= max(1, (int) config('igr-public.forms.booking_unpaid_per_day', 3));
    }

    /** @return list<string> */
    private function ids(Workspace $workspace, Request $request): array
    {
        return array_values(array_filter((array) Cache::get(self::key($workspace, $request), []), 'is_string'));
    }

    private static function key(Workspace $workspace, Request $request): string
    {
        return 'igr-booking-unpaid:'.$workspace->id.':'.ClientIp::key($request);
    }
}
