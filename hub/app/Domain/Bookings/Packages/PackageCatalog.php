<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Los paquetes que se venden (0.83.0, docs/diseno/paquetes-sesiones.md §2 y §3) y dónde: la página, el chat y el panel preguntan aquí.
 * Sin paquetes creados todo devuelve vacío y nada cambia.
 */
final class PackageCatalog
{
    public function __construct(private readonly Entitlements $entitlements) {}

    /**
     * Los que se pueden comprar en ese lugar, por nombre. En la página y en el chat, solo los que se pueden cobrar con un
     * enlace. Con `$service`, solo los que cubren ese servicio.
     *
     * @param  'page'|'chat'|'panel'  $place
     * @return list<BookingPackage>
     */
    public function offered(Workspace $ws, string $place, ?BookingService $service = null): array
    {
        $rows = BookingPackage::query()->onSale()->when($place === 'page', fn ($q) => $q->where('on_page', true))->when($place === 'chat', fn ($q) => $q->where('on_chat', true))
            ->orderBy('name')->orderBy('id')->get()->all();
        if ($rows === [] || ! $this->entitlements->allows($ws, 'bookings')) {
            return [];
        }

        return array_values(array_filter($rows, fn (BookingPackage $p): bool => ($service === null || in_array($service->id, $p->service_ids, true))
            && ($place === 'panel' || $this->problem($ws, $p) === null)));
    }

    /** ¿El negocio usa paquetes? Tiene alguno creado o ya vendió. Sin ninguno, sus condiciones y tarjetas no aparecen en el panel. */
    public static function used(): bool
    {
        return BookingPackage::query()->exists() || PackagePurchase::query()->exists();
    }

    /**
     * Qué impide venderlo con un enlace, para avisarlo en su tarjeta: ninguno de sus servicios está activo, falta conectar los
     * cobros o la cuenta cobra en otra moneda. Registrar una compra a mano solo mira los servicios.
     *
     * @return 'services'|'account'|'currency'|null
     */
    public function problem(Workspace $ws, BookingPackage $package): ?string
    {
        if (! BookingService::query()->whereKey($package->service_ids)->where('active', true)->exists()) {
            return 'services';
        }
        $account = PaymentAccount::preferred();

        return $account === null ? 'account' : (strtoupper($account->currency) !== PackagePrices::currency($ws) ? 'currency' : null);
    }
}
