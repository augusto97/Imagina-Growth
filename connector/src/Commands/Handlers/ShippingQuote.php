<?php
/**
 * `shipping.quote` (docs/api-connector.md §6, hub 0.80.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Commands\ShippingCart;

/**
 * Cuánto vale enviar unos productos a una dirección, con las tarifas de la tienda, y cuánto sería el total con cada una.
 * No crea nada: es el paso anterior a `order.create_payment_link` con `shipping`. Trae también los departamentos y los
 * campos que pide el checkout de ese país, para que quien atiende los elija de la lista de la tienda.
 */
final class ShippingQuote implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		if ( ! function_exists( 'wc_load_cart' ) ) {
			throw new CommandError( 'woocommerce_missing', 'WooCommerce no está activo', 409 );
		}
		$lines   = OrderCreatePaymentLink::lines( $args['items'] ?? null );
		$address = ShippingCart::address( $args['address'] ?? null );
		$missing = ShippingCart::missing( $address );
		$states  = ShippingCart::states( $address['country'] );
		$needs   = array() !== array_filter( $lines, static fn( array $line ): bool => $line['product']->needs_shipping() );
		return array(
			'needs_shipping' => $needs,
			'currency'       => get_woocommerce_currency(),
			'country'        => $address['country'],
			'state'          => $address['state'],
			'countries'      => self::options( WC()->countries->get_shipping_countries() ),
			'states'         => self::options( $states ),
			'fields'         => (object) ShippingCart::fields( $address['country'] ),
			'missing'        => $missing,
			'rates'          => $needs && array() === $missing ? ShippingCart::with( $lines, $address, '', array( ShippingCart::class, 'rates' ) ) : array(),
		);
	}

	/**
	 * Una lista para elegir (código y nombre).
	 *
	 * @param mixed $options Código => nombre.
	 * @return list<array{code: string, name: string}>
	 */
	private static function options( mixed $options ): array {
		$out = array();
		foreach ( is_array( $options ) ? $options : array() as $code => $name ) {
			$out[] = array(
				'code' => (string) $code,
				'name' => html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ),
			);
		}
		return $out;
	}
}
