<?php
/**
 * Datos de producto que se repiten en pedidos y catálogo, en caché por petición.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Catalog;

/**
 * Categorías, marca, costo y GTIN de un producto.
 */
final class ProductInfo {

	/** Taxonomías de marca conocidas, en orden de preferencia. */
	private const BRAND_TAXONOMIES = array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'pa_marca', 'pa_brand' );

	/** Metas de costo de plugins conocidos (si el COGS nativo no está activo). */
	private const COST_META_KEYS = array( '_wc_cog_cost', '_alg_wc_cog_cost', '_purchase_price' );

	/**
	 * Metas de GTIN, EAN o UPC de los plugins de feeds, de SEO y de códigos de barras más usados, en orden de
	 * preferencia, por si el campo nativo de WooCommerce 9.2+ (`global_unique_id`) está vacío (0.1.19). Las que guardan
	 * un arreglo (Google Product Feed y Yoast WooCommerce SEO) se leen por su clave `gtin*`, `ean` o `upc`.
	 */
	public const GTIN_META_KEYS = array(
		'_woocommerce_gpf_data',          // Google Product Feed (Ademti): arreglo con `gtin`.
		'wpseo_global_identifier_values', // Yoast WooCommerce SEO: arreglo con `gtin8` … `gtin14`.
		'_wpm_gtin_code',                 // Product GTIN (EAN, UPC, ISBN) for WooCommerce.
		'_alg_ewcs_ean',                  // EAN for WooCommerce.
		'hwp_product_gtin',               // WooCommerce UPC, EAN, and ISBN (producto).
		'hwp_var_gtin',                   // WooCommerce UPC, EAN, and ISBN (variación).
		'_ts_gtin',                       // Germanized.
		'_rank_math_gtin_code',           // Rank Math.
		'_woosea_gtin',                   // Product Feed PRO (AdTribes).
		'_woosea_ean',
		'_woosea_upc',
		'woo_feed_gtin',                  // CTX Feed.
		'woo_feed_ean',
		'woo_feed_upc',
		'_gtin',
		'_ean',
		'_upc',
		'_barcode',
		'gtin',
		'ean',
		'barcode',
	);

	/** Claves con el GTIN en las metas que guardan un arreglo, en orden de preferencia. */
	private const GTIN_ARRAY_KEYS = array( 'gtin', 'gtin14', 'gtin13', 'gtin12', 'gtin8', 'ean', 'upc' );

	/**
	 * Caché por petición.
	 *
	 * @var array<int, array{category_ids: list<string>, brand: ?string}>
	 */
	private static array $terms = array();

	/**
	 * IDs de categorías (de la madre si es variación).
	 *
	 * @param int $product_id ID del producto o variación.
	 * @return list<string>
	 */
	public static function category_ids( int $product_id ): array {
		return self::terms( $product_id )['category_ids'];
	}

	/**
	 * Marca, si el sitio usa una taxonomía de marcas conocida.
	 *
	 * @param int $product_id ID del producto o variación.
	 */
	public static function brand( int $product_id ): ?string {
		return self::terms( $product_id )['brand'];
	}

	/**
	 * Costo unitario del producto: COGS nativo de WooCommerce o metas conocidas.
	 *
	 * @param \WC_Product $product Producto.
	 */
	public static function cost( \WC_Product $product ): ?float {
		if ( method_exists( $product, 'get_cogs_value' ) && self::cogs_enabled() ) {
			$value = $product->get_cogs_value();
			if ( null !== $value && $value > 0 ) {
				return (float) $value;
			}
		}
		/**
		 * Metas de costo que se consultan si el COGS nativo no está activo.
		 *
		 * @param list<string> $keys Claves de meta.
		 */
		$keys = (array) apply_filters( 'igr_cost_meta_keys', self::COST_META_KEYS );
		foreach ( $keys as $key ) {
			$value = $product->get_meta( (string) $key, true );
			if ( is_numeric( $value ) && (float) $value > 0 ) {
				return (float) $value;
			}
		}
		return null;
	}

	/**
	 * GTIN del producto o de la variación (0.1.19, `catalog.product_upserted.gtin`, eventos v15): el campo nativo de
	 * WooCommerce 9.2+ (`global_unique_id`) o la primera meta de `igr_gtin_meta_keys` con un GTIN válido. Una variación
	 * sin el suyo no hereda el de su producto (un identificador equivocado es peor que ninguno).
	 *
	 * @param \WC_Product $product Producto o variación.
	 */
	public static function gtin( \WC_Product $product ): ?string {
		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$gtin = self::normalize_gtin( $product->get_global_unique_id( 'edit' ) );
			if ( null !== $gtin ) {
				return $gtin;
			}
		}
		/**
		 * Metas donde se busca el GTIN, EAN o UPC si el campo nativo de WooCommerce está vacío.
		 *
		 * @param list<string> $keys Claves de meta, en orden de preferencia.
		 */
		$keys = (array) apply_filters( 'igr_gtin_meta_keys', self::GTIN_META_KEYS );
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			$gtin = self::normalize_gtin( $product->get_meta( $key, true, 'edit' ) );
			if ( null !== $gtin ) {
				return $gtin;
			}
		}
		return null;
	}

	/** Largo máximo de la descripción corta y del comienzo de la larga (eventos v22). */
	private const SHORT_CHARS = 600;
	private const LONG_CHARS  = 1500;

	/** Cuántas etiquetas, atributos y valores por atributo van como máximo (eventos v22). */
	private const MAX_DETAILS = 20;

	/**
	 * De qué está hecho y para qué sirve un producto, en texto plano (`catalog.product_upserted`, eventos v22): la descripción
	 * corta, el comienzo de la larga, los atributos que se ven en la ficha y las etiquetas. Lo lee el agente con IA del hub.
	 *
	 * @param \WC_Product $product Producto (no una variación).
	 * @return array{short_description: ?string, description: ?string, attributes: list<array{name: string, values: list<string>}>, tags: list<string>}
	 */
	public static function details( \WC_Product $product ): array {
		$attributes = array();
		foreach ( $product->get_attributes( 'edit' ) as $attribute ) {
			if ( ! $attribute instanceof \WC_Product_Attribute || ( ! $attribute->get_visible() && ! $attribute->get_variation() ) ) {
				continue; // Uno oculto en la ficha es interno de la tienda.
			}
			$values = $attribute->is_taxonomy()
				? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
				: $attribute->get_options();
			$values = self::names( $values );
			$name   = self::plain( wc_attribute_label( $attribute->get_name(), $product ), 80 );
			if ( null !== $name && array() !== $values ) {
				$attributes[] = array(
					'name'   => $name,
					'values' => $values,
				);
			}
			if ( count( $attributes ) >= self::MAX_DETAILS ) {
				break;
			}
		}
		$tags = wp_get_post_terms( $product->get_id(), 'product_tag', array( 'fields' => 'names' ) );
		return array(
			'short_description' => self::plain( (string) $product->get_short_description( 'edit' ), self::SHORT_CHARS ),
			'description'       => self::plain( (string) $product->get_description( 'edit' ), self::LONG_CHARS ),
			'attributes'        => $attributes,
			'tags'              => self::names( $tags ),
		);
	}

	/**
	 * Una lista de nombres limpia (términos u opciones de un atributo).
	 *
	 * @param mixed $names Nombres, o el error de WordPress.
	 * @return list<string>
	 */
	private static function names( mixed $names ): array {
		$out = array();
		foreach ( array_slice( is_array( $names ) ? array_values( $names ) : array(), 0, self::MAX_DETAILS ) as $name ) {
			$name = is_scalar( $name ) ? self::plain( (string) $name, 80 ) : null;
			if ( null !== $name ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * El texto de una ficha sin HTML, shortcodes ni entidades, cortado en una frase o una palabra completa. Null si queda vacío.
	 * No ejecuta los shortcodes: solo los quita (también los de un constructor visual que no esté cargado en la tarea).
	 *
	 * @param string $html Contenido.
	 * @param int    $max  Largo máximo.
	 */
	public static function plain( string $html, int $max ): ?string {
		$text = (string) preg_replace( '/\[\/?[a-z][a-z0-9_-]*(?:\s[^\]]*)?\/?\]/i', ' ', strip_shortcodes( $html ) );
		// Los bloques se separan: «<li>Lana</li><li>Lino</li>» no es «LanaLino».
		$text = (string) preg_replace( '/<\/?(?:p|div|li|ul|ol|br|h[1-6]|tr|td|th|table|section)\b[^>]*>/i', "\n", $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = trim( (string) preg_replace( array( '/[^\S\n]+/u', '/\s*\n\s*/u' ), array( ' ', "\n" ), $text ) );
		if ( '' === $text ) {
			return null;
		}
		if ( mb_strlen( $text ) <= $max ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, $max - 1 );
		if ( 1 === preg_match( '/^.*[.!?](?=\s)/su', $cut, $m ) && mb_strlen( $m[0] ) > $max / 2 ) {
			return $m[0];
		}
		if ( 1 === preg_match( '/^.*(?=\s)/su', $cut, $m ) && mb_strlen( $m[0] ) > $max / 2 ) {
			$cut = rtrim( $m[0] );
		}
		return $cut . '…';
	}

	/**
	 * GTIN normalizado: sin espacios, puntos ni guiones, con 8, 12, 13 o 14 dígitos (GTIN-8, UPC-A, EAN-13 y GTIN-14)
	 * y su dígito de control de GS1 correcto; si no, null. Cumple `^[0-9]{8,14}$` del contrato. Sin WordPress.
	 *
	 * @param mixed $value Texto, número o el arreglo de una meta de feeds.
	 */
	public static function normalize_gtin( mixed $value ): ?string {
		if ( is_array( $value ) ) {
			foreach ( self::GTIN_ARRAY_KEYS as $key ) {
				$gtin = isset( $value[ $key ] ) && ! is_array( $value[ $key ] ) ? self::normalize_gtin( $value[ $key ] ) : null;
				if ( null !== $gtin ) {
					return $gtin;
				}
			}
			return null;
		}
		if ( is_int( $value ) ) {
			$value = (string) $value;
		}
		if ( ! is_string( $value ) || strlen( $value ) > 40 ) {
			return null;
		}
		$digits = (string) preg_replace( '/[\s.\-]+/', '', $value );
		if ( 1 !== preg_match( '/^[0-9]{8,14}$/', $digits ) || ! in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) ) {
			return null;
		}
		$sum = 0;
		$len = strlen( $digits );
		for ( $i = $len - 2, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight ) {
			$sum += (int) $digits[ $i ] * $weight;
		}
		return ( 10 - $sum % 10 ) % 10 === (int) $digits[ $len - 1 ] ? $digits : null;
	}

	/**
	 * ¿Está activo el costo de los productos (COGS) nativo de WooCommerce?
	 */
	public static function cogs_enabled(): bool {
		return 'yes' === get_option( 'woocommerce_feature_cost_of_goods_sold_enabled', 'no' );
	}

	/**
	 * Limpia la caché (procesos largos).
	 */
	public static function reset(): void {
		self::$terms = array();
	}

	/**
	 * Lee términos con caché.
	 *
	 * @param int $product_id ID.
	 * @return array{category_ids: list<string>, brand: ?string}
	 */
	private static function terms( int $product_id ): array {
		if ( isset( self::$terms[ $product_id ] ) ) {
			return self::$terms[ $product_id ];
		}
		$post_id = $product_id;
		$parent  = (int) wp_get_post_parent_id( $product_id );
		if ( $parent > 0 && 'product_variation' === get_post_type( $product_id ) ) {
			$post_id = $parent;
		}
		$cats  = wc_get_product_term_ids( $post_id, 'product_cat' );
		$brand = null;
		foreach ( self::BRAND_TAXONOMIES as $taxonomy ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			$terms = get_the_terms( $post_id, $taxonomy );
			if ( is_array( $terms ) && array() !== $terms ) {
				$brand = mb_substr( (string) $terms[0]->name, 0, 120 );
				break;
			}
		}
		if ( count( self::$terms ) > 2000 ) {
			self::$terms = array();
		}
		self::$terms[ $product_id ] = array(
			'category_ids' => array_values( array_map( 'strval', $cats ) ),
			'brand'        => $brand,
		);
		return self::$terms[ $product_id ];
	}
}
