<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Queries\ContactSearch;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los paquetes vendidos (0.83.0, docs/diseno/paquetes-sesiones.md §5): la lista de Agenda → Paquetes → Vendidos y la que use el CSV.
 * Quien no ve todos los contactos ve solo los de sus personas.
 *
 * - `active`: con sesiones por usar. `expiring`: de esos, los que vencen en 15 días. `unused`: de esos, sin ninguna usada.
 * - `finished`: ya usó todas o venció. `refunded`: devueltos. `pending`: con un enlace que todavía puede pagar.
 * - `all`: todos los que se pagaron o registraron.
 */
final class PurchaseList
{
    public const STATES = ['all', 'active', 'expiring', 'unused', 'finished', 'pending', 'refunded'];

    /** «Por vencer»: en cuántos días. */
    public const SOON_DAYS = 15;

    public const PER_PAGE = 30;

    /** @return Builder<PackagePurchase> */
    public function query(Workspace $ws, string $state = 'all', ?BookingPackage $package = null, string $q = ''): Builder
    {
        $query = $this->visible($ws, $package, $q);
        self::only($query, $state);

        // Sin el orden de `usable()`, que mira los que no vencen: la lista va de a páginas y no se puede saltar ninguno.
        return $state === 'expiring' ? $query->reorder('expires_at')->orderBy('id') : $query->reorder('id', 'desc');
    }

    /** @return array<string, int> cuántos hay en cada estado, con el paquete y la búsqueda de la pantalla */
    public function counts(Workspace $ws, ?BookingPackage $package = null, string $q = ''): array
    {
        $out = [];
        foreach (self::STATES as $state) {
            $query = $this->visible($ws, $package, $q);
            self::only($query, $state);
            $out[$state] = $query->count();
        }

        return $out;
    }

    /** @return Builder<PackagePurchase> */
    private function visible(Workspace $ws, ?BookingPackage $package, string $q): Builder
    {
        $people = Contact::query()->select('contacts.id')->whereColumn('contacts.id', 'package_purchases.contact_id');
        ContactAccess::scope($people);
        $query = PackagePurchase::query()->whereExists($people)->when($package !== null, fn (Builder $w) => $w->where('package_id', $package?->id));
        if (trim($q) !== '') {
            $found = Contact::query()->select('id');
            ContactSearch::apply($found, $ws, trim($q));
            $query->where(fn (Builder $w) => $w->whereIn('contact_id', $found)->orWhere('name', 'like', '%'.addcslashes(trim($q), '%_\\').'%'));
        }

        return $query;
    }

    /** @param  Builder<PackagePurchase>  $query */
    private static function only(Builder $query, string $state): void
    {
        match ($state) {
            'pending' => $query->where('status', 'pending')->whereExists(fn ($w) => $w->selectRaw('1')->from('payment_links as l')->whereColumn('l.workspace_id', 'package_purchases.workspace_id')
                ->whereColumn('l.id', 'package_purchases.payment_link_id')->where('l.status', 'pending')),
            'active' => $query->usable(),
            // Los mismos días que muestra la pantalla (`PackageExpiry::days`): al que le faltan 15 y unas horas también le faltan 15.
            'expiring' => $query->usable()->where('expires_at', '<', now()->addDays(self::SOON_DAYS + 1)),
            // La misma cuenta de `PackageFigures`: sin usar es que le quedan todas, también las que le regalaron.
            'unused' => $query->usable()->whereRaw("remaining >= sessions + GREATEST(0, (SELECT COALESCE(SUM(m.amount), 0) FROM package_movements m WHERE m.workspace_id = package_purchases.workspace_id AND m.purchase_id = package_purchases.id AND m.kind = 'adjust'))"),
            // Uno que venció hace minutos y la tarea de cada hora no ha cerrado también terminó.
            'finished' => $query->where(fn (Builder $w) => $w->whereIn('status', ['used', 'expired'])->orWhere(fn (Builder $x) => $x->where('status', 'active')->where('expires_at', '<=', now()))),
            'refunded' => $query->where('status', 'refunded'),
            default => $query->where('status', '!=', 'pending'),
        };
    }
}
