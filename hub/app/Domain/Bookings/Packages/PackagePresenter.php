<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Payments\Support\PaymentTexts;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;

/**
 * **La** forma de un paquete y de una compra para el panel, la página, la API y el agente (0.83.0, docs/diseno/paquetes-sesiones.md §4
 * y §5), con todas las cifras ya hechas: nadie más suma, resta ni divide.
 *
 * @phpstan-type Row array<string, mixed>
 */
final class PackagePresenter
{
    /** Las compras que se muestran de una persona. */
    public const PER_CONTACT = 50;

    public function __construct(private readonly PackageCatalog $catalog) {}

    /**
     * Los paquetes del negocio, con lo que vendió cada uno.
     *
     * @param  iterable<BookingPackage>  $packages
     * @return list<Row>
     */
    public function packages(Workspace $ws, iterable $packages): array
    {
        $packages = collect($packages)->values();
        $services = self::services($packages->flatMap(fn (BookingPackage $p) => $p->service_ids)->all());
        $sold = PackagePurchase::query()->whereIn('package_id', $packages->pluck('id')->all())->where('status', '!=', 'pending')->groupBy('package_id')
            ->selectRaw("package_id, COUNT(*) AS total, SUM(status = 'active') AS active")->toBase()->get()->keyBy('package_id');

        return array_values($packages->map(function (BookingPackage $p) use ($ws, $services, $sold): array {
            $row = $sold->get($p->id);

            return $this->package($ws, $p, $services) + ['sold' => (int) ($row->total ?? 0), 'in_use' => (int) ($row->active ?? 0)];
        })->all());
    }

    /**
     * Un paquete que se vende: lo que vale, lo que sale cada sesión y lo que se ahorra.
     *
     * @param  Collection<string, BookingService>|null  $services
     * @return Row
     */
    public function package(Workspace $ws, BookingPackage $p, ?Collection $services = null): array
    {
        $services ??= self::services($p->service_ids);
        $mine = array_values(array_filter(array_map(fn (string $id) => $services->get($id), $p->service_ids)));
        $currency = PackagePrices::currency($ws);

        return [
            'id' => $p->publicId(), 'name' => $p->name, 'services' => self::serviceRows($mine), 'sessions' => $p->sessions,
            'price' => (string) $p->price, 'plus_tax' => $p->plus_tax, 'currency' => $currency,
            'per_session' => PackagePrices::perSession($p->price, $p->sessions, $currency), 'savings' => PackagePrices::savings($p, $mine, $currency),
            'valid_days' => $p->valid_days, 'return_hours' => $p->return_hours, 'book_after_expiry' => $p->book_after_expiry,
            'on_page' => $p->on_page, 'on_chat' => $p->on_chat, 'offer_when' => $p->offer_when,
            'state' => $p->archived_at !== null ? 'archived' : ($p->active ? 'on_sale' : 'paused'),
            'issue' => $p->isOnSale() ? $this->catalog->problem($ws, $p) : null,
        ];
    }

    /**
     * Compras, con sus cifras. El nombre de la persona lo pone quien llama (`$people`), porque depende de lo que puede ver.
     *
     * @param  iterable<PackagePurchase>  $purchases
     * @return list<Row>
     */
    public function purchases(Workspace $ws, iterable $purchases): array
    {
        $purchases = collect($purchases)->values();
        $figures = PackageFigures::for($purchases->all());
        $services = self::services($purchases->flatMap(fn (PackagePurchase $p) => $p->service_ids)->all());
        $links = PaymentLink::query()->whereIn('id', $purchases->pluck('payment_link_id')->filter()->all())->get()->keyBy('id');

        return array_values($purchases->map(function (PackagePurchase $p) use ($ws, $figures, $services, $links): array {
            $link = $p->payment_link_id !== null ? $links->get($p->payment_link_id) : null;
            $f = $figures[$p->id];

            return [
                'id' => $p->publicId(), 'package_id' => PrefixedId::encode(BookingPackage::ID_PREFIX, $p->package_id), 'name' => $p->name,
                'status' => $p->status,
                'services' => self::serviceRows(array_values(array_filter(array_map(fn (string $id) => $services->get($id), $p->service_ids)))),
                'total' => $f['total'], 'used' => $f['used'], 'available' => $f['available'], 'lost' => $f['lost'],
                'left_text' => $p->status === 'pending' ? null : PackageTexts::left($p, $f),
                'price' => (string) $p->price, 'currency' => $p->currency, 'per_session' => PackagePrices::perSession($p->price, $p->sessions, $p->currency),
                'expires_at' => $p->expires_at?->toIso8601ZuluString(), 'expires_text' => PackageTexts::expires($ws, $p),
                'expires_in_days' => $p->status === 'active' && $p->expires_at !== null ? PackageExpiry::days($p->expires_at) : null,
                'return_hours' => $p->return_hours, 'valid_days' => $p->valid_days, 'book_after_expiry' => $p->book_after_expiry,
                'paid_at' => $p->paid_at?->toIso8601ZuluString(), 'created_at' => $p->created_at?->toIso8601ZuluString(),
                'counts' => $p->counts, 'via' => $p->via, 'manual' => $p->method !== null,
                'method' => $p->method !== null ? PaymentTexts::method($p->method) : ($link?->payment_method !== null ? PaymentTexts::method($link->payment_method) : null),
                'refunded' => $p->status === 'refunded' ? ['amount' => $p->refunded_amount, 'at' => $p->refunded_at?->toIso8601ZuluString()] : null,
                // Sin pagar: el enlace que tiene (o que venció) la persona.
                'link' => $p->status === 'pending' && $link !== null ? PaymentLinks::present($link) : null,
            ];
        })->all());
    }

    /** @return Row */
    public function purchase(Workspace $ws, PackagePurchase $p): array
    {
        return $this->purchases($ws, [$p])[0];
    }

    /**
     * Una compra con su libro, sus citas y lo que se propone devolver.
     *
     * @return Row
     */
    public function detail(Workspace $ws, PackagePurchase $p): array
    {
        $movements = PackageMovement::query()->where('purchase_id', $p->id)->orderBy('created_at')->orderBy('id')->get();
        $appointments = Appointment::query()->where('package_purchase_id', $p->id)->orderBy('starts_at')->orderBy('id')->get();
        $names = self::services($appointments->pluck('service_id')->unique()->all());
        $users = User::query()->whereIn('id', $movements->pluck('user_id')->push($p->created_by)->filter()->unique()->all())->pluck('name', 'id');
        $when = $appointments->pluck('starts_at', 'id');
        $back = $movements->where('kind', 'return')->pluck('appointment_id')->flip();
        $kept = PackagePrices::kept($p);

        return $this->purchase($ws, $p) + [
            'note' => $p->note, 'sold_by' => $p->created_by !== null ? $users->get($p->created_by) : null,
            'movements' => $movements->map(fn (PackageMovement $m): array => [
                'id' => $m->publicId(), 'kind' => $m->kind, 'amount' => $m->amount, 'at' => $m->created_at?->toIso8601ZuluString(),
                'by' => $m->user_id !== null ? $users->get($m->user_id) : null, 'reason' => $m->reason,
                'appointment_id' => $m->appointment_id !== null ? PrefixedId::encode(Appointment::ID_PREFIX, $m->appointment_id) : null,
                'appointment_at' => $m->appointment_id !== null ? $when->get($m->appointment_id)?->toIso8601ZuluString() : null,
            ])->all(),
            'appointments' => $appointments->map(fn (Appointment $a): array => [
                'id' => $a->publicId(), 'status' => $a->status, 'starts_at' => $a->starts_at->toIso8601ZuluString(), 'service' => $names->get($a->service_id)?->name,
                // Gastó una sesión y no ha vuelto: el equipo la puede devolver si no asistió o canceló tarde.
                'spent' => ! $back->has($a->id), 'returnable' => ! $back->has($a->id) && in_array($a->status, ['no_show', 'cancelled'], true) && $p->status !== 'refunded',
            ])->all(),
            'refund' => in_array($p->status, ['pending', 'refunded'], true) ? null : [
                'suggested' => PackagePrices::refund($p), 'max' => $kept, 'returned' => PackagePrices::returned($p), 'currency' => $p->currency,
                // Las citas que ya tiene agendadas con este paquete: devolverlo no las cancela.
                'scheduled' => self::scheduled($p),
            ],
        ];
    }

    /**
     * Los paquetes de una persona: primero los que puede usar (el que vence antes) y después los demás. Sin los que no terminó de
     * pagar, salvo que se pidan.
     *
     * @return list<Row>
     */
    public function forContact(Workspace $ws, Contact $contact, bool $withPending = false): array
    {
        $rows = PackagePurchase::query()->where('contact_id', $contact->id)->when(! $withPending, fn ($q) => $q->where('status', '!=', 'pending'))
            ->orderByRaw("FIELD(status, 'active', 'pending', 'used', 'expired', 'refunded')")->orderByRaw('expires_at IS NULL')->orderBy('expires_at')->orderByDesc('id')
            ->limit(self::PER_CONTACT)->get();

        return $this->purchases($ws, $rows);
    }

    /**
     * La sesión que usó una cita; null si no es de un paquete. `can_return`: el equipo la puede devolver (no asistió o canceló tarde).
     *
     * @return Row|null
     */
    public static function forAppointment(Appointment $a): ?array
    {
        $p = $a->payment_status === 'package' ? PackageReturn::purchase($a) : null;
        if ($p === null) {
            return null;
        }
        $returned = PackageReturn::returned($a);
        $f = PackageFigures::of($p);

        return [
            'purchase_id' => $p->publicId(), 'name' => $p->name, 'status' => $p->status, 'position' => PackageTexts::position($a), 'left_text' => PackageTexts::left($p),
            // Las mismas cifras, para lo que se le dice al equipo («Es la 4 de 10 de su paquete»).
            'session' => PackageFigures::position($a)['number'] ?? null, 'total' => $f['total'], 'available' => $f['available'],
            'expires_at' => $p->expires_at?->toIso8601ZuluString(), 'returned' => $returned, 'can_return' => ! $returned && in_array($a->status, ['no_show', 'cancelled'], true) && $p->status !== 'refunded',
            // Lo que pasaría si la cancela el cliente ahora; si la cancela el negocio, la sesión siempre vuelve.
            'returns_if_contact_cancels' => $a->isActive() && PackageReturn::onCancel($a, $p),
        ];
    }

    /** Citas por venir que se agendaron con ese paquete. */
    public static function scheduled(PackagePurchase $p): int
    {
        return Appointment::query()->where('package_purchase_id', $p->id)->whereIn('status', Appointment::ACTIVE)->where('starts_at', '>', now())->count();
    }

    /**
     * @param  array<int, string>  $ids
     * @return Collection<string, BookingService>
     */
    public static function services(array $ids): Collection
    {
        /** @var Collection<string, BookingService> $rows */
        $rows = $ids === [] ? collect() : BookingService::query()->whereIn('id', array_values(array_unique($ids)))->get()->keyBy('id')->toBase();

        return $rows;
    }

    /**
     * @param  list<BookingService>  $services
     * @return list<array{id: string, name: string, active: bool, color: string|null, slug: string}>
     */
    private static function serviceRows(array $services): array
    {
        return array_map(fn (BookingService $s): array => ['id' => $s->publicId(), 'name' => $s->name, 'active' => $s->active, 'color' => $s->color, 'slug' => $s->slug], $services);
    }
}
