<?php
/**
 * La opción (variación) que se compra de un producto variable (0.1.7).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Un producto variable no se puede agregar al carrito sin su opción (talla, color, licencia…): WooCommerce lo rechaza.
 * Cuando el enlace del hub trae solo el producto, se usa la opción por defecto del producto o, si solo una se puede
 * comprar, esa; si hay varias, no se adivina y quien llama decide (el carrito lleva a la página del producto).
 */
final class Variations {

	/**
	 * La variación que se compra de `$product`: él mismo si ya es una variación, la de los atributos por defecto o la
	 * única disponible. Null si no es variable o si hay que elegir.
	 *
	 * @param \WC_Product $product Producto o variación.
	 */
	public static function resolve( \WC_Product $product ): ?\WC_Product_Variation {
		if ( $product instanceof \WC_Product_Variation ) {
			return $product;
		}
		if ( ! $product instanceof \WC_Product_Variable ) {
			return null;
		}
		$defaults = array();
		foreach ( (array) $product->get_default_attributes() as $name => $value ) {
			if ( '' !== (string) $value ) {
				$defaults[ 'attribute_' . sanitize_title( (string) $name ) ] = (string) $value;
			}
		}
		if ( array() !== $defaults ) {
			$id        = ( new \WC_Product_Data_Store_CPT() )->find_matching_product_variation( $product, $defaults );
			$variation = $id > 0 ? wc_get_product( $id ) : null;
			if ( $variation instanceof \WC_Product_Variation && self::buyable( $variation ) ) {
				return $variation;
			}
		}
		$available = array();
		foreach ( $product->get_children() as $child_id ) {
			$variation = wc_get_product( $child_id );
			if ( $variation instanceof \WC_Product_Variation && self::buyable( $variation ) ) {
				$available[] = $variation;
			}
			if ( count( $available ) > 1 ) {
				return null;
			}
		}
		return $available[0] ?? null;
	}

	/**
	 * Los atributos para `WC_Cart::add_to_cart`: un atributo «cualquiera» de la variación toma el valor por defecto del
	 * producto o su primera opción (sin él, WooCommerce rechaza la variación).
	 *
	 * @param \WC_Product_Variation $variation Variación.
	 * @return array<string, string>
	 */
	public static function attributes( \WC_Product_Variation $variation ): array {
		$attributes = array_map( 'strval', (array) $variation->get_variation_attributes() );
		$parent     = wc_get_product( $variation->get_parent_id() );
		if ( ! $parent instanceof \WC_Product ) {
			return $attributes;
		}
		$known = $parent->get_attributes();
		foreach ( $attributes as $key => $value ) {
			if ( '' !== $value ) {
				continue;
			}
			$name    = substr( (string) $key, strlen( 'attribute_' ) );
			$default = (string) $parent->get_variation_default_attribute( $name );
			if ( '' === $default && isset( $known[ $name ] ) && $known[ $name ] instanceof \WC_Product_Attribute ) {
				$slugs   = $known[ $name ]->get_slugs();
				$default = isset( $slugs[0] ) ? (string) $slugs[0] : '';
			}
			$attributes[ $key ] = $default;
		}
		return $attributes;
	}

	/**
	 * ¿Se puede comprar ahora?
	 *
	 * @param \WC_Product_Variation $variation Variación.
	 */
	private static function buyable( \WC_Product_Variation $variation ): bool {
		return 'publish' === $variation->get_status() && $variation->is_purchasable() && $variation->is_in_stock();
	}
}
