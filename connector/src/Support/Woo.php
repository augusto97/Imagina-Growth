<?php
/**
 * ¿Hay una tienda WooCommerce activa? El plugin también funciona en sitios sin WooCommerce (connector/CLAUDE.md §1).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Un sitio sin WooCommerce puede tener productos, categorías o reseñas en la base de datos (un WooCommerce que se
 * desactivó o desinstaló sin borrar sus datos): lo que lee la tienda pregunta aquí primero, no a la base de datos.
 */
final class Woo {

	/**
	 * WooCommerce está cargado y sus funciones existen.
	 */
	public static function active(): bool {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' ) && function_exists( 'wc_get_orders' );
	}
}
