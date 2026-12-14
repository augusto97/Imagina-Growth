<?php
/**
 * `order.prepay_revert` (docs/api-connector.md §6, hub 0.48.0, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Commands\OrderGuard;
use ImaginaGrowth\Connector\Onsite\PrepayOffer;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Money;

/**
 * Deshace `order.prepay_offer`: el cliente prefirió seguir con la contraentrega. Con el pedido aún «Pendiente de pago»
 * quita el descuento, le devuelve el método de pago y su título, lo regresa a su estado anterior (el stock no se
 * descuenta otra vez: WooCommerce ve que ya estaba descontado) y deja una nota. Si ya se pagó responde
 * `already_paid: true` sin tocarlo; si pasó a otro estado (cancelado, fallido) solo cierra la oferta y responde el estado.
 * Sin una oferta abierta: `409 not_open`.
 */
final class OrderPrepayRevert implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$order = OrderGuard::order( new Args( $args ) );
		$offer = PrepayOffer::get( $order );
		if ( null !== $offer && PrepayOffer::PAID === $offer['state'] ) {
			return self::result( $order, false, true );
		}
		if ( null === $offer || PrepayOffer::OPEN !== $offer['state'] ) {
			throw new CommandError( 'not_open', 'El pedido no tiene una oferta de pago anticipado abierta', 409 );
		}
		// Se pagó sin que el plugin lo viera (por ejemplo, desconectado en ese momento): se cierra como pagada.
		if ( null !== $order->get_date_paid() ) {
			PrepayOffer::put( $order, PrepayOffer::closed( $offer, PrepayOffer::PAID, Dates::iso( $order->get_date_paid() ) ) );
			$order->save_meta_data();
			return self::result( $order, false, true );
		}
		if ( 'pending' !== (string) $order->get_status() ) {
			$closed           = PrepayOffer::closed( $offer, PrepayOffer::CLOSED );
			$closed['status'] = (string) $order->get_status();
			PrepayOffer::put( $order, $closed );
			$order->save_meta_data();
			return self::result( $order, false, false );
		}

		$fee_id = (int) ( $offer['fee_id'] ?? 0 );
		if ( $fee_id > 0 && $order->get_item( $fee_id ) instanceof \WC_Order_Item_Fee ) {
			$order->remove_item( $fee_id );
		}
		$prev = (string) ( $offer['prev_status'] ?? 'processing' );
		$prev = in_array( $prev, OrderGuard::EDITABLE, true ) ? $prev : 'processing';
		$order->set_payment_method( (string) ( $offer['method'] ?? '' ) );
		$order->set_payment_method_title( (string) ( $offer['method_title'] ?? '' ) );
		// Primero la oferta cerrada: el pedido sale de «Pendiente de pago» y PrepayOffer::maybe_close no la toca.
		PrepayOffer::put( $order, PrepayOffer::closed( $offer, PrepayOffer::REVERTED ) );
		$order->set_status( $prev );
		// set_status() puede poner fecha de pago al volver a «Procesando»: se deja la que tenía antes de la oferta.
		$paid_at = is_string( $offer['prev_paid_at'] ?? null ) ? strtotime( $offer['prev_paid_at'] ) : false;
		$order->set_date_paid( false !== $paid_at ? $paid_at : null );
		PrepayOffer::quiet_emails( $order->get_id() );
		$order->calculate_totals( false ); // Sin recalcular impuestos; guarda el pedido.
		$order->add_order_note(
			sprintf(
				'El cliente sigue con la contraentrega (chat de Imagina Growth): se quitó la oferta de pago anticipado y el pedido volvió a «%s».',
				OrderGuard::status_label( $prev )
			),
			0,
			false
		);
		return self::result( $order, true, false );
	}

	/**
	 * La respuesta del comando.
	 *
	 * @param \WC_Order $order        Pedido.
	 * @param bool      $reverted     Se revirtió ahora.
	 * @param bool      $already_paid Ya estaba pagado (no se tocó).
	 * @return array<string, mixed>
	 */
	private static function result( \WC_Order $order, bool $reverted, bool $already_paid ): array {
		return array(
			'order_id'     => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(),
			'status'       => (string) $order->get_status(),
			'total'        => Money::format( $order->get_total() ),
			'reverted'     => $reverted,
			'already_paid' => $already_paid,
		);
	}
}
