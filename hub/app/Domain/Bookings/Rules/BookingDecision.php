<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Rules;

use App\Domain\Bookings\Models\PackagePurchase;
use App\Support\Money\Decimal;
use Carbon\CarbonImmutable;

/** Si una persona puede agendar un servicio y si lo paga (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.1). La da `BookingRules`. */
final readonly class BookingDecision
{
    /**
     * @param  bool  $allowed  si lo puede agendar
     * @param  string|null  $reason  por qué no: inactive | plan | restricted | place | max_reached | payment_off | package_expires (0.83.0, su
     *                               paquete vence antes de esa hora) | package_used (usó la última sesión mientras tanto)
     * @param  string  $payment  none (no se cobra) | before (paga antes) | free (se cobra, pero esta persona no paga) | package (0.83.0, usa una
     *                           sesión de su paquete)
     * @param  string|null  $amount  lo que paga ahora, solo con `before` («80000.00»); con anticipo, el anticipo
     * @param  string|null  $currency  la moneda de `amount` y de `total`
     * @param  int  $holdMinutes  cuánto se le guarda la hora mientras paga
     * @param  string|null  $because  la etiqueta o el grupo que le dio el acceso o la gratuidad, para «Probar con una persona»
     * @param  string|null  $total  lo que vale el servicio, solo con `before` (0.82.0); igual a `amount` si paga todo
     * @param  list<PackagePurchase>  $packages  con `package`, sus paquetes con saldo para ese servicio, primero el que vence antes (0.83.0)
     * @param  self|null  $otherwise  con `package`, lo que pasaría sin usarlo: si paga antes, cuánto (0.83.0)
     */
    public function __construct(
        public bool $allowed,
        public ?string $reason = null,
        public string $payment = 'none',
        public ?string $amount = null,
        public ?string $currency = null,
        public int $holdMinutes = 30,
        public ?string $because = null,
        public ?string $total = null,
        public array $packages = [],
        public ?self $otherwise = null,
    ) {}

    /** El paquete del que saldría la sesión (0.83.0); null si no usa uno. */
    public function package(): ?PackagePurchase
    {
        return $this->payment === 'package' ? ($this->packages[0] ?? null) : null;
    }

    /** El que vence de último (0.83.0): con `package_expires`, hasta cuándo puede agendar. */
    public function lastPackage(): ?PackagePurchase
    {
        return $this->payment === 'package' && $this->packages !== [] ? $this->packages[count($this->packages) - 1] : null;
    }

    /**
     * La misma decisión para una hora concreta (0.83.0): un paquete solo sirve hasta que vence, salvo que el negocio lo deje. Si
     * ninguno alcanza, no puede (`package_expires`) y conserva sus paquetes para decirle hasta cuándo.
     */
    public function at(CarbonImmutable $start): self
    {
        if ($this->payment !== 'package') {
            return $this;
        }
        $usable = array_values(array_filter($this->packages, fn (PackagePurchase $p): bool => $p->allowsAt($start)));

        return $usable === [] ? $this->denied('package_expires')
            : new self($this->allowed, $this->reason, $this->payment, $this->amount, $this->currency, $this->holdMinutes, $this->because, $this->total, $usable, $this->otherwise);
    }

    /** Hasta cuándo puede quedar la cita con alguno de sus paquetes (0.83.0); null, sin límite o no usa uno. */
    public function bookableUntil(): ?CarbonImmutable
    {
        $until = null;
        foreach ($this->payment === 'package' ? $this->packages : [] as $package) {
            $limit = $package->bookableUntil();
            if ($limit === null) {
                return null;
            }
            $until = $until === null || $limit->isAfter($until) ? $limit : $until;
        }

        return $until;
    }

    /** Lo que queda para después de reservar: «0.00» si paga todo o no paga. */
    public function balance(): string
    {
        return $this->total === null || $this->amount === null || (float) $this->total <= (float) $this->amount ? '0.00' : Decimal::sub($this->total, $this->amount);
    }

    /** La misma decisión, pero que no puede, con lo que pagaría. */
    public function denied(string $reason): self
    {
        return new self(false, $reason, $this->payment, $this->amount, $this->currency, $this->holdMinutes, total: $this->total, packages: $this->packages, otherwise: $this->otherwise);
    }
}
