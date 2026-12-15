<?php
/**
 * Elementos automáticos en la tienda (connector/CLAUDE.md §10): «Avísame», «Gana N
 * puntos», banner superior, recomendaciones en la ficha y en el carrito (0.1.12), valor
 * del carrito para los widgets, lo que se acaba de agregar al carrito (0.1.18) y fotos de
 * las reseñas.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Support\Money;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Nada de esto consulta la base de datos en páginas cacheables: los interruptores vienen
 * de `igr_state` (autocargada) y el HTML es el mismo para todos los visitantes.
 */
final class Store {

	public const CART_COOKIE = '_igr_ct';

	/**
	 * Lo que se acaba de agregar al carrito (0.1.18, sugeridos al agregar del hub 0.55.0):
	 * `<id del producto>.<unix>`, dos minutos. No identifica a nadie.
	 */
	public const ADDED_COOKIE = '_igr_add';

	/** Segundos que vive `_igr_add`: lo justo para la página que recarga el formulario. */
	public const ADDED_TTL = 120;

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_single_product_summary', array( self::class, 'product_points' ), 11 );
		add_action( 'woocommerce_single_product_summary', array( self::class, 'product_watch' ), 35 );
		add_action( 'woocommerce_proceed_to_checkout', array( self::class, 'cart_points' ), 5 );
		add_action( 'woocommerce_set_cart_cookies', array( self::class, 'cart_cookie' ) );
		add_action( 'woocommerce_add_to_cart', array( self::class, 'added_cookie' ), 10, 2 );
		add_action( 'wp_body_open', array( self::class, 'top_banner' ) );
		// 0.1.12 (W8): después de las pestañas de la ficha y antes de «También te puede gustar» de WooCommerce (15).
		add_action( 'woocommerce_after_single_product_summary', array( self::class, 'product_reco' ), 14 );
		add_action( 'woocommerce_after_cart', array( self::class, 'cart_reco' ) );
		add_filter( 'render_block_woocommerce/cart', array( self::class, 'cart_block_reco' ) );
		add_action( 'woocommerce_review_before_comment_text', array( self::class, 'review_title' ) );
		add_action( 'woocommerce_review_after_comment_text', array( self::class, 'review_media' ) );
	}

	/**
	 * Producto de la ficha actual.
	 */
	private static function product(): ?\WC_Product {
		global $product;
		$p = $product instanceof \WC_Product ? $product : wc_get_product( get_queried_object_id() );
		return $p instanceof \WC_Product ? $p : null;
	}

	/**
	 * «Avísame cuando vuelva» si está agotado; «Avísame si baja de precio» si está activo.
	 */
	public static function product_watch(): void {
		$p = self::product();
		if ( null === $p ) {
			return;
		}
		$id = (string) $p->get_id();
		if ( ! $p->is_in_stock() && TrackerConfig::on( 'bis' ) ) {
			echo Slots::bis( $id, 'back_in_stock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
		} elseif ( $p->is_in_stock() && TrackerConfig::on( 'pd' ) ) {
			echo Slots::bis( $id, 'price_drop' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
		}
	}

	/**
	 * «Gana N puntos» debajo del precio.
	 */
	public static function product_points(): void {
		$p = self::product();
		if ( null === $p || ! TrackerConfig::on( 'points' ) || '' === (string) $p->get_price() ) {
			return;
		}
		$ctx = array(
			'productId' => (string) $p->get_id(),
			'price'     => Money::format( $p->get_price() ),
		);
		echo Slots::points( $ctx ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
	}

	/**
	 * «Gana N puntos» en el carrito (la página del carrito no se cachea).
	 */
	public static function cart_points(): void {
		if ( ! TrackerConfig::on( 'points' ) || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return;
		}
		echo Slots::points( array( 'cartTotal' => Money::format( WC()->cart->get_total( 'edit' ) ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
	}

	/**
	 * «Se compran juntos» en la ficha, con «Llévalos juntos» si el producto es simple y tiene stock. El HTML es el mismo
	 * para todos los visitantes (cacheable); si el hub no tiene nada que recomendar, el tracker recoge el espacio.
	 */
	public static function product_reco(): void {
		$p = self::product();
		if ( null === $p || ! TrackerConfig::on( 'rp' ) ) {
			return;
		}
		$html = Slots::reco(
			array(
				'type'       => 'bought_together',
				'product_id' => (string) $p->get_id(),
				'limit'      => 4,
				'bundle'     => '1',
			)
		);
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
	}

	/**
	 * «Completa tu compra» debajo del carrito clásico (la página del carrito no se cachea: lleva sus productos).
	 */
	public static function cart_reco(): void {
		if ( TrackerConfig::on( 'rc' ) ) {
			echo self::cart_slot(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
		}
	}

	/**
	 * «Completa tu compra» después del bloque del carrito (fuera del árbol de React del bloque).
	 *
	 * @param mixed $html HTML del bloque.
	 */
	public static function cart_block_reco( mixed $html ): mixed {
		if ( ! is_string( $html ) || is_admin() || ! TrackerConfig::on( 'rc' ) ) {
			return $html;
		}
		return $html . self::cart_slot();
	}

	/**
	 * El slot de «Completa tu compra» (lleva los productos del carrito).
	 */
	private static function cart_slot(): string {
		return Slots::reco(
			array(
				'type'  => 'complete_cart',
				'limit' => 4,
			)
		);
	}

	/**
	 * Banner superior por segmento (flotante: no reserva espacio).
	 */
	public static function top_banner(): void {
		if ( TrackerConfig::on( 'top' ) && ! ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			echo Slots::banner( array( 'placement' => 'top' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Slots::html escapa.
		}
	}

	/**
	 * Valor del carrito para la regla `cart_value_min` de los widgets: cookie de sesión
	 * `_igr_ct` que se escribe cuando WooCommerce escribe las suyas (no identifica a nadie).
	 *
	 * @param mixed $set true si el carrito tiene productos.
	 */
	public static function cart_cookie( mixed $set ): void {
		if ( headers_sent() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart || ! Slots::available() ) {
			return;
		}
		$value = $set ? Money::format( (float) WC()->cart->get_subtotal() + (float) WC()->cart->get_subtotal_tax() ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Solo se compara.
		if ( ( $_COOKIE[ self::CART_COOKIE ] ?? '' ) === $value ) {
			return;
		}
		wc_setcookie( self::CART_COOKIE, $value, '' === $value ? time() - HOUR_IN_SECONDS : 0, is_ssl(), false );
		$_COOKIE[ self::CART_COOKIE ] = $value;
	}

	/**
	 * Lo que se acaba de agregar (0.1.18): el paquete `igr-w-store.js` lo lee para mostrar los
	 * sugeridos al agregar, también cuando el formulario de la ficha recarga la página. Va el
	 * producto padre (el de la ficha), no la variación.
	 *
	 * @param mixed $cart_item_key Clave del renglón del carrito (no se usa).
	 * @param mixed $product_id    Producto agregado.
	 */
	public static function added_cookie( mixed $cart_item_key, mixed $product_id ): void {
		unset( $cart_item_key );
		if ( headers_sent() || ! is_numeric( $product_id ) || (int) $product_id <= 0 || ! Slots::available() ) {
			return;
		}
		$value = self::added_value( (int) $product_id, time() );
		setcookie(
			self::ADDED_COOKIE,
			$value,
			array(
				'expires'  => time() + self::ADDED_TTL,
				'path'     => defined( 'COOKIEPATH' ) && '' !== COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::ADDED_COOKIE ] = $value;
	}

	/**
	 * El valor de `_igr_add`: `<id del producto>.<unix>`.
	 *
	 * @param int $product_id Producto.
	 * @param int $now        Momento (unix).
	 */
	public static function added_value( int $product_id, int $now ): string {
		return $product_id . '.' . $now;
	}

	/**
	 * Título de una reseña publicada desde el hub.
	 *
	 * @param mixed $comment Comentario.
	 */
	public static function review_title( mixed $comment ): void {
		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}
		$title = (string) get_comment_meta( (int) $comment->comment_ID, 'igr_title', true );
		if ( '' !== $title ) {
			echo '<p class="igr-review-title"><strong>' . esc_html( $title ) . '</strong></p>';
		}
	}

	/**
	 * Fotos y videos de una reseña publicada desde el hub, debajo del texto.
	 *
	 * @param mixed $comment Comentario.
	 */
	public static function review_media( mixed $comment ): void {
		if ( ! $comment instanceof \WP_Comment ) {
			return;
		}
		$media = json_decode( (string) get_comment_meta( (int) $comment->comment_ID, 'igr_media', true ), true );
		if ( ! is_array( $media ) || array() === $media ) {
			return;
		}
		$out = '';
		foreach ( array_slice( $media, 0, 10 ) as $i => $m ) {
			$url = is_array( $m ) ? esc_url( (string) ( $m['url'] ?? '' ), array( 'http', 'https' ) ) : '';
			if ( '' === $url ) {
				continue;
			}
			$video = 'video' === ( $m['type'] ?? '' );
			$thumb = esc_url( (string) ( $m['thumb'] ?? ( $video ? '' : $m['url'] ) ), array( 'http', 'https' ) );
			/* translators: %d: número de la foto o del video. */
			$label = sprintf( $video ? __( 'Ver el video %d de la reseña', 'imagina-growth' ) : __( 'Ver la foto %d de la reseña', 'imagina-growth' ), $i + 1 );
			$inner = '' !== $thumb
				? '<img src="' . $thumb . '" alt="" loading="lazy" decoding="async" width="72" height="72" style="width:72px;height:72px;object-fit:cover;border-radius:6px">'
				: '<span>' . esc_html__( 'Video', 'imagina-growth' ) . '</span>';
			$out  .= '<a href="' . $url . '" target="_blank" rel="noopener" aria-label="' . esc_attr( $label ) . '">' . $inner . '</a>';
		}
		if ( '' !== $out ) {
			echo '<div class="igr-review-media" style="display:flex;flex-wrap:wrap;gap:8px;margin:8px 0">' . $out . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Cada parte se escapó arriba.
		}
	}
}
