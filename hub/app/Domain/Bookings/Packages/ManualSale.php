<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Packages;

use Carbon\CarbonImmutable;

/** Lo que el equipo escribe en «Registrar una compra» (0.83.0, docs/diseno/paquetes-sesiones.md §3). */
final readonly class ManualSale
{
    /**
     * @param  string  $amount  lo que pagó; «0» si fue un regalo
     * @param  string  $method  uno de `PaymentTexts::MANUAL_METHODS`
     * @param  CarbonImmutable|null  $paidOn  el día que pagó, en la zona del negocio; null: hoy
     * @param  int  $alreadyUsed  «Ya había usado N»
     * @param  bool  $counts  false: «No contar esta venta»
     * @param  CarbonImmutable|null  $expiresOn  hasta qué día lo puede usar, si no es lo que da el paquete
     * @param  string|null  $clientId  el del formulario: repetirlo no registra otra
     */
    public function __construct(
        public string $amount,
        public string $method,
        public ?CarbonImmutable $paidOn = null,
        public int $alreadyUsed = 0,
        public bool $counts = true,
        public ?CarbonImmutable $expiresOn = null,
        public ?string $note = null,
        public ?string $clientId = null,
    ) {}
}
