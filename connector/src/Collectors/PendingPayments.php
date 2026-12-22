<?php
/**
 * «Pago pendiente» con cualquier pasarela (0.1.25, hub 0.75.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use ImaginaGrowth\Connector\Commands\OrderGuard;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\OrderEvents;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Onsite\PrepayOffer;
use ImaginaGrowth\Connector\Support\Logger;

/**
 * Cada 5 minutos, desde una tarea (nunca en el checkout), registra `order.payment_pending` de los pedidos que llevan 20
 * minutos sin pagarse: PSE, Efecty, Nequi, tarjeta o transferencia. El plazo cuenta desde el último movimiento del
 * pedido, como el de WooCommerce para cancelarlos a la hora; así el recordatorio alcanza a llegar antes.
 *
 * No escribe nada en el pedido: guardarle una meta movería su fecha y aplazaría esa cancelación.
 */
final class PendingPayments {

	/** Hasta cuándo ya se revisó (hora UNIX). */
	public const OPTION = 'igr_pending_until';

	private const WAIT  = 20 * MINUTE_IN_SECONDS;
	private const LIMIT = 50;

	/** Quién crea los pedidos en línea que paga el propio comprador (no los del admin, un POS o un marketplace). */
	private const SHOPPER = array( 'checkout', 'store-api', 'imagina-growth' );

	/**
	 * Una pasada.
	 */
	public static function run(): void {
		$factory = EventFactory::current();
		if ( ! Connection::is_connected() || null === $factory ) {
			return;
		}
		$now   = time();
		$until = $now - self::WAIT;
		// La primera vez mira solo la última hora: nadie recibe recordatorios de pedidos viejos al actualizar.
		$since = max( (int) get_option( self::OPTION, $until - HOUR_IN_SECONDS ), $now - DAY_IN_SECONDS );
		if ( $since >= $until ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'status'        => array( 'wc-pending', 'wc-on-hold' ),
				'date_modified' => $since . '...' . $until,
				'orderby'       => 'modified',
				'order'         => 'ASC',
				'limit'         => self::LIMIT,
			)
		);
		$events = new OrderEvents( $factory );
		$last   = $since;
		foreach ( is_array( $orders ) ? $orders : array() as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$modified = $order->get_date_modified();
			$last     = null !== $modified ? max( $last, $modified->getTimestamp() ) : $last;
			try {
				if ( self::awaits_payment( $order, $now ) ) {
					// Una vez por pedido: el `event_id` sale de su número.
					Recorder::record( $events->payment_pending( $order ) );
				}
			} catch ( \Throwable $e ) {
				Logger::error( 'Error al registrar el pago pendiente: ' . $e->getMessage(), array( 'order' => $order->get_id() ) );
			}
		}
		$full = is_array( $orders ) && count( $orders ) >= self::LIMIT;
		update_option( self::OPTION, $full ? max( $last, $since + 1 ) : $until, false );
	}

	/**
	 * ¿Hay que recordarle el pago a quien hizo este pedido?
	 *
	 * @param \WC_Order $order Pedido «Pendiente de pago» o «En espera».
	 * @param int       $now   Hora UNIX.
	 */
	private static function awaits_payment( \WC_Order $order, int $now ): bool {
		$method  = (string) $order->get_payment_method();
		$created = $order->get_date_created();
		// Un pedido de hace días que alguien editó hoy no es un pago que se quedó a medias.
		if ( OrderGuard::is_cod( $order ) || (float) $order->get_total() <= 0 || null === $created || $created->getTimestamp() < $now - DAY_IN_SECONDS ) {
			return false;
		}
		// Una contraentrega con la oferta de pagar antes queda «pendiente» sin método: esa oferta ya lleva su propio mensaje.
		if ( null !== PrepayOffer::get( $order ) ) {
			return false;
		}
		if ( null !== $order->get_date_paid() || '' !== (string) $order->get_meta( OrderEvents::PAID_META, true ) ) {
			return false;
		}
		if ( ! RemoteConfig::is_offline( $method ) && ! in_array( $order->get_created_via(), self::SHOPPER, true ) ) {
			return false;
		}
		return ! self::bought_again( $order, $created->getTimestamp() );
	}

	/**
	 * ¿La misma persona hizo otro pedido después? (Si ese también espera el pago, el recordatorio es del último).
	 *
	 * @param \WC_Order $order   Pedido.
	 * @param int       $created Cuándo se creó.
	 */
	private static function bought_again( \WC_Order $order, int $created ): bool {
		$customer = '' !== (string) $order->get_billing_email() ? (string) $order->get_billing_email() : (int) $order->get_customer_id();
		if ( 0 === $customer ) {
			return false;
		}
		$later = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'customer'     => $customer,
				'status'       => array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ) ) ),
				'date_created' => '>' . $created,
				'exclude'      => array( $order->get_id() ),
				'limit'        => 1,
				'return'       => 'ids',
			)
		);
		return is_array( $later ) && array() !== $later;
	}
}
