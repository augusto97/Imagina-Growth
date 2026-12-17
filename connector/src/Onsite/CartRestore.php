<?php
/**
 * Carrito restaurable desde un mensaje (docs/api-connector.md §6.1, connector/CLAUDE.md §8).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\Variations;
use ImaginaGrowth\Connector\Tracking\PageToken;

/**
 * `?igr_cart=<payload>.<firma>`: verifica la firma con el secreto actual o el
 * anterior y el vencimiento, arma el carrito (reemplaza o suma; omite lo que ya no
 * existe o no tiene stock), aplica el cupón y redirige al checkout conservando
 * `_igr` y los `utm_*`. **No llama al hub** y la respuesta nunca se cachea.
 * Un producto variable sin su opción toma la opción por defecto o la única que
 * se puede comprar (0.1.7, `Support\Variations`); si hay que elegir y nada más
 * entró al carrito, lleva a la página del producto para que la persona elija.
 * Si el enlace no sirve, lleva a la tienda sin mostrar errores.
 *
 * 0.1.23 (0.67.0, G12 y G13): solo acepta un token de carrito (no uno de usuario
 * ni de pedido); si la sesión ya tiene otro carrito, suma sin vaciarlo ni cambiar
 * lo que ya tenía y no guarda `restored_from` (abrir el enlace de otra persona no
 * borra el carrito ni cambia la atribución); y no hace nada si el navegador lo
 * pide como imagen, script o marco (`Sec-Fetch-Dest` distinto de `document`).
 */
final class CartRestore {

	public const PARAM           = 'igr_cart';
	public const SESSION_RESTORE = 'igr_restored_from';

	private const MAX_ITEMS = 50;

	/**
	 * La página del primer producto variable que necesitaba elegir la opción (o null).
	 *
	 * @var string|null
	 */
	private static ?string $choose = null;

	/**
	 * Registra el hook (antes que el `checkout.started` del CartCollector).
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'on_template_redirect' ), 1, 0 );
	}

	/**
	 * Atiende la petición si trae `igr_cart`.
	 */
	public static function on_template_redirect(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- La firma HMAC del enlace es la verificación.
		$token = isset( $_GET[ self::PARAM ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ self::PARAM ] ) ) : '';
		if ( '' === $token ) {
			return;
		}
		self::no_cache();
		if ( ! self::is_navigation( isset( $_SERVER['HTTP_SEC_FETCH_DEST'] ) ? sanitize_key( wp_unslash( (string) $_SERVER['HTTP_SEC_FETCH_DEST'] ) ) : null ) ) {
			// Una imagen o un script con el enlace (en un comentario, en otro sitio) no toca el carrito.
			Logger::debug( 'Enlace de carrito pedido sin abrir la página: no se toca el carrito' );
			wp_safe_redirect( home_url( '/' ), 302, 'Imagina Growth' );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Solo se copian los parámetros de seguimiento.
		$url = self::process( $token, wp_unslash( $_GET ) );
		wp_safe_redirect( $url, 302, 'Imagina Growth' );
		exit;
	}

	/**
	 * Restaura el carrito y devuelve la URL a la que se redirige.
	 *
	 * @param string               $token Token del enlace.
	 * @param array<string, mixed> $query Parámetros de la URL (para conservar `_igr` y `utm_*`).
	 */
	public static function process( string $token, array $query = array() ): string {
		$keep = self::tracking_params( $query );
		$home = add_query_arg( $keep, home_url( '/' ) );
		if ( ! Connection::is_connected() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return $home;
		}
		$data = PageToken::verify( $token, Connection::valid_secrets(), Connection::site_id(), null, PageToken::TYP_CART );
		if ( null === $data || ! is_array( $data['items'] ?? null ) ) {
			Logger::debug( 'Enlace de carrito inválido o vencido' );
			return $home;
		}
		self::$choose = null;
		try {
			$added = self::fill( $data );
		} catch ( \Throwable $e ) {
			Logger::error( 'No se pudo restaurar el carrito: ' . $e->getMessage() );
			return $home;
		}
		if ( 0 === $added ) {
			// Nada entró: si un producto necesita que la persona elija la opción, a su página; si no, a la tienda.
			if ( null !== self::$choose ) {
				Logger::debug( 'Enlace de carrito con un producto variable sin opción: se lleva a su página' );
				return add_query_arg( $keep, self::$choose );
			}
			if ( WC()->cart->is_empty() ) {
				Logger::debug( 'Enlace de carrito sin productos que se puedan comprar' );
				return $home;
			}
		}
		return add_query_arg( $keep, wc_get_checkout_url() );
	}

	/**
	 * Arma el carrito.
	 *
	 * @param array<string, mixed> $data Payload verificado.
	 * @return int Ítems agregados.
	 */
	private static function fill( array $data ): int {
		$cart   = WC()->cart;
		$ref    = isset( $data['cart'] ) && is_string( $data['cart'] ) && 1 === preg_match( '/^[A-Za-z0-9_]{4,40}$/', $data['cart'] ) ? $data['cart'] : null;
		$own    = $cart->is_empty() || ( null !== $ref && WC()->session && WC()->session->get( self::SESSION_RESTORE ) === $ref );
		$before = $own ? array() : self::ids_in_cart( $cart );
		if ( $own && 'merge' !== ( $data['mode'] ?? 'replace' ) ) {
			$cart->empty_cart();
		}
		$added = 0;
		foreach ( array_slice( (array) $data['items'], 0, self::MAX_ITEMS ) as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$product_id   = (int) ( $item['product_id'] ?? 0 );
			$variation_id = (int) ( $item['variation_id'] ?? 0 );
			$qty          = max( 1, (int) round( (float) ( $item['qty'] ?? 1 ) ) );
			$product      = wc_get_product( $variation_id > 0 ? $variation_id : $product_id );
			if ( $product instanceof \WC_Product_Variable ) {
				$variation = Variations::resolve( $product );
				if ( null === $variation ) {
					self::$choose ??= $product->is_visible() ? (string) $product->get_permalink() : null;
					continue;
				}
				$product = $variation;
			}
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			if ( $product->managing_stock() && ! $product->backorders_allowed() ) {
				$qty = min( $qty, max( 1, (int) $product->get_stock_quantity() ) );
			}
			$variation = $product instanceof \WC_Product_Variation ? $product : null;
			$parent    = null !== $variation ? $variation->get_parent_id() : $product->get_id();
			if ( isset( $before[ $product->get_id() ] ) ) {
				// El carrito de la sesión ya lo tiene: no se cambia su cantidad.
				continue;
			}
			if ( false !== $cart->add_to_cart( $parent, $qty, null !== $variation ? $variation->get_id() : 0, null !== $variation ? Variations::attributes( $variation ) : array() ) ) {
				++$added;
			}
		}
		$coupon = isset( $data['coupon'] ) && is_string( $data['coupon'] ) ? wc_format_coupon_code( $data['coupon'] ) : '';
		if ( '' !== $coupon && ! $cart->has_discount( $coupon ) ) {
			$cart->apply_coupon( $coupon );
		}
		// Los avisos de «agregado al carrito» o de stock no tienen sentido para quien llega desde un mensaje.
		wc_clear_notices();
		if ( $own && null !== $ref && WC()->session ) {
			WC()->session->set( self::SESSION_RESTORE, $ref );
		}
		$cart->calculate_totals();
		// El `cart.updated` con `restored_from` sale ya, sin esperar el límite de 30 s.
		CartCollector::record_now();
		return $added;
	}

	/**
	 * Si la petición abre la página (o el navegador no lo dice).
	 *
	 * @param string|null $dest Cabecera `Sec-Fetch-Dest`.
	 */
	public static function is_navigation( ?string $dest ): bool {
		return null === $dest || '' === $dest || 'document' === $dest;
	}

	/**
	 * Los productos (o variaciones) que ya están en el carrito.
	 *
	 * @param \WC_Cart $cart Carrito.
	 * @return array<int, true>
	 */
	private static function ids_in_cart( \WC_Cart $cart ): array {
		$ids = array();
		foreach ( $cart->get_cart() as $item ) {
			$ids[ (int) ( empty( $item['variation_id'] ) ? $item['product_id'] : $item['variation_id'] ) ] = true;
		}
		return $ids;
	}

	/**
	 * `_igr` y `utm_*` de la URL original.
	 *
	 * @param array<string, mixed> $query Parámetros.
	 * @return array<string, string>
	 */
	public static function tracking_params( array $query ): array {
		$keep = array();
		foreach ( $query as $key => $value ) {
			$key = (string) $key;
			if ( ! is_string( $value ) || ( '_igr' !== $key && 1 !== preg_match( '/^utm_(source|medium|campaign|content|term|id)$/', $key ) ) ) {
				continue;
			}
			$value = sanitize_text_field( $value );
			if ( '' !== $value && strlen( $value ) <= 200 ) {
				$keep[ $key ] = rawurlencode( $value );
			}
		}
		return $keep;
	}

	/**
	 * La respuesta es personal: ninguna caché la guarda.
	 */
	private static function no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante estándar de los plugins de caché.
		}
		do_action( 'litespeed_control_set_nocache', 'Imagina Growth: carrito restaurado' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook de LiteSpeed Cache.
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}
	}
}
