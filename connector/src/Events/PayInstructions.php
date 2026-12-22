<?php
/**
 * Cómo se paga un pedido con un método que se confirma a mano.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Events;

use ImaginaGrowth\Connector\Commands\OrderGuard;
use ImaginaGrowth\Connector\Connection\RemoteConfig;

/**
 * Solo lo que la tienda ya le muestra al comprador en su página de gracias: las cuentas de «Transferencia bancaria» y las
 * instrucciones del método. En una sola línea, porque WhatsApp no acepta saltos en las variables de una plantilla.
 */
final class PayInstructions {

	/** Tope del contrato (`order.payment_pending.pay_instructions`). */
	public const MAX = 500;

	/**
	 * Texto para el recordatorio, o null si el método es en línea, es contraentrega o la tienda no puso los datos.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function for_order( \WC_Order $order ): ?string {
		$id = (string) $order->get_payment_method();
		if ( ! RemoteConfig::is_offline( $id ) || OrderGuard::is_cod( $order ) ) {
			return null;
		}
		$parts   = 'bacs' === $id ? self::accounts( $order ) : array();
		$gateway = WC()->payment_gateways()->payment_gateways()[ $id ] ?? null;
		if ( $gateway instanceof \WC_Payment_Gateway ) {
			$parts[] = self::line( (string) $gateway->get_option( 'instructions', '' ) );
		}
		$text = implode( ' · ', array_filter( $parts ) );
		return '' === $text ? null : mb_strimwidth( $text, 0, self::MAX, '…' );
	}

	/**
	 * Las cuentas de «Transferencia bancaria», con el mismo filtro que usa WooCommerce al mostrarlas.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return list<string>
	 */
	private static function accounts( \WC_Order $order ): array {
		$accounts = apply_filters( 'woocommerce_bacs_accounts', get_option( 'woocommerce_bacs_accounts', array() ), $order->get_id() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- filtro de WooCommerce.
		$out      = array();
		foreach ( is_array( $accounts ) ? $accounts : array() as $account ) {
			$account = (array) $account;
			$number  = self::line( (string) ( $account['account_number'] ?? '' ) );
			$number  = '' !== $number ? $number : self::line( (string) ( $account['iban'] ?? '' ) );
			if ( '' === $number ) {
				continue;
			}
			$name  = self::line( (string) ( $account['account_name'] ?? '' ) );
			$out[] = trim( self::line( (string) ( $account['bank_name'] ?? '' ) ) . ' ' . $number . ( '' !== $name ? ' (' . $name . ')' : '' ) );
		}
		return $out;
	}

	/**
	 * Sin etiquetas y en una línea.
	 *
	 * @param string $text Texto.
	 */
	private static function line( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $text ) ), ENT_QUOTES, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}
}
