<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use App\Domain\Bookings\Exceptions\BookingBusy;
use App\Domain\Bookings\Exceptions\PackageNotSellable;
use App\Domain\Bookings\Exceptions\PaymentLinkFailed;
use App\Domain\Bookings\Holds\AgendaLock;
use App\Domain\Bookings\Holds\HoldTeamNotice;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\PackageMovement;
use App\Domain\Bookings\Models\PackagePurchase;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Payments\Actions\CreatePaymentLink;
use App\Domain\Payments\Actions\SettlePaymentLink;
use App\Domain\Payments\Data\GatewayPayment;
use App\Domain\Payments\Jobs\CancelLinkAtGateway;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * **La** puerta para vender un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §3): con un enlace de pago (`link`) o registrando lo que
 * ya pagó en el negocio (`register`). La compra copia del paquete lo que se vendió; cambiarlo después no la toca.
 *
 * - Con enlace, la compra nace `pending` y no sirve hasta que entra el pago (`ApplyPackagePayment`). Pedirlo otra vez para la misma
 *   persona devuelve el mismo enlace mientras siga vivo y el paquete no haya cambiado.
 * - Registrada, nace activa. Es un cobro como los demás (`provider = manual`), salvo «No contar esta venta» o si no pagó nada:
 *   ahí no se crea ningún cobro, así ninguna cifra de ventas la puede sumar.
 * - El dinero cuenta aquí, completo y una sola vez: las citas que se hagan con el paquete no suman.
 */
final class SellPackage
{
    /** Lo que le debe quedar a un enlace para volver a mandarlo. */
    private const REUSE_MINUTES = 30;

    public function __construct(
        private readonly PackageCatalog $catalog,
        private readonly PackageLedger $ledger,
        private readonly CreatePaymentLink $create,
        private readonly SettlePaymentLink $settle,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * @param  'inbox'|'booking'|'api'|'ai'  $via  quién lo vendió: el equipo en un chat, la página o la ficha, otro sistema o el agente
     * @param  string|null  $userId  quien lo vende; null: la persona lo compra sola o lo manda el agente
     * @param  int|null  $hours  cuánto dura el enlace; null: 72
     * @param  string|null  $returnUrl  a dónde vuelve después de pagar; null: la página de la compra (`PackagePageLink`)
     * @param  string|null  $clientId  el del formulario: repetirlo devuelve la misma compra
     * @param  bool  $reuse  false: siempre una compra nueva. Lo que alguien escribe en la página no prueba quién es: con el enlace que esa
     *                       persona ya tenía, quien escribió su número vería cuándo lo paga
     *
     * @throws PackageNotSellable
     * @throws PaymentLinkFailed la pasarela no lo creó; el mensaje es para el equipo
     * @throws BookingBusy
     */
    public function link(Workspace $ws, BookingPackage $package, Contact $contact, string $via, ?Conversation $conversation = null, ?string $userId = null,
        ?int $hours = null, ?string $returnUrl = null, ?string $clientId = null, bool $reuse = true): PackageSale
    {
        return AgendaLock::hold('package:'.$contact->id, function () use ($ws, $package, $contact, $via, $conversation, $userId, $hours, $returnUrl, $clientId, $reuse): PackageSale {
            $same = self::same($clientId);
            if ($same !== null) {
                return new PackageSale($same, PaymentLink::query()->findOrFail($same->payment_link_id), false);
            }
            $this->guard($ws, $package, withLink: true);
            $live = $reuse ? $this->live($package, $contact) : null;
            if ($live !== null) {
                return $live;
            }
            $purchase = $this->purchase($ws, $package, $contact, Decimal::of($package->price), $via, $userId, $clientId);
            try {
                $link = $this->create->handle($contact, $conversation, null, [
                    'concept' => __('Paquete: :package', ['package' => $package->name]), 'amount' => $package->price, 'hours' => $hours,
                    'package_purchase_id' => $purchase->id, 'return_url' => $returnUrl ?? PackagePageLink::url($ws, $purchase),
                ], $via, $userId);
            } catch (Throwable $e) {
                $purchase->delete();
                throw new PaymentLinkFailed(HoldTeamNotice::whyLinkFailed($e), previous: $e);
            }
            $purchase->forceFill(['payment_link_id' => $link->id])->save();
            $this->audit->handle('package.link', $purchase, ['package' => $package->name, 'link' => $link->publicId(), 'amount' => $purchase->price, 'currency' => $purchase->currency], $ws->id, null, $userId);

            return new PackageSale($purchase, $link, true);
        });
    }

    /**
     * «Registrar una compra»: lo que ya pagó en el negocio, hoy o antes.
     *
     * @throws PackageNotSellable
     * @throws ValidationException un dato no sirve
     * @throws BookingBusy
     */
    public function register(Workspace $ws, BookingPackage $package, Contact $contact, ManualSale $sale, string $userId): PackagePurchase
    {
        return AgendaLock::hold('package:'.$contact->id, function () use ($ws, $package, $contact, $sale, $userId): PackagePurchase {
            $same = self::same($sale->clientId);
            if ($same !== null) {
                return $same;
            }
            $this->guard($ws, $package, withLink: false);
            $amount = Decimal::of($sale->amount);
            [$paidAt, $expiresAt] = self::dates($ws, $package, $sale);
            if ($sale->alreadyUsed < 0 || $sale->alreadyUsed >= $package->sessions) {
                throw ValidationException::withMessages(['already_used' => __('Escribe menos de :count: es lo que trae el paquete.', ['count' => $package->sessions])]);
            }
            $counts = $sale->counts && (float) $amount > 0;
            [$purchase, $link] = DB::transaction(function () use ($ws, $package, $contact, $sale, $userId, $amount, $paidAt, $expiresAt, $counts): array {
                $purchase = $this->purchase($ws, $package, $contact, $amount, 'booking', $userId, $sale->clientId, ['counts' => $counts, 'method' => $sale->method,
                    'note' => trim((string) $sale->note) !== '' ? mb_substr(trim((string) $sale->note), 0, 255) : null]);
                $link = $counts ? $this->charge($purchase, $sale, $userId) : null;
                if ($link !== null) {
                    $purchase->forceFill(['payment_link_id' => $link->id])->save();
                }
                $this->ledger->open($purchase, $paidAt, $sale->alreadyUsed, $expiresAt, $userId);

                return [$purchase, $link];
            });
            if ($link !== null) {
                $this->receive($purchase, $link, $sale->method, $paidAt);
            }
            $this->audit->handle('package.registered', $purchase, ['package' => $package->name, 'amount' => $amount, 'currency' => $purchase->currency, 'method' => $sale->method,
                'counts' => $counts, 'already_used' => $sale->alreadyUsed], $ws->id, null, $userId);
            PackageEvents::purchased($ws, $purchase);

            return $purchase;
        });
    }

    /** ¿Se puede vender hoy? Registrar una compra de antes se deja aunque el paquete esté en pausa o archivado. */
    private function guard(Workspace $ws, BookingPackage $package, bool $withLink): void
    {
        if ($withLink && ! $package->isOnSale()) {
            throw new PackageNotSellable('paused', __('Este paquete no se está vendiendo. Actívalo en Agenda → Paquetes.'));
        }
        $problem = $this->catalog->problem($ws, $package);
        match (true) {
            $problem === 'services' => throw new PackageNotSellable('services', __('Ninguno de los servicios de este paquete está activo. Revísalo en Agenda → Paquetes.')),
            $withLink && $problem === 'account' => throw new PackageNotSellable('account', __('Conecta Mercado Pago o Wompi en Conexiones → Cobros para vender paquetes con un enlace.')),
            $withLink && $problem === 'currency' => throw new PackageNotSellable('currency', __('Tu cuenta de cobros usa otra moneda. Conecta una en :currency en Conexiones → Cobros.', ['currency' => PackagePrices::currency($ws)])),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $more */
    private function purchase(Workspace $ws, BookingPackage $package, Contact $contact, string $price, string $via, ?string $userId, ?string $clientId, array $more = []): PackagePurchase
    {
        return PackagePurchase::query()->create($more + [
            'workspace_id' => $ws->id, 'package_id' => $package->id, 'contact_id' => $contact->id, 'name' => $package->name, 'service_ids' => $package->service_ids,
            'sessions' => $package->sessions, 'price' => $price, 'currency' => PackagePrices::currency($ws), 'valid_days' => $package->valid_days,
            'return_hours' => $package->return_hours, 'book_after_expiry' => $package->book_after_expiry, 'via' => $via, 'created_by' => $userId, 'client_id' => $clientId,
        ]);
    }

    /**
     * El enlace que ya tiene para comprar ese mismo paquete. Si el paquete cambió desde entonces, el viejo se cierra en la pasarela
     * (si alguien lo alcanza a pagar, igual recibe lo que compró) y se crea otro.
     */
    private function live(BookingPackage $package, Contact $contact): ?PackageSale
    {
        foreach (PackagePurchase::query()->where('contact_id', $contact->id)->where('package_id', $package->id)->where('status', 'pending')->orderByDesc('id')->get() as $purchase) {
            $link = $purchase->payment_link_id !== null ? PaymentLink::query()->find($purchase->payment_link_id) : null;
            if ($link === null || ! $link->isPending() || $link->url === null) {
                continue;
            }
            if ($link->processing_at !== null) {
                throw new PackageNotSellable('processing', __('Hay un pago en proceso: espera a que el banco lo confirme.'));
            }
            if ($purchase->typed()) {
                continue; // la empezó alguien que escribió sus datos en la página: ese enlace es solo de quien la empezó
            }
            if (self::fits($package, $purchase, $link)) {
                return new PackageSale($purchase, $link, false);
            }
            CancelLinkAtGateway::for($link->workspace_id, $link->id);
        }

        return null;
    }

    /**
     * El enlace que ya tiene por ese mismo paquete y se le puede mandar otra vez, o que está pagando (`processing_at`), sin tocar nada
     * (0.90.0): si la IA tiene que pedir permiso para venderlo, repetirlo no lo pide de nuevo.
     */
    public static function reusable(BookingPackage $package, Contact $contact): ?PaymentLink
    {
        foreach (PackagePurchase::query()->where('contact_id', $contact->id)->where('package_id', $package->id)->where('status', 'pending')->orderByDesc('id')->get() as $purchase) {
            $link = $purchase->payment_link_id !== null ? PaymentLink::query()->find($purchase->payment_link_id) : null;
            if ($link !== null && $link->isPending() && $link->url !== null && ($link->processing_at !== null || (! $purchase->typed() && self::fits($package, $purchase, $link)))) {
                return $link;
            }
        }

        return null;
    }

    /** ¿Sigue siendo ese paquete y le queda tiempo para pagarlo? */
    private static function fits(BookingPackage $package, PackagePurchase $purchase, PaymentLink $link): bool
    {
        return self::unchanged($package, $purchase) && ($link->expires_at === null || $link->expires_at->gt(now()->addMinutes(self::REUSE_MINUTES)));
    }

    private static function unchanged(BookingPackage $package, PackagePurchase $p): bool
    {
        return $p->name === $package->name && $p->sessions === $package->sessions && Decimal::equals((string) $p->price, (string) $package->price)
            && $p->valid_days === $package->valid_days && $p->return_hours === $package->return_hours && $p->book_after_expiry === $package->book_after_expiry
            && $p->service_ids === $package->service_ids;
    }

    private static function same(?string $clientId): ?PackagePurchase
    {
        return $clientId !== null ? PackagePurchase::query()->where('client_id', $clientId)->first() : null;
    }

    /**
     * Cuándo pagó y hasta cuándo lo puede usar.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable|null} la segunda, null si vence cuando dice el paquete
     */
    private static function dates(Workspace $ws, BookingPackage $package, ManualSale $sale): array
    {
        $now = CarbonImmutable::now($ws->timezone ?: 'America/Bogota');
        $day = $sale->paidOn?->shiftTimezone($now->getTimezone())->startOfDay();
        if ($day !== null && $day->isAfter($now)) {
            throw ValidationException::withMessages(['paid_on' => __('Elige hoy o un día de antes.')]);
        }
        $paidAt = $day === null || $day->isSameDay($now) ? $now : $day->setTime(12, 0);
        $expiresAt = $sale->expiresOn !== null ? PackageLedger::endOfDay($ws, $sale->expiresOn->shiftTimezone($now->getTimezone())) : null;
        if ($expiresAt !== null && ! $expiresAt->isFuture()) {
            throw ValidationException::withMessages(['expires_on' => __('Elige una fecha de hoy en adelante.')]);
        }
        if ($expiresAt === null && $package->valid_days !== null && ! PackageLedger::endOfDay($ws, $paidAt, $package->valid_days)->isFuture()) {
            throw ValidationException::withMessages(['expires_on' => __('Con esa fecha el paquete ya venció. Elige hasta cuándo lo puede usar.')]);
        }

        return [$paidAt, $expiresAt];
    }

    /** El cobro de lo que pagó en el negocio. */
    private function charge(PackagePurchase $purchase, ManualSale $sale, string $userId): PaymentLink
    {
        return PaymentLink::query()->create([
            'workspace_id' => $purchase->workspace_id, 'provider' => PaymentLink::MANUAL, 'contact_id' => $purchase->contact_id, 'kind' => 'payment',
            'concept' => mb_substr((string) __('Paquete: :package', ['package' => $purchase->name]), 0, 120), 'amount' => $purchase->price, 'currency' => $purchase->currency,
            'status' => 'pending', 'created_via' => 'booking', 'created_by' => $userId, 'package_purchase_id' => $purchase->id,
            'note' => $purchase->note, 'external_id' => $sale->clientId,
            // Nunca espera un pago: si algo se corta aquí, vence en la siguiente revisión en vez de quedar «pendiente».
            'expires_at' => now(),
        ]);
    }

    /** Lo marca pagado. Si no se puede, no queda ni el paquete ni el cobro. */
    private function receive(PackagePurchase $purchase, PaymentLink $link, string $method, CarbonImmutable $paidAt): void
    {
        try {
            $this->settle->handle($link, new GatewayPayment('manual:'.$link->id, 'approved', (string) $link->amount, $link->currency, $method, $paidAt));
        } catch (Throwable $e) {
            if ($link->refresh()->status !== 'paid') {
                DB::transaction(function () use ($purchase, $link): void {
                    PackageMovement::query()->where('purchase_id', $purchase->id)->delete();
                    $purchase->delete();
                    $link->delete();
                });
            }
            throw $e;
        }
    }
}
