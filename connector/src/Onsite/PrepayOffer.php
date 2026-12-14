<?php
/**
 * Oferta de pago anticipado de un pedido contraentrega (`order.prepay_offer`, hub 0.48.0, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\OrderGuard;
use ImaginaGrowth\Connector\Support\Dates;

/**
 * Guarda el estado de la oferta en la meta `igr_prepay` del pedido (JSON) y, mientras está abierta:
 *
 * - En la página de pago (`order-pay`) de ese pedido no se ofrece la contraentrega
 *   (`woocommerce_available_payment_gateways`).
 * - WooCommerce no lo cancela por «pedido sin pagar» al vencer el tiempo de reserva del stock
 *   (`woocommerce_cancel_unpaid_order`): era un pedido contraentrega que ya estaba confirmado.
 * - Cuando el pedido se paga (tiene fecha de pago; la oferta la borra al abrirse), la meta queda cerrada con `paid_at`.
 *
 * Solo lee el pedido con la API de `WC_Order` (HPOS) y nunca llama al hub.
 */
final class PrepayOffer {

	public const META = 'igr_prepay';

	public const OPEN     = 'open';
	public const PAID     = 'paid';
	public const REVERTED = 'reverted';
	public const CLOSED   = 'closed';

	/**
	 * Pedidos que el comando devolvió a su estado anterior en esta petición: WooCommerce no repite los correos de
	 * «pedido nuevo», «procesando» ni «en espera».
	 *
	 * @var array<int, true>
	 */
	private static array $quiet = array();

	/**
	 * Registra los hooks (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'hide_cod' ), 20, 1 );
		add_filter( 'woocommerce_cancel_unpaid_order', array( self::class, 'keep_unpaid' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'maybe_close' ), 5, 4 );
	}

	/**
	 * La oferta guardada en el pedido, o null si nunca tuvo una.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<string, mixed>|null
	 */
	public static function get( \WC_Order $order ): ?array {
		$raw = $order->get_meta( self::META, true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return null;
		}
		$offer = json_decode( $raw, true );
		return is_array( $offer ) && is_string( $offer['state'] ?? null ) ? $offer : null;
	}

	/**
	 * Escribe la oferta en el pedido (sin guardar).
	 *
	 * @param \WC_Order            $order Pedido.
	 * @param array<string, mixed> $offer Oferta.
	 */
	public static function put( \WC_Order $order, array $offer ): void {
		$order->update_meta_data( self::META, (string) wp_json_encode( $offer ) );
	}

	/**
	 * ¿Tiene la oferta abierta?
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function is_open( \WC_Order $order ): bool {
		return self::OPEN === ( self::get( $order )['state'] ?? null );
	}

	/**
	 * Quita la contraentrega en la página de pago de un pedido con la oferta abierta.
	 *
	 * @param mixed $gateways Pasarelas disponibles.
	 * @return mixed
	 */
	public static function hide_cod( mixed $gateways ): mixed {
		if ( ! is_array( $gateways ) || array() === $gateways || ! function_exists( 'is_wc_endpoint_url' ) || ! is_wc_endpoint_url( 'order-pay' ) ) {
			return $gateways;
		}
		global $wp;
		$var      = (string) ( WC()->query->get_query_vars()['order-pay'] ?? 'order-pay' );
		$order_id = $wp instanceof \WP ? absint( $wp->query_vars[ $var ] ?? 0 ) : 0;
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! self::is_open( $order ) ) {
			return $gateways;
		}
		foreach ( OrderGuard::cod_methods() as $method ) {
			unset( $gateways[ $method ] );
		}
		return $gateways;
	}

	/**
	 * WooCommerce no cancela por falta de pago un pedido con la oferta abierta.
	 *
	 * @param mixed $cancel ¿Cancelarlo?
	 * @param mixed $order  Pedido.
	 * @return mixed
	 */
	public static function keep_unpaid( mixed $cancel, mixed $order = null ): mixed {
		if ( true === (bool) $cancel && $order instanceof \WC_Order && self::is_open( $order ) ) {
			return false;
		}
		return $cancel;
	}

	/**
	 * Cierra la oferta cuando el pedido se paga.
	 *
	 * @param mixed $order_id ID.
	 * @param mixed $from     Estado anterior.
	 * @param mixed $to       Estado nuevo.
	 * @param mixed $order    Pedido.
	 */
	public static function maybe_close( mixed $order_id, mixed $from = null, mixed $to = null, mixed $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$offer = self::get( $order );
		if ( null === $offer || self::OPEN !== $offer['state'] || null === $order->get_date_paid() ) {
			return;
		}
		self::put( $order, self::closed( $offer, self::PAID, Dates::iso( $order->get_date_paid() ) ) );
		$order->save_meta_data();
	}

	/**
	 * La oferta cerrada: `paid` con `paid_at`, `reverted` con `reverted_at` o `closed` con `closed_at`.
	 *
	 * @param array<string, mixed> $offer Oferta.
	 * @param string               $state Estado final.
	 * @param string|null          $at    Hora (ahora si no viene).
	 * @return array<string, mixed>
	 */
	public static function closed( array $offer, string $state, ?string $at = null ): array {
		$offer['state']          = $state;
		$offer[ $state . '_at' ] = $at ?? Dates::now();
		return $offer;
	}

	/**
	 * Silencia los correos de cambio de estado de WooCommerce para ese pedido durante esta petición (al revertir la
	 * oferta el pedido vuelve a «Procesando» o «En espera»: no es un pedido nuevo para el cliente ni para la tienda).
	 *
	 * @param int $order_id Pedido.
	 */
	public static function quiet_emails( int $order_id ): void {
		self::$quiet[ $order_id ] = true;
		foreach ( array( 'new_order', 'customer_processing_order', 'customer_on_hold_order' ) as $email ) {
			add_filter( 'woocommerce_email_enabled_' . $email, array( self::class, 'email_enabled' ), 99, 2 );
		}
	}

	/**
	 * Filtro de los correos silenciados.
	 *
	 * @param mixed $enabled ¿Activo?
	 * @param mixed $order   Objeto del correo.
	 * @return mixed
	 */
	public static function email_enabled( mixed $enabled, mixed $order = null ): mixed {
		if ( $order instanceof \WC_Order && isset( self::$quiet[ $order->get_id() ] ) ) {
			return false;
		}
		return $enabled;
	}
}
