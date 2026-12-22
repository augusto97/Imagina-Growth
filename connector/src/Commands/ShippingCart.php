<?php
/**
 * El carrito de la tienda para calcular el envío de un enlace de pago (docs/api-connector.md §6, hub 0.80.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands;

use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Commands\Handlers\OrderUpdateAddress;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los mensajes van en la respuesta JSON del comando, no en HTML.

/**
 * Arma un carrito de WooCommerce solo para esta petición firmada del hub, con la dirección del cliente, y deja que la
 * tienda calcule: las zonas, las tarifas de los plugins de transportadoras, el envío gratis y los impuestos salen igual
 * que en el checkout. No se guarda (la petición del hub no trae cookie de sesión) y no cuenta como un carrito: no pasa por
 * `woocommerce_add_to_cart` y los eventos del carrito del plugin se apagan mientras dura.
 */
final class ShippingCart {

	/** Campos de la dirección y su largo máximo. */
	private const FIELDS = array(
		'country'   => 2,
		'state'     => 100,
		'city'      => 100,
		'postcode'  => 20,
		'address_1' => 200,
		'address_2' => 200,
	);

	/** Tarifas que se muestran como máximo. */
	private const MAX_RATES = 20;

	/**
	 * La dirección de envío, con el país de la tienda si no viene y el departamento como lo guarda WooCommerce.
	 *
	 * @param mixed $raw    Valor del hub.
	 * @param bool  $strict Con calle y ciudad obligatorias (al crear el pedido).
	 * @return array{country: string, state: string, city: string, postcode: string, address_1: string, address_2: string}
	 */
	public static function address( mixed $raw, bool $strict = false ): array {
		$a   = new Args( is_array( $raw ) ? $raw : array() );
		$out = array();
		foreach ( self::FIELDS as $field => $max ) {
			$required      = $strict && in_array( $field, array( 'city', 'address_1' ), true );
			$out[ $field ] = sanitize_text_field( (string) $a->string( $field, $required, $max, null, $required ? 1 : 0 ) );
		}
		$out['country'] = strtoupper( $out['country'] );
		if ( ! isset( WC()->countries->get_countries()[ $out['country'] ] ) ) {
			$out['country'] = (string) WC()->countries->get_base_country();
		}
		$out['state'] = OrderUpdateAddress::state_code( $out['country'], $out['state'] );
		$states       = self::states( $out['country'] );
		if ( array() !== $states && ! isset( $states[ $out['state'] ] ) ) {
			// Un nombre que la tienda no reconoce daría la tarifa de otra zona: mejor que lo elijan de la lista.
			$out['state'] = '';
		}
		if ( $strict && array() !== self::missing( $out ) ) {
			throw Args::invalid( 'shipping.address', 'le falta ' . implode( ', ', self::missing( $out ) ) );
		}
		return $out;
	}

	/**
	 * Los departamentos o estados del país (código => nombre).
	 *
	 * @param string $country País.
	 * @return array<string, string>
	 */
	public static function states( string $country ): array {
		$states = WC()->countries->get_states( $country );
		$out    = array();
		foreach ( is_array( $states ) ? $states : array() as $code => $name ) {
			$out[ (string) $code ] = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
		}
		return $out;
	}

	/**
	 * Cómo pide la dirección el checkout de ese país: el nombre de cada campo y si es obligatorio (los ocultos no van).
	 *
	 * @param string $country País.
	 * @return array<string, array{label: string, required: bool}>
	 */
	public static function fields( string $country ): array {
		$fields = WC()->countries->get_address_fields( $country, 'shipping_' );
		$out    = array();
		foreach ( array( 'state', 'city', 'postcode' ) as $name ) {
			$field = $fields[ 'shipping_' . $name ] ?? null;
			if ( is_array( $field ) && empty( $field['hidden'] ) ) {
				$out[ $name ] = array(
					'label'    => wp_strip_all_tags( html_entity_decode( (string) ( $field['label'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ),
					'required' => ! empty( $field['required'] ),
				);
			}
		}
		return $out;
	}

	/**
	 * Los campos obligatorios que faltan para calcular el envío.
	 *
	 * @param array<string, string> $address Dirección.
	 * @return list<string>
	 */
	public static function missing( array $address ): array {
		$out = array();
		foreach ( self::fields( $address['country'] ) as $name => $field ) {
			if ( $field['required'] && '' === $address[ $name ] ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Corre `$then` con el carrito armado y calculado, y lo deja vacío al terminar.
	 *
	 * @template T
	 * @param list<array{product: \WC_Product, qty: int}> $lines   Productos y cantidades (OrderCreatePaymentLink::lines).
	 * @param array<string, string>                       $address Dirección (self::address).
	 * @param string                                      $coupon  Cupón, o vacío.
	 * @param callable(\WC_Cart): T                       $then    Qué hacer.
	 * @return T
	 */
	public static function with( array $lines, array $address, string $coupon, callable $then ): mixed {
		wc_load_cart();
		$cart     = WC()->cart;
		$customer = WC()->customer;
		if ( ! $cart instanceof \WC_Cart || ! $customer instanceof \WC_Customer || null === WC()->session ) {
			throw new CommandError( 'save_failed', 'WooCommerce no pudo preparar el carrito', 500 );
		}
		$hooks = array(
			'woocommerce_cart_updated'   => array( array( CartCollector::class, 'on_cart_updated' ), 0 ),
			'woocommerce_applied_coupon' => array( array( CartCollector::class, 'on_coupon_applied' ), 1 ),
		);
		$had   = array();
		foreach ( $hooks as $hook => $call ) {
			$had[ $hook ] = remove_action( $hook, $call[0], 20 );
		}
		try {
			$cart->get_cart(); // La sesión se lee primero: si no, WooCommerce la leería después y borraría estos productos.
			foreach ( $address as $field => $value ) {
				$customer->{'set_shipping_' . $field}( $value );
				$customer->{'set_billing_' . $field}( $value );
			}
			$customer->set_calculated_shipping( true );
			$cart->set_cart_contents( self::contents( $cart, $lines ) );
			if ( '' !== $coupon && ! $cart->apply_coupon( $coupon ) ) {
				throw new CommandError( 'coupon_invalid', 'El cupón no se puede usar en este pedido', 422 );
			}
			$cart->calculate_totals();
			return $then( $cart );
		} finally {
			$cart->set_applied_coupons( array() );
			$cart->set_cart_contents( array() );
			WC()->session->set( 'chosen_shipping_methods', null );
			wc_clear_notices();
			foreach ( $hooks as $hook => $call ) {
				if ( $had[ $hook ] ) {
					add_action( $hook, $call[0], 20, $call[1] );
				}
			}
		}
	}

	/**
	 * Las tarifas del carrito ya calculado, cada una con el total que daría.
	 *
	 * @param \WC_Cart $cart Carrito de `with()`.
	 * @return list<array{id: string, label: string, cost: string, total: string}>
	 */
	public static function rates( \WC_Cart $cart ): array {
		$out = array();
		foreach ( array_slice( self::package_rates(), 0, self::MAX_RATES, true ) as $id => $rate ) {
			$label = self::choose( $cart, (string) $id );
			if ( null !== $label ) {
				$out[] = array(
					'id'    => (string) $id,
					'label' => $label,
					'cost'  => wc_format_decimal( (string) ( (float) $rate->get_cost() + array_sum( array_map( 'floatval', (array) $rate->get_taxes() ) ) ), 2 ),
					'total' => wc_format_decimal( (string) $cart->get_total( 'edit' ), 2 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Elige una tarifa y vuelve a calcular el total. Devuelve su nombre, o null si no está para esa dirección.
	 *
	 * @param \WC_Cart $cart    Carrito de `with()`.
	 * @param string   $rate_id ID de la tarifa (`flat_rate:3`).
	 */
	public static function choose( \WC_Cart $cart, string $rate_id ): ?string {
		$rates = self::package_rates();
		if ( ! isset( $rates[ $rate_id ] ) ) {
			return null;
		}
		$key = array_key_first( WC()->shipping()->get_packages() );
		WC()->session->set( 'chosen_shipping_methods', array( $key => $rate_id ) );
		WC()->session->set( 'shipping_method_counts', array( $key => count( $rates ) ) );
		$cart->calculate_totals();
		// WooCommerce vuelve a la tarifa por defecto si la elegida dejó de servir al calcular.
		$chosen = WC()->session->get( 'chosen_shipping_methods' );
		if ( ! is_array( $chosen ) || ( $chosen[ $key ] ?? '' ) !== $rate_id ) {
			return null;
		}
		return mb_substr( trim( wp_strip_all_tags( html_entity_decode( (string) $rates[ $rate_id ]->get_label(), ENT_QUOTES, 'UTF-8' ) ) ), 0, 120 );
	}

	/**
	 * Las tarifas del único paquete del carrito.
	 *
	 * @return array<string, \WC_Shipping_Rate>
	 */
	private static function package_rates(): array {
		$packages = WC()->shipping()->get_packages();
		if ( count( $packages ) > 1 ) {
			throw new CommandError( 'multiple_packages', 'La tienda reparte este pedido en varios envíos: manda el carrito listo para que el cliente los elija', 409 );
		}
		$package = reset( $packages );
		$rates   = is_array( $package ) && is_array( $package['rates'] ?? null ) ? $package['rates'] : array();
		return array_filter( $rates, static fn( $rate ): bool => $rate instanceof \WC_Shipping_Rate );
	}

	/**
	 * Los productos como los guarda el carrito.
	 *
	 * @param \WC_Cart                                    $cart  Carrito.
	 * @param list<array{product: \WC_Product, qty: int}> $lines Productos y cantidades.
	 * @return array<string, array<string, mixed>>
	 */
	private static function contents( \WC_Cart $cart, array $lines ): array {
		$out = array();
		foreach ( $lines as $line ) {
			$product     = $line['product'];
			$is_option   = $product instanceof \WC_Product_Variation;
			$product_id  = $is_option ? (int) $product->get_parent_id() : (int) $product->get_id();
			$option_id   = $is_option ? (int) $product->get_id() : 0;
			$attributes  = $is_option ? \ImaginaGrowth\Connector\Support\Variations::attributes( $product ) : array();
			$key         = $cart->generate_cart_id( $product_id, $option_id, $attributes );
			$qty         = $line['qty'] + (int) ( $out[ $key ]['quantity'] ?? 0 );
			$out[ $key ] = array(
				'key'          => $key,
				'product_id'   => $product_id,
				'variation_id' => $option_id,
				'variation'    => $attributes,
				'quantity'     => $qty,
				'data'         => $product,
				'data_hash'    => wc_get_cart_item_data_hash( $product ),
			);
		}
		return $out;
	}
}
