<?php
/**
 * `order.mark_paid` (docs/api-connector.md §6, hub 0.32.0, plugin 0.1.11).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Support\Dates;

/**
 * «Confirmar pago» desde el chat del hub: una persona del equipo revisó el comprobante de una transferencia y da el
 * pedido por pagado. Solo un pedido `on-hold` o `pending` pasa a pagado (`payment_complete()`: «Procesando», o
 * «Completado» si WooCommerce lo decide así para lo descargable) con una nota privada que dice quién lo confirmó y con
 * qué comprobante. Nunca devuelve un pedido ya pagado a otro estado: si ya está pagado responde `already` sin tocarlo
 * (así un reintento con otro `request_id` no repite la nota), y cualquier otro estado (cancelado, fallido, reembolsado,
 * borrador) responde `409 not_payable`.
 */
final class OrderMarkPaid implements Command {

	/** Estados desde los que se puede confirmar un pago. */
	private const PAYABLE = array( 'on-hold', 'pending' );

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		if ( ! function_exists( 'wc_get_order' ) ) {
			throw new CommandError( 'woocommerce_missing', 'WooCommerce no está activo', 409 );
		}
		$a           = new Args( $args );
		$order_id    = (int) $a->string( 'order_id', true, 20, '/^\d+$/' );
		$note        = (string) ( $a->string( 'note', false, 2000 ) ?? 'Pago confirmado desde el chat de Imagina Growth' );
		$transaction = $a->string( 'transaction_id', false, 120, '/^[A-Za-z0-9._\-]+$/' );
		$order       = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			throw new CommandError( 'not_found', 'No existe ese pedido', 404 );
		}
		$status = (string) $order->get_status();
		if ( ! in_array( $status, self::PAYABLE, true ) ) {
			if ( self::paid( $order ) ) {
				return self::result( $order, true );
			}
			throw new CommandError( 'not_payable', 'El pedido está ' . esc_html( wc_get_order_status_name( $status ) ) . ': no se puede confirmar su pago', 409 );
		}
		if ( ! $order->payment_complete( (string) ( $transaction ?? '' ) ) ) {
			throw new CommandError( 'save_failed', 'WooCommerce no pudo marcar el pedido como pagado', 500 );
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			throw new CommandError( 'save_failed', 'WooCommerce no pudo marcar el pedido como pagado', 500 );
		}
		$order->add_order_note( sanitize_textarea_field( $note ), 0, false );
		$order->update_meta_data( 'igr_paid_from_chat', gmdate( 'c' ) );
		$order->save();
		return self::result( $order, false );
	}

	/**
	 * ¿Ya cuenta como pagado? Lo de WooCommerce (`processing`, `completed`) o los estados pagados del hub.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	private static function paid( \WC_Order $order ): bool {
		return $order->is_paid() || RemoteConfig::is_paid( (string) $order->get_status(), (string) $order->get_payment_method() );
	}

	/**
	 * La respuesta del comando.
	 *
	 * @param \WC_Order $order   Pedido.
	 * @param bool      $already Ya estaba pagado (no se cambió nada).
	 * @return array<string, mixed>
	 */
	private static function result( \WC_Order $order, bool $already ): array {
		return array(
			'order_id'     => (string) $order->get_id(),
			'number'       => (string) $order->get_order_number(),
			'status'       => (string) $order->get_status(),
			'status_label' => wc_get_order_status_name( $order->get_status() ),
			'paid_at'      => Dates::iso( $order->get_date_paid() ),
			'already'      => $already,
		);
	}
}
