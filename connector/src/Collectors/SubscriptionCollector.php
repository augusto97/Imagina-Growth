<?php
/**
 * Eventos de WooCommerce Subscriptions (connector/CLAUDE.md §6, docs/eventos.md §4.2, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Events\SubscriptionEvents;
use ImaginaGrowth\Connector\Support\Logger;

/**
 * `subscription.created`, `.renewed`, `.renewal_failed`, `.cancelled` y `.expired`. Solo se registra con WooCommerce
 * Subscriptions activo. Cada evento es una fila en el outbox (nunca HTTP en la petición) y su `event_id` es
 * determinista, así que un hook que se repite no duplica nada en el hub.
 */
final class SubscriptionCollector {

	/**
	 * Registra los hooks si WooCommerce Subscriptions está activo. Si todavía no cargó (orden de los plugins), lo
	 * vuelve a mirar al final de `plugins_loaded`.
	 */
	public static function register(): void {
		if ( self::active() ) {
			self::hooks();
			return;
		}
		if ( ! did_action( 'plugins_loaded' ) || doing_action( 'plugins_loaded' ) ) {
			add_action( 'plugins_loaded', array( self::class, 'register_late' ), 20 );
		}
	}

	/**
	 * Segundo intento, al final de `plugins_loaded`.
	 */
	public static function register_late(): void {
		if ( self::active() ) {
			self::hooks();
		}
	}

	/**
	 * ¿Está WooCommerce Subscriptions?
	 */
	public static function active(): bool {
		return function_exists( 'wcs_get_subscription' ) || class_exists( 'WC_Subscription' );
	}

	/**
	 * Los hooks de WooCommerce Subscriptions.
	 */
	private static function hooks(): void {
		add_action( 'woocommerce_checkout_subscription_created', array( self::class, 'on_created' ), 20, 1 );
		add_action( 'woocommerce_subscription_renewal_payment_complete', array( self::class, 'on_renewed' ), 20, 2 );
		add_action( 'woocommerce_subscription_renewal_payment_failed', array( self::class, 'on_renewal_failed' ), 20, 2 );
		add_action( 'woocommerce_subscription_status_cancelled', array( self::class, 'on_cancelled' ), 20, 1 );
		add_action( 'woocommerce_subscription_status_expired', array( self::class, 'on_expired' ), 20, 1 );
	}

	/**
	 * Suscripción creada en el checkout.
	 *
	 * @param mixed $subscription Suscripción.
	 */
	public static function on_created( mixed $subscription ): void {
		self::record( $subscription, static fn( SubscriptionEvents $e, \WC_Order $s ): array => $e->created( $s ) );
	}

	/**
	 * Renovación pagada.
	 *
	 * @param mixed $subscription Suscripción.
	 * @param mixed $last_order   Pedido de renovación.
	 */
	public static function on_renewed( mixed $subscription, mixed $last_order = null ): void {
		$renewal = $last_order instanceof \WC_Order ? $last_order : null;
		self::record( $subscription, static fn( SubscriptionEvents $e, \WC_Order $s ): array => $e->renewed( $s, $renewal ) );
	}

	/**
	 * Cobro de la renovación fallido.
	 *
	 * @param mixed $subscription Suscripción.
	 * @param mixed $last_order   Pedido de renovación.
	 */
	public static function on_renewal_failed( mixed $subscription, mixed $last_order = null ): void {
		$renewal = $last_order instanceof \WC_Order ? $last_order : null;
		self::record( $subscription, static fn( SubscriptionEvents $e, \WC_Order $s ): array => $e->renewal_failed( $s, $renewal ) );
	}

	/**
	 * Suscripción cancelada.
	 *
	 * @param mixed $subscription Suscripción.
	 */
	public static function on_cancelled( mixed $subscription ): void {
		self::record( $subscription, static fn( SubscriptionEvents $e, \WC_Order $s ): array => $e->ended( $s, 'cancelled' ) );
	}

	/**
	 * Suscripción vencida.
	 *
	 * @param mixed $subscription Suscripción.
	 */
	public static function on_expired( mixed $subscription ): void {
		self::record( $subscription, static fn( SubscriptionEvents $e, \WC_Order $s ): array => $e->ended( $s, 'expired' ) );
	}

	/**
	 * Arma y guarda el evento. Los errores nunca rompen la petición (un cobro de renovación, un webhook).
	 *
	 * @param mixed                                             $subscription Suscripción.
	 * @param callable(SubscriptionEvents, \WC_Order): array<string, mixed> $build        Constructor del sobre.
	 */
	private static function record( mixed $subscription, callable $build ): void {
		if ( ! $subscription instanceof \WC_Order || $subscription->get_id() <= 0 ) {
			return;
		}
		$factory = EventFactory::current();
		if ( null === $factory ) {
			return;
		}
		try {
			Recorder::record( $build( new SubscriptionEvents( $factory ), $subscription ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Error al registrar el evento de la suscripción: ' . $e->getMessage(), array( 'subscription' => $subscription->get_id() ) );
		}
	}
}
