<?php
/**
 * Limpia la caché de una página cuando el hub cambia algo que se pinta en el HTML del servidor (0.1.19).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Una meta nueva (por ejemplo, las preguntas de un producto) no avisa a los plugins de caché: ellos purgan al guardar
 * la entrada o al aprobar un comentario, no al cambiar una meta. Aquí se limpia la caché de objetos de WordPress y se
 * llama a la purga de una sola página de los plugins de caché que el connector ya conoce (los mismos de
 * `Tracking\Optimizers`): LiteSpeed Cache, WP Rocket y FlyingPress. Nunca purga todo el sitio y nunca hace HTTP.
 */
final class PageCache {

	/**
	 * Limpia la caché de la página de una entrada.
	 *
	 * @param int $post_id Entrada (un producto).
	 */
	public static function purge_post( int $post_id ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		clean_post_cache( $post_id );
		if ( function_exists( 'wc_delete_product_transients' ) && 'product' === get_post_type( $post_id ) ) {
			wc_delete_product_transients( $post_id );
		}
		// LiteSpeed Cache: purga la página y sus etiquetas (la API pública del plugin).
		do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook de LiteSpeed Cache.
		if ( function_exists( 'rocket_clean_post' ) ) {
			rocket_clean_post( $post_id );
		}
		$url = get_permalink( $post_id );
		if ( is_string( $url ) && '' !== $url && class_exists( '\FlyingPress\Purge' ) && is_callable( array( '\FlyingPress\Purge', 'purge_url' ) ) ) {
			call_user_func( array( '\FlyingPress\Purge', 'purge_url' ), $url );
		}
		/**
		 * Después de pedir la purga de la página de una entrada (para otros plugins de caché o un CDN).
		 *
		 * @param int    $post_id Entrada.
		 * @param string $url     Su dirección, o vacío.
		 */
		do_action( 'igr_purge_post', $post_id, is_string( $url ) ? $url : '' );
	}
}
