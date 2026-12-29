<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Http\Public;

use App\Domain\Bookings\Access\BookingVisitor;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Domain\Bookings\Packages\PackageTexts;
use App\Domain\Bookings\Rules\BookingDecision;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\PlusTax;
use Illuminate\Support\Collection;

/**
 * Los paquetes en la página de reservas (0.83.0, docs/diseno/paquetes-sesiones.md §3.1): los que se venden y, para quien entró con su
 * enlace personal, los suyos con lo que le queda. Todas las cifras llegan hechas de `PackagePresenter` y `PackageTexts`. Sin paquetes
 * todo da vacío y la página queda como siempre. Corre con el espacio de trabajo activo.
 */
final class PackageCards
{
    public function __construct(private readonly PackageCatalog $catalog, private readonly PackagePresenter $presenter) {}

    /**
     * Los que se pueden comprar aquí; con `$service`, los que lo incluyen.
     *
     * @param  list<array{0: string, 1: string}>  $carry
     * @return list<array<string, mixed>>
     */
    public function forSale(Workspace $ws, string $key, BookingVisitor $visitor, array $carry, ?BookingService $service = null): array
    {
        return array_map(fn (BookingPackage $p): array => $this->card($ws, $p) + ['url' => self::buyUrl($key, $visitor, $p).BookingPageParts::query($carry)], $this->catalog->offered($ws, 'page', $service));
    }

    /** Uno que se vende en la página; null si no existe, no se vende aquí o no se puede cobrar: los tres se ven igual. */
    public function find(Workspace $ws, string $id): ?BookingPackage
    {
        return collect($this->catalog->offered($ws, 'page'))->first(fn (BookingPackage $p): bool => $p->publicId() === $id);
    }

    public static function buyUrl(string $key, BookingVisitor $visitor, BookingPackage $p): string
    {
        return BookingPageParts::base($key).$visitor->path('paquete/'.$p->publicId());
    }

    /**
     * Lo que se dice antes de comprarlo.
     *
     * @return array{name: string, sessions: string, services: list<string>, price: string, each: string, savings: string|null, valid: string, returns: string}
     */
    public function card(Workspace $ws, BookingPackage $p): array
    {
        $row = $this->presenter->package($ws, $p);

        return self::texts($p->name, $p->sessions, (array) $row['services'], $row['price'], $row['currency'], $row['per_session'], $row['savings'], $p->valid_days, $p->return_hours, $p->plus_tax);
    }

    /**
     * Lo mismo de una compra: con lo que se vendió, aunque el paquete haya cambiado.
     *
     * @return array{name: string, sessions: string, services: list<string>, price: string, each: string, savings: string|null, valid: string, returns: string}
     */
    public function bought(Workspace $ws, PackagePurchase $p): array
    {
        $row = $this->presenter->purchase($ws, $p);

        return self::texts($p->name, $p->sessions, (array) $row['services'], $row['price'], $row['currency'], $row['per_session'], null, $p->valid_days, $p->return_hours);
    }

    /**
     * Los suyos que todavía puede usar: «te quedan 6 de 10 · vence el 21 de marzo» y a dónde lleva «Agendar»: al servicio si solo
     * puede agendar uno, o a la lista. Sin `url`, hoy no hay ninguno para agendar con él.
     *
     * @param  list<array{service: BookingService, decision: BookingDecision}>  $offered  los servicios con la decisión de esa persona
     * @return list<array{name: string, left: string, expires: string|null, url: string|null}>
     */
    public function mine(Workspace $ws, string $key, BookingVisitor $visitor, array $offered): array
    {
        if ($visitor->contact === null) {
            return [];
        }
        $base = BookingPageParts::base($key);

        return array_values(PackagePurchase::query()->where('contact_id', $visitor->contact->id)->usable()->get()->map(function (PackagePurchase $p) use ($ws, $base, $visitor, $offered): array {
            $services = array_values(array_filter($offered, fn (array $r): bool => $r['decision']->allowed && in_array($p->id, array_map(fn (PackagePurchase $x) => $x->id, $r['decision']->packages), true)));

            return ['name' => $p->name, 'left' => PackageTexts::left($p), 'expires' => PackageTexts::expires($ws, $p), 'url' => match (count($services)) {
                0 => null,
                1 => $base.$visitor->path($services[0]['service']->slug),
                default => '#pane-title', // la lista de abajo: los que cubre dicen «Con tu paquete»
            }];
        })->all());
    }

    /**
     * @param  array<array-key, array{name: string, active: bool}>  $services
     * @return array{name: string, sessions: string, services: list<string>, price: string, each: string, savings: string|null, valid: string, returns: string}
     */
    private static function texts(string $name, int $sessions, array $services, string $price, string $currency, string $each, ?string $savings, ?int $days, ?int $hours, bool $tax = false): array
    {
        $active = Collection::make($services)->where('active', true)->pluck('name')->all();

        return [
            'name' => $name,
            'sessions' => trans_choice('{1} :count sesión|[2,*] :count sesiones', $sessions, ['count' => $sessions]),
            'services' => array_values(array_map(strval(...), $active)),
            'price' => PlusTax::add(BookingPageParts::money($price, $currency), $tax),
            'each' => (string) __(':amount por sesión', ['amount' => PlusTax::add(BookingPageParts::money($each, $currency), $tax)]),
            'savings' => $savings !== null ? (string) __('Ahorras :amount en cada una', ['amount' => BookingPageParts::money($savings, $currency)]) : null,
            'valid' => PackageTexts::valid($days),
            'returns' => PackageTexts::returns($hours),
        ];
    }
}
