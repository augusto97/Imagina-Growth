<?php

declare(strict_types=1);

namespace App\Domain\Billing\Gateways;

use App\Domain\Billing\Models\BillingInvoice;
use App\Domain\Billing\Models\BillingSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Una pasarela con la que la plataforma cobra sus planes (0.74.0, modulos.md M21). No es la del negocio
 * (`App\Domain\Payments`): aquí las llaves son las de la plataforma (Plataforma → Ajustes → Cobros).
 */
interface BillingGateway
{
    public const MERCADOPAGO = 'mercadopago';

    public const PAYPAL = 'paypal';

    public const ALL = [self::MERCADOPAGO, self::PAYPAL];

    public function name(): string;

    /** ¿Están guardadas sus llaves? */
    public function configured(): bool;

    /** ¿Puede cobrar en esa moneda? */
    public function charges(string $currency): bool;

    /** ¿Son cuentas de prueba? Los cobros no son de verdad. */
    public function test(): bool;

    /**
     * «Probar la conexión».
     *
     * @return array{name: string|null, currency: string|null, test: bool}
     */
    public function verify(): array;

    /**
     * Crea la suscripción y devuelve dónde la autoriza la persona.
     *
     * @return array{external_id: string, external_plan_id: string|null, url: string}
     */
    public function createSubscription(BillingSubscription $subscription, string $returnUrl): array;

    /** null: la pasarela no la conoce. */
    public function subscription(BillingSubscription $subscription): ?GatewaySubscription;

    /**
     * Sus cobros desde esa fecha, del más viejo al más nuevo.
     *
     * @return list<GatewayCharge>
     */
    public function subscriptionCharges(BillingSubscription $subscription, CarbonImmutable $since): array;

    /** No cobra más. Pedirlo dos veces no es un error. */
    public function cancelSubscription(BillingSubscription $subscription): void;

    /** La factura del último cobro fallido se pagó por fuera: que no la cobre otra vez junto con el siguiente. */
    public function forgive(BillingSubscription $subscription): void;

    /**
     * El pago suelto de una factura.
     *
     * @return array{external_id: string, url: string}
     */
    public function createCheckout(BillingInvoice $invoice, string $returnUrl): array;

    /**
     * Los pagos de una factura que la persona abrió en la pasarela (`$checkoutId`, de `createCheckout`). En PayPal,
     * además, cobra la orden que ya aprobó.
     *
     * @return list<GatewayCharge>
     */
    public function invoicePayments(BillingInvoice $invoice, string $checkoutId): array;

    /** Un pago por su id (Mercado Pago). */
    public function payment(string $id): ?GatewayCharge;

    /** A qué suscripción de la pasarela pertenece un cobro. */
    public function subscriptionOfCharge(string $chargeId): ?string;

    /** A qué suscripción de la pasarela pertenece un pago (Mercado Pago). */
    public function subscriptionOfPayment(GatewayCharge $payment): ?string;

    /**
     * Los pagos que cambiaron en la cuenta desde esa fecha, sean nuestros o no: con esto se encuentran las devoluciones y los
     * pagos cuyo aviso se perdió (Mercado Pago).
     *
     * @return iterable<GatewayCharge>
     */
    public function changedPayments(CarbonImmutable $since): iterable;

    /** @return list<string> los pagos de un contracargo (Mercado Pago) */
    public function chargebackPayments(string $id): array;

    /** El enlace de pago ya no sirve: la factura se pagó, se anuló o se abrió otro. Pedirlo dos veces no es un error. */
    public function closeCheckout(string $checkoutId): void;

    /** ¿El aviso viene de la pasarela? */
    public function authentic(Request $request): bool;

    public function event(Request $request): ?GatewayEvent;
}
