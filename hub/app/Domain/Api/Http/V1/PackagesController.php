<?php

declare(strict_types=1);

namespace App\Domain\Api\Http\V1;

use App\Domain\Api\Support\ApiError;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Packages\PackagePresenter;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paquetes de sesiones (0.83.0) desde otro sistema: los que vende el negocio y los que ya compraron sus clientes, con las mismas cifras
 * del panel. Solo se leen: venderlos, ajustarlos y devolverlos se hace en la Agenda.
 */
#[Group('Paquetes de sesiones', weight: 8)]
final class PackagesController
{
    use Paginates;

    public function __construct(private readonly CurrentWorkspace $current, private readonly PackagePresenter $present) {}

    /**
     * Listar paquetes
     *
     * Los paquetes de sesiones de la agenda con su precio, lo que vale cada sesión y los servicios donde sirven. `state` es `on_sale`
     * (se vende), `paused` o `archived`; sin el filtro, van todos. Requiere `appointments:read`.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['state' => ['sometimes', Rule::in(['on_sale', 'paused', 'archived'])], 'limit' => ['sometimes', 'integer', 'min:1', 'max:100']]);
        $query = BookingPackage::query();
        match ($request->query('state')) {
            'archived' => $query->whereNotNull('archived_at'),
            'on_sale' => $query->whereNull('archived_at')->where('active', true),
            'paused' => $query->whereNull('archived_at')->where('active', false),
            default => null,
        };

        return $this->paginateMany($query, $request, fn (array $rows): array => array_map(self::package(...), $this->present->packages($this->current->get(), $rows), $rows));
    }

    /**
     * Listar paquetes comprados
     *
     * Con sus sesiones: `sessions_total` son siempre `sessions_used` más `sessions_left` más `sessions_lost` (las que se perdieron al
     * vencer o al devolver el paquete). Filtros: `contact_id`, `package_id`, `status` (`active`, `used`, `expired`, `refunded` o
     * `pending`, el que todavía no ha pagado) y `updated_since`; sin `status`, van todos menos los que no se han pagado. Requiere
     * `appointments:read`.
     */
    public function purchases(Request $request): JsonResponse
    {
        $request->validate([
            'contact_id' => ['sometimes', 'string', 'max:40'],
            'package_id' => ['sometimes', 'string', 'max:40'],
            'status' => ['sometimes', Rule::in(PackagePurchase::STATUSES)],
            'updated_since' => ['sometimes', 'date'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = PackagePurchase::query();
        foreach (['contact_id' => 'ct', 'package_id' => BookingPackage::ID_PREFIX] as $column => $prefix) {
            if (is_string($id = $request->query($column))) {
                $query->where($column, PrefixedId::decode($prefix, $id) ?? '-');
            }
        }
        is_string($status = $request->query('status')) ? $query->where('status', $status) : $query->where('status', '!=', 'pending');
        if (($since = $this->since($request, 'updated_since')) !== null) {
            $query->where('updated_at', '>=', $since);
        }

        return $this->paginateMany($query, $request, $this->rows(...));
    }

    /**
     * Ver un paquete comprado
     *
     * Requiere `appointments:read`.
     */
    public function purchase(string $purchase): JsonResponse
    {
        $model = PackagePurchase::findByPublicId($purchase);

        return $model === null ? ApiError::make(404, 'not_found', __('No existe ese paquete comprado.')) : new JsonResponse(['data' => $this->rows([$model])[0]]);
    }

    /**
     * @param  list<PackagePurchase>  $purchases
     * @return list<array<string, mixed>>
     */
    private function rows(array $purchases): array
    {
        return array_map(fn (array $row, PackagePurchase $p): array => [
            'id' => $row['id'],
            'package_id' => $row['package_id'],
            'contact_id' => PrefixedId::encode('ct', $p->contact_id),
            'name' => $row['name'],
            'status' => $row['status'],
            'service_ids' => array_map(fn (string $id): string => PrefixedId::encode('bs', $id), $p->service_ids),
            'sessions_total' => $row['total'],
            'sessions_used' => $row['used'],
            'sessions_left' => $row['available'],
            'sessions_lost' => $row['lost'],
            'price' => Presenters::money($p->price),
            'currency' => $p->currency,
            'source' => $p->via,
            'manual' => $row['manual'],
            'counts_as_sale' => $p->counts,
            'payment_link_id' => $p->payment_link_id !== null ? PrefixedId::encode('pyl', $p->payment_link_id) : null,
            'purchased_at' => Presenters::date($p->paid_at),
            'expires_at' => Presenters::date($p->expires_at),
            'refunded_amount' => Presenters::money($p->refunded_amount),
            'refunded_at' => Presenters::date($p->refunded_at),
            'created_at' => Presenters::date($p->created_at),
            'updated_at' => Presenters::date($p->getAttribute('updated_at')),
        ], $this->present->purchases($this->current->get(), $purchases), $purchases);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function package(array $row, BookingPackage $p): array
    {
        return [
            'id' => $row['id'],
            'name' => $row['name'],
            'state' => $row['state'],
            'service_ids' => array_column($row['services'], 'id'),
            'sessions' => $row['sessions'],
            'price' => $row['price'],
            'plus_tax' => $row['plus_tax'],
            'currency' => $row['currency'],
            'price_per_session' => $row['per_session'],
            'valid_days' => $row['valid_days'],
            'return_hours' => $row['return_hours'],
            'on_page' => $row['on_page'],
            'on_chat' => $row['on_chat'],
            'sold' => $row['sold'],
            'in_use' => $row['in_use'],
            'created_at' => Presenters::date($p->getAttribute('created_at')),
            'updated_at' => Presenters::date($p->getAttribute('updated_at')),
        ];
    }
}
