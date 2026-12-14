<?php
/**
 * Reglas comunes de los comandos que cambian un pedido desde el chat (docs/api-connector.md §6, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands;

use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Support\Shipping;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los mensajes van en la respuesta JSON del comando, no en HTML.

/**
 * Carga el pedido y aplica la regla «no se despachó»: solo se cambian pedidos `pending`, `on-hold` o `processing` que
 * no tienen guía (`Support\Shipping`). Todo con la API de `WC_Order` (HPOS).
 */
final class OrderGuard {

	/** Estados en los que el chat puede cambiar un pedido. */
	public const EDITABLE = array( 'pending', 'on-hold', 'processing' );

	/** Meta que deja `order.mark_paid` («Confirmar pago» desde el chat). */
	public const PAID_FROM_CHAT_META = 'igr_paid_from_chat';

	/**
	 * Lee `order_id` y carga el pedido.
	 *
	 * @param Args $args Argumentos.
	 * @throws CommandError Sin WooCommerce (409), ID inválido (422) o pedido inexistente (404).
	 */
	public static function order( Args $args ): \WC_Order {
		if ( ! function_exists( 'wc_get_order' ) ) {
			throw new CommandError( 'woocommerce_missing', 'WooCommerce no está activo', 409 );
		}
		$order_id = (int) $args->string( 'order_id', true, 20, '/^\d+$/' );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;
		// Un reembolso no es un `WC_Order`; una suscripción sí (WooCommerce Subscriptions), pero no es un pedido.
		if ( ! $order instanceof \WC_Order || 'shop_subscription' === $order->get_type() ) {
			throw new CommandError( 'not_found', 'No existe ese pedido', 404 );
		}
		return $order;
	}

	/**
	 * Regla común: el pedido no salió y está en un estado que se puede cambiar.
	 *
	 * @param \WC_Order $order Pedido.
	 * @throws CommandError `409 shipped` (despachado o con guía) o `409 not_allowed` (otro estado).
	 */
	public static function assert_editable( \WC_Order $order ): void {
		if ( Shipping::dispatched( $order ) ) {
			throw new CommandError( 'shipped', 'El pedido ya se despachó: cámbialo desde WooCommerce o con la transportadora', 409 );
		}
		$status = (string) $order->get_status();
		if ( ! in_array( $status, self::EDITABLE, true ) ) {
			throw new CommandError( 'not_allowed', 'El pedido está ' . self::status_label( $status ) . ': no se puede cambiar desde el chat', 409 );
		}
	}

	/**
	 * Métodos de pago que son contraentrega: los del hub (`cod_gateways`, `cod` por defecto) y el filtro
	 * `igr_cod_payment_methods`.
	 *
	 * @return list<string>
	 */
	public static function cod_methods(): array {
		/**
		 * Métodos de pago (ID de la pasarela) que cuentan como pago contra entrega.
		 *
		 * @param list<string> $methods Métodos.
		 */
		$methods = apply_filters( 'igr_cod_payment_methods', RemoteConfig::list( 'cod_gateways' ) );
		return array_values( array_filter( is_array( $methods ) ? $methods : array(), static fn( $m ): bool => is_string( $m ) && '' !== $m ) );
	}

	/**
	 * ¿El pedido es contraentrega?
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function is_cod( \WC_Order $order ): bool {
		$method = (string) $order->get_payment_method();
		return '' !== $method && in_array( $method, self::cod_methods(), true );
	}

	/**
	 * ¿La tienda ya recibió el dinero?
	 *
	 * Fuera de la contraentrega, `get_date_paid()` con valor (no `is_paid()`, que da verdadero para cualquier pedido
	 * «Procesando»). En la contraentrega esa fecha no sirve: si el pedido pasa a «Procesando» sin la pasarela de
	 * contraentrega cargada (la API REST, otro plugin), WooCommerce se la pone (`WC_Order::maybe_set_date_paid`) aunque
	 * nadie haya pagado. Ahí cuentan el pago confirmado desde el chat (`order.mark_paid`), una transacción registrada o
	 * un estado cobrado de la configuración del hub (`cod_paid_statuses`).
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function collected( \WC_Order $order ): bool {
		if ( '' !== (string) $order->get_meta( self::PAID_FROM_CHAT_META, true ) ) {
			return true;
		}
		if ( self::is_cod( $order ) ) {
			return '' !== (string) $order->get_transaction_id()
				|| RemoteConfig::is_paid( (string) $order->get_status(), (string) $order->get_payment_method() );
		}
		return null !== $order->get_date_paid();
	}

	/**
	 * El estado en palabras («Procesando», «Cancelado»).
	 *
	 * @param string $status Estado sin `wc-`.
	 */
	public static function status_label( string $status ): string {
		return function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $status ) : $status;
	}
}
