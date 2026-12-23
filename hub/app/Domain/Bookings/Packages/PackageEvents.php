<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Los eventos de los paquetes (0.83.0, eventos.md v24): `package.*`, sin datos personales, para las automatizaciones, los grupos y la
 * historia de la persona. Salen cuando ya se guardó el cambio, una sola vez (el ID sale de la compra, la cita o el aviso), y un
 * problema al emitirlos nunca deshace una cita ni un pago.
 */
final class PackageEvents
{
    /** Cuánto se recuerda que un evento ya salió. */
    private const REMEMBER_DAYS = 90;

    /** Compró un paquete. Uno que se registra sin contar como venta, o con una fecha de hace más de dos días, no lo emite. */
    public static function purchased(Workspace $ws, PackagePurchase $p): void
    {
        if (! $p->counts || $p->paid_at === null || $p->paid_at->lt(now()->subHours(48))) {
            return;
        }
        self::emit($ws, $p, 'package.purchased', ['sessions' => $p->sessions, 'amount' => (string) $p->price, 'currency' => $p->currency,
            'source' => $p->via, 'manual' => $p->method !== null, 'expires_at' => $p->expires_at?->toIso8601ZuluString()], $p->id);
    }

    public static function used(Workspace $ws, PackagePurchase $p, Appointment $a, PackageMovement $movement): void
    {
        self::emit($ws, $p, 'package.used', ['appointment_id' => $a->publicId(), 'sessions_left' => $p->remaining], $movement->id);
    }

    /** Usó (o se le quitó) la última. Una vez por compra: si una sesión vuelve y se usa otra vez, no se repite. */
    public static function finished(Workspace $ws, PackagePurchase $p): void
    {
        self::emit($ws, $p, 'package.finished', ['sessions' => $p->sessions], $p->id);
    }

    /** @param  int  $days  uno de `PackageExpiry::MARKS` */
    public static function expiring(Workspace $ws, PackagePurchase $p, int $days): void
    {
        self::emit($ws, $p, 'package.expiring', ['days_left' => $days, 'sessions_left' => $p->remaining, 'expires_at' => $p->expires_at?->toIso8601ZuluString()],
            $p->id.':'.$days.':'.$p->expires_at?->getTimestamp());
    }

    public static function expired(Workspace $ws, PackagePurchase $p, int $lost): void
    {
        self::emit($ws, $p, 'package.expired', ['sessions_lost' => $lost], $p->id.':'.$p->expires_at?->getTimestamp());
    }

    /** @param  array<string, mixed>  $props */
    private static function emit(Workspace $ws, PackagePurchase $p, string $event, array $props, string $once): void
    {
        $props = ['purchase_id' => $p->publicId(), 'package_id' => PrefixedId::encode(BookingPackage::ID_PREFIX, $p->package_id), 'package_name' => $p->name] + $props;
        $contact = $p->contact_id;
        $id = Uuid::uuid5(Uuid::NAMESPACE_URL, 'igr:'.$event.':'.$once)->toString();
        DB::afterCommit(fn () => rescue(function () use ($ws, $event, $props, $contact, $id): void {
            // Un trabajo que se repite no lo escribe otra vez en la historia de la persona; si falló, el siguiente intento sí.
            $sent = RedisKey::for($ws->id, 'package_event:'.$id);
            if (! Cache::add($sent, 1, now()->addDays(self::REMEMBER_DAYS))) {
                return;
            }
            try {
                app(HubEvents::class)->emit($ws, $event, $props, $contact, BookingSettings::site($ws), eventId: $id);
            } catch (Throwable $e) {
                Cache::forget($sent);
                throw $e;
            }
        }));
    }
}
