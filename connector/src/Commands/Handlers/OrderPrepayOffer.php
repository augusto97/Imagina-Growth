<?php
/**
 * `order.prepay_offer` (docs/api-connector.md §6, hub 0.48.0, plugin 0.1.16).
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

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los mensajes van en la respuesta JSON del comando, no en HTML.

/**
 * «Paga ahora y ahorra»: el cliente aceptó en el chat pagar por adelantado un pedido contraentrega. El pedido queda
 * «Pendiente de pago», sin método de pago y con el descuento como un cargo negativo sin impuestos, y el comando devuelve
 * el enlace de pago (`get_checkout_payment_url()`). El stock que el pedido ya había descontado se queda descontado (no
 * vuelve al inventario al pasar a pendiente). `order.prepay_revert` lo deja como estaba.
 *
 * Errores: `409 woocommerce_missing`, `404 not_found`, `409 not_cod` (no es contraentrega), `409 paid` (la tienda ya
 * recibió el dinero), `409 shipped` / `409 not_allowed` (regla común), `422 invalid_args`. Con la oferta abierta y el
 * pedido aún por pagar responde lo mismo con `already: true`, sin repetir nada.
 */
final class OrderPrepayOffer implements Command {

	public const DEFAULT_LABEL = 'Descuento por pago anticipado';

	/** Tope del descuento en porcentaje. */
	private const MAX_PERCENT = 30;

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$a     = new Args( $args );
		$type  = (string) $a->string( 'discount_type', true, 10, '/^(percent|fixed|none)$/' );
		$value = 'none' === $type ? null : (string) $a->money( 'discount_value', true );
		$label = sanitize_text_field( (string) ( $a->string( 'label', false, 80 ) ?? self::DEFAULT_LABEL ) );
		$label = '' === $label ? self::DEFAULT_LABEL : $label;
		$note  = $a->string( 'note', false, 500 );
		$order = OrderGuard::order( $a );

		$offer = PrepayOffer::get( $order );
		if ( null !== $offer && PrepayOffer::OPEN === $offer['state'] && in_array( (string) $order->get_status(), array( 'pending', 'failed' ), true ) ) {
			return self::result( $order, $offer, true );
		}
		if ( ! OrderGuard::is_cod( $order ) ) {
			throw new CommandError( 'not_cod', 'El pedido no es contraentrega', 409 );
		}
		if ( OrderGuard::collected( $order ) ) {
			throw new CommandError( 'paid', 'El pedido ya está pagado', 409 );
		}
		OrderGuard::assert_editable( $order );

		$total    = Money::to_cents( Money::format( $order->get_total() ) );
		$discount = self::discount( $type, $value, $total );

		$prev   = (string) $order->get_status();
		$method = (string) $order->get_payment_method();
		$title  = (string) $order->get_payment_method_title();
		$fee    = null;
		if ( $discount > 0 ) {
			$fee = new \WC_Order_Item_Fee();
			$fee->set_name( $label );
			$fee->set_amount( Money::from_cents( -$discount ) );
			$fee->set_total( Money::from_cents( -$discount ) );
			$fee->set_tax_status( 'none' );
			$fee->set_tax_class( '' );
			$fee->set_total_tax( 0 );
			$fee->set_taxes( array() );
			$fee->add_meta_data( PrepayOffer::META, '1', true );
			$order->add_item( $fee );
		}
		$offer = array(
			'state'          => PrepayOffer::OPEN,
			'prev_status'    => $prev,
			'method'         => $method,
			'method_title'   => $title,
			'fee_id'         => null,
			'discount'       => Money::from_cents( $discount ),
			'discount_type'  => $type,
			'discount_value' => $value,
			'label'          => $label,
			// Una contraentrega puede tener fecha de pago sin estar pagada (OrderGuard::collected): se borra para que la
			// fecha de pago diga cuándo pagó de verdad, y se guarda para devolverla si se revierte.
			'prev_paid_at'   => Dates::iso( $order->get_date_paid() ),
			'offered_at'     => Dates::now(),
		);
		PrepayOffer::put( $order, $offer );
		$order->set_payment_method( '' );
		$order->set_payment_method_title( '' );
		$order->set_date_paid( null );
		$order->set_status( 'pending' );

		// Pasar a «Pendiente de pago» devuelve el stock (`wc_maybe_increase_stock_levels`): aquí no, el pedido sigue vivo.
		// Al pagar o al revertir, WooCommerce ve que ya estaba descontado y no lo descuenta otra vez.
		$priority = has_action( 'woocommerce_order_status_pending', 'wc_maybe_increase_stock_levels' );
		if ( false !== $priority ) {
			remove_action( 'woocommerce_order_status_pending', 'wc_maybe_increase_stock_levels', (int) $priority );
		}
		try {
			$order->calculate_totals( false ); // Sin recalcular impuestos; guarda el pedido.
		} finally {
			if ( false !== $priority ) {
				add_action( 'woocommerce_order_status_pending', 'wc_maybe_increase_stock_levels', (int) $priority );
			}
		}
		if ( null !== $fee ) {
			$offer['fee_id'] = (string) $fee->get_id();
			PrepayOffer::put( $order, $offer );
			$order->save_meta_data();
		}

		$text = sprintf(
			'Oferta de pago anticipado desde el chat de Imagina Growth: el pedido pasó de «%1$s» a «Pendiente de pago» sin contraentrega (%2$s)%3$s. Enlace de pago: %4$s',
			OrderGuard::status_label( $prev ),
			'' !== $title ? $title : $method,
			$discount > 0 ? sprintf( ', con «%1$s» de %2$s', $label, self::price( $discount, (string) $order->get_currency() ) ) : '',
			$order->get_checkout_payment_url()
		);
		if ( null !== $note && '' !== $note ) {
			$text .= "\n" . sanitize_textarea_field( $note );
		}
		$order->add_order_note( $text, 0, false );

		return self::result( $order, $offer, false );
	}

	/**
	 * Valida el descuento y lo calcula en centavos sobre el total del pedido.
	 *
	 * @param string      $type  `percent`, `fixed` o `none`.
	 * @param string|null $value Valor decimal en texto.
	 * @param int         $total Total del pedido en centavos.
	 */
	private static function discount( string $type, ?string $value, int $total ): int {
		if ( 'none' === $type || null === $value ) {
			return 0;
		}
		$cents = Money::to_cents( $value );
		if ( 'percent' === $type ) {
			if ( $cents <= 0 || $cents > self::MAX_PERCENT * 100 ) {
				throw Args::invalid( 'discount_value', 'debe ser un porcentaje mayor que 0 y hasta ' . self::MAX_PERCENT );
			}
			$amount = (int) round( $total * $cents / 10000 );
			// Con la moneda sin decimales (COP sin centavos), el descuento también va en pesos enteros.
			if ( function_exists( 'wc_get_price_decimals' ) && wc_get_price_decimals() < 2 ) {
				$unit   = 10 ** ( 2 - max( 0, wc_get_price_decimals() ) );
				$amount = (int) ( round( $amount / $unit ) * $unit );
			}
			if ( $amount <= 0 ) {
				throw Args::invalid( 'discount_value', 'deja el descuento en cero para este pedido' );
			}
			return $amount;
		}
		if ( $cents <= 0 || $cents >= $total ) {
			throw Args::invalid( 'discount_value', 'debe ser mayor que 0 y menor que el total del pedido' );
		}
		return $cents;
	}

	/**
	 * Monto legible para la nota («$17.000»), sin HTML.
	 *
	 * @param int    $cents    Centavos.
	 * @param string $currency Moneda.
	 */
	private static function price( int $cents, string $currency ): string {
		$amount = Money::from_cents( $cents );
		if ( ! function_exists( 'wc_price' ) ) {
			return $amount . ' ' . $currency;
		}
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * La respuesta del comando.
	 *
	 * @param \WC_Order            $order   Pedido.
	 * @param array<string, mixed> $offer   Oferta.
	 * @param bool                 $already Ya estaba abierta (no se cambió nada).
	 * @return array<string, mixed>
	 */
	private static function result( \WC_Order $order, array $offer, bool $already ): array {
		return array(
			'order_id' => (string) $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'status'   => (string) $order->get_status(),
			'url'      => (string) $order->get_checkout_payment_url(),
			'total'    => Money::format( $order->get_total() ),
			'discount' => Money::format( $offer['discount'] ?? '0' ),
			'currency' => (string) $order->get_currency(),
			'already'  => $already,
		);
	}
}
