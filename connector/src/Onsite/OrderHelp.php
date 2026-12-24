<?php
/**
 * «Tengo un problema con este pedido» en Mi cuenta → Pedidos (0.1.32, hub 0.91.0, api-connector.md §7.3).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Tracking\PageToken;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Un botón más junto a «Ver» y «Pagar», en la lista de pedidos y dentro de cada uno, que abre el formulario del negocio con el número ya puesto.
 * Apagado de fábrica (casilla de «En el sitio») y solo si el formulario está encendido en el panel. Sale únicamente en los pedidos de la
 * cuenta que tiene la sesión abierta, y el enlace lleva una firma de un día: el hub la comprueba, así que cambiar el número en la dirección no
 * abre un caso con el pedido de otra persona. Mi cuenta nunca se guarda en caché. Pintar el botón no llama al hub.
 */
final class OrderHelp {

	public const ACTION = 'igr-order-help';

	/**
	 * Registra el botón (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_my_account_my_orders_actions', array( self::class, 'actions' ), 50, 2 );
	}

	/**
	 * Agrega el botón a las acciones de un pedido.
	 *
	 * @param mixed $actions Acciones de WooCommerce.
	 * @param mixed $order   Pedido.
	 * @return mixed
	 */
	public static function actions( mixed $actions, mixed $order = null ): mixed {
		if ( ! is_array( $actions ) || ! $order instanceof \WC_Order || ! TrackerConfig::flag( 'oh' ) ) {
			return $actions;
		}
		$url = self::url( $order );
		if ( null === $url ) {
			return $actions;
		}
		$actions[ self::ACTION ] = array(
			'url'        => $url,
			'name'       => __( 'Tengo un problema con este pedido', 'imagina-growth' ),
			/* translators: %s: número del pedido. */
			'aria-label' => sprintf( __( 'Tengo un problema con el pedido %s', 'imagina-growth' ), $order->get_order_number() ),
		);
		return $actions;
	}

	/**
	 * El formulario con el número del pedido y su firma, o null si el pedido no es de quien tiene la sesión abierta. En la página de gracias no
	 * sale: acaba de comprar.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	private static function url( \WC_Order $order ): ?string {
		$user   = get_current_user_id();
		$secret = Connection::secret();
		if ( $user <= 0 || $order->get_customer_id() !== $user || '' === $secret || is_wc_endpoint_url( 'order-received' ) ) {
			return null;
		}
		return HelpSlots::case_url(
			array(
				'tipo'   => 'claim',
				'pedido' => (string) $order->get_order_number(),
				'firma'  => PageToken::order_help( (string) $order->get_id(), 'wc:' . $user, Connection::site_id(), $secret ),
			)
		);
	}
}
