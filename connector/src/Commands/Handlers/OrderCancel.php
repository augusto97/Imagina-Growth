<?php
/**
 * `order.cancel` (docs/api-connector.md §6, hub 0.48.0, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Commands\OrderGuard;

/**
 * El cliente pidió en el chat cancelar su pedido y lo confirmó. Solo un pedido sin pagar (o contraentrega sin cobrar),
 * `pending`, `on-hold` o `processing` y sin despachar pasa a «Cancelado» con `update_status()`: WooCommerce devuelve el
 * stock y manda sus correos como siempre. Un pedido ya cancelado responde `already: true` sin otra nota; uno pagado por
 * una pasarela, `409 paid` (el dinero se devuelve desde WooCommerce, no desde el chat).
 */
final class OrderCancel implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$a      = new Args( $args );
		$reason = $a->string( 'reason', false, 200 );
		$order  = OrderGuard::order( $a );
		if ( 'cancelled' === (string) $order->get_status() ) {
			return self::result( $order, true );
		}
		if ( OrderGuard::collected( $order ) ) {
			throw new CommandError( 'paid', 'El pedido ya está pagado: cancélalo y devuelve el dinero desde WooCommerce', 409 );
		}
		OrderGuard::assert_editable( $order );

		$note = 'Pedido cancelado desde el chat de Imagina Growth (el cliente lo confirmó).';
		if ( null !== $reason && '' !== $reason ) {
			$note .= ' Motivo: ' . sanitize_text_field( $reason );
		}
		if ( ! $order->update_status( 'cancelled', $note ) ) {
			throw new CommandError( 'save_failed', 'WooCommerce no pudo cancelar el pedido', 500 );
		}
		return self::result( $order, false );
	}

	/**
	 * La respuesta del comando.
	 *
	 * @param \WC_Order $order   Pedido.
	 * @param bool      $already Ya estaba cancelado (no se cambió nada).
	 * @return array<string, mixed>
	 */
	private static function result( \WC_Order $order, bool $already ): array {
		return array(
			'order_id'     => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(),
			'status'       => (string) $order->get_status(),
			'status_label' => OrderGuard::status_label( (string) $order->get_status() ),
			'already'      => $already,
		);
	}
}
