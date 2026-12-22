<?php
/**
 * Espacios (slots) para los widgets de la Fase 3 (connector/CLAUDE.md §10, api-connector.md §7).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Support\Money;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * `<div class="igr-slot" data-igr-slot="…" data-igr-ctx='{…}' style="min-height:…">`: el
 * HTML no depende del visitante (cacheable) y reserva su altura para no causar CLS. El
 * tracker lo llena después de cargar la página. Lo usan los bloques, los *shortcodes*,
 * los widgets de Elementor y los ganchos de WooCommerce.
 */
final class Slots {

	public const RECO_KINDS = array( 'para_ti', 'bought_together', 'recently_viewed', 'best_sellers_category', 'trending', 'complete_cart' );
	public const LAYOUTS    = array( 'list', 'carousel', 'gallery', 'badge' );

	/**
	 * Altura reservada por defecto (px).
	 */
	private const HEIGHTS = array(
		'form'     => 320,
		'quiz'     => 360,
		'reco'     => 360,
		'list'     => 420,
		'carousel' => 300,
		'gallery'  => 280,
		'badge'    => 22,
		'bis'      => 44,
		'points'   => 24,
		'loyalty'  => 480,
		'program'  => 420,
		'banner'   => 56,
	);

	/**
	 * ¿Se pueden pintar slots? (sitio conectado, tracker activo y URL de widgets).
	 */
	public static function available(): bool {
		$trk = TrackerConfig::get();
		return null !== $trk && ! empty( $trk['on'] ) && '' !== ( $trk['wu'] ?? '' );
	}

	/**
	 * HTML de un slot.
	 *
	 * @param string               $slot   Tipo (form, quiz, reco, reviews, bis, points, loyalty, program, banner, wallet).
	 * @param array<string, mixed> $ctx    `data-igr-ctx` (no puede depender del visitante en páginas cacheables).
	 * @param int                  $height Altura reservada en px (0 = sin reservar).
	 * @param bool                 $auto   Lo puso el plugin solo (0.1.27): si el negocio ya puso ese elemento en la
	 *                                     página, el navegador recoge este y no sale dos veces.
	 */
	public static function html( string $slot, array $ctx, int $height, bool $auto = false ): string {
		if ( ! self::available() ) {
			return '';
		}
		$json  = (string) wp_json_encode( (object) $ctx, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$style = ( $auto ? ' data-igr-auto="1"' : '' ) . ( $height > 0 ? ' style="min-height:' . $height . 'px"' : '' );
		return '<div class="igr-slot igr-slot-' . esc_attr( $slot ) . '" data-igr-slot="' . esc_attr( $slot ) . '" data-igr-ctx="' . esc_attr( $json ) . '"' . $style . '></div>';
	}

	/**
	 * Altura: la indicada (entre 0 y 2000) o la de por defecto.
	 *
	 * @param mixed  $value Valor del atributo.
	 * @param string $kind  Clave en HEIGHTS.
	 */
	public static function height( mixed $value, string $kind ): int {
		if ( is_numeric( $value ) && '' !== (string) $value ) {
			return max( 0, min( 2000, (int) $value ) );
		}
		return self::HEIGHTS[ $kind ] ?? 0;
	}

	/**
	 * ID de un widget del hub (`wg_…`), o null.
	 *
	 * @param mixed $id Valor.
	 */
	public static function widget_id( mixed $id ): ?string {
		$id = is_string( $id ) ? trim( $id ) : '';
		return 1 === preg_match( '/^wg_[A-Za-z0-9_-]{1,60}$/', $id ) ? $id : null;
	}

	/**
	 * ID numérico como texto, o null.
	 *
	 * @param mixed $id Valor.
	 */
	public static function numeric_id( mixed $id ): ?string {
		$id = is_int( $id ) ? (string) $id : ( is_string( $id ) ? trim( $id ) : '' );
		return 1 === preg_match( '/^[1-9]\d{0,19}$/', $id ) ? $id : null;
	}

	/**
	 * Producto de la página actual (ficha), o null.
	 */
	public static function current_product(): ?string {
		if ( function_exists( 'is_product' ) && is_product() ) {
			return self::numeric_id( (string) get_queried_object_id() );
		}
		return null;
	}

	/**
	 * Formulario incrustado.
	 *
	 * @param array<string, mixed> $atts `id`, `height`.
	 */
	public static function form( array $atts ): string {
		$id = self::widget_id( $atts['id'] ?? '' );
		return null === $id ? '' : self::html( 'form', array( 'widgetId' => $id ), self::height( $atts['height'] ?? null, 'form' ) );
	}

	/**
	 * Quiz incrustado.
	 *
	 * @param array<string, mixed> $atts `id`, `height`.
	 */
	public static function quiz( array $atts ): string {
		$id = self::widget_id( $atts['id'] ?? '' );
		return null === $id ? '' : self::html( 'quiz', array( 'widgetId' => $id ), self::height( $atts['height'] ?? null, 'quiz' ) );
	}

	/**
	 * Recomendaciones. En la ficha toma el producto actual; en el carrito (página que no
	 * se cachea), `complete_cart` lleva los productos del carrito. Con `bundle="1"` (0.1.12),
	 * `bought_together` en la ficha de un producto simple con stock lleva `main` (el producto
	 * de la ficha, igual para todos los visitantes) para pintar «Llévalos juntos» con el total.
	 *
	 * @param array<string, mixed> $atts `type`, `product_id`, `category_id`, `limit`, `title`, `height`, `bundle`.
	 * @param bool                 $auto Lo puso el plugin solo.
	 */
	public static function reco( array $atts, bool $auto = false ): string {
		$kind = sanitize_key( (string) ( $atts['type'] ?? 'trending' ) );
		$kind = in_array( $kind, self::RECO_KINDS, true ) ? $kind : 'trending';
		$ctx  = array(
			'kind'  => $kind,
			'limit' => max( 1, min( 12, (int) ( $atts['limit'] ?? 4 ) ) ),
		);
		$pid  = self::numeric_id( $atts['product_id'] ?? '' ) ?? self::current_product();
		if ( null !== $pid ) {
			$ctx['productId'] = $pid;
		}
		$cat = self::numeric_id( $atts['category_id'] ?? '' );
		if ( null === $cat && function_exists( 'is_product_category' ) && is_product_category() ) {
			$cat = self::numeric_id( (string) get_queried_object_id() );
		}
		if ( null !== $cat ) {
			$ctx['categoryId'] = $cat;
		}
		$title = trim( sanitize_text_field( (string) ( $atts['title'] ?? '' ) ) );
		if ( '' !== $title ) {
			$ctx['title'] = mb_substr( $title, 0, 120 );
		}
		if ( 'bought_together' === $kind && null !== $pid && in_array( (string) ( $atts['bundle'] ?? '' ), array( '1', 'true', 'yes' ), true ) ) {
			$main = self::bundle_main( $pid );
			if ( null !== $main ) {
				$ctx['main'] = $main;
			}
		}
		if ( 'complete_cart' === $kind && function_exists( 'is_cart' ) && is_cart() && function_exists( 'WC' ) && WC()->cart instanceof \WC_Cart ) {
			$ids = array();
			foreach ( WC()->cart->get_cart() as $item ) {
				$ids[] = (string) (int) ( $item['product_id'] ?? 0 );
			}
			$ctx['cart'] = array_values( array_unique( array_filter( $ids ) ) );
		}
		return self::html( 'reco', $ctx, self::height( $atts['height'] ?? null, 'reco' ), $auto );
	}

	/**
	 * El producto principal de «Llévalos juntos»: solo uno simple, publicado, que se puede comprar y con stock (los
	 * que tienen opciones se eligen en su ficha).
	 *
	 * @param string $id Producto.
	 * @return array{id: string, name: string, price: string, image: string|null}|null
	 */
	public static function bundle_main( string $id ): ?array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$p = wc_get_product( (int) $id );
		if ( ! $p instanceof \WC_Product || ! $p->is_type( 'simple' ) || 'publish' !== $p->get_status() || ! $p->is_purchasable() || ! $p->is_in_stock() || '' === (string) $p->get_price() ) {
			return null;
		}
		$image = $p->get_image_id() ? wp_get_attachment_image_url( (int) $p->get_image_id(), 'woocommerce_thumbnail' ) : false;
		return array(
			'id'    => (string) $p->get_id(),
			'name'  => mb_substr( html_entity_decode( $p->get_name(), ENT_QUOTES ), 0, 200 ),
			'price' => Money::format( $p->get_price() ),
			'image' => is_string( $image ) && '' !== $image ? $image : null,
		);
	}

	/**
	 * Reseñas.
	 *
	 * @param array<string, mixed> $atts `product_id`, `layout`, `title`, `height`.
	 */
	public static function reviews( array $atts ): string {
		$layout = sanitize_key( (string) ( $atts['layout'] ?? 'list' ) );
		$layout = in_array( $layout, self::LAYOUTS, true ) ? $layout : 'list';
		$ctx    = array( 'layout' => $layout );
		$pid    = self::numeric_id( $atts['product_id'] ?? '' ) ?? self::current_product();
		if ( null !== $pid ) {
			$ctx['productId'] = $pid;
		}
		$title = trim( sanitize_text_field( (string) ( $atts['title'] ?? '' ) ) );
		if ( '' !== $title ) {
			$ctx['title'] = mb_substr( $title, 0, 120 );
		}
		return self::html( 'reviews', $ctx, self::height( $atts['height'] ?? null, $layout ) );
	}

	/**
	 * Mis recompensas: con `igrUser` en Mi cuenta y el checkout; en otra página (en caché) el tracker pide el token a
	 * `Account::token` y, sin sesión, muestra el programa con «Crear mi cuenta» e «Iniciar sesión».
	 *
	 * @param array<string, mixed> $atts `height`.
	 */
	public static function loyalty( array $atts = array() ): string {
		return self::html( 'loyalty', array(), self::height( $atts['height'] ?? null, 'loyalty' ) );
	}

	/**
	 * La página del programa de puntos (`[igr_program]`, 0.30.0): cómo ganar, cómo canjear, niveles y condiciones con
	 * los botones de la cuenta. El HTML no depende del visitante; si el programa no está activo, el tracker lo recoge.
	 *
	 * @param array<string, mixed> $atts `height`.
	 */
	public static function program( array $atts = array() ): string {
		return self::html( 'program', array(), self::height( $atts['height'] ?? null, 'program' ) );
	}

	/**
	 * Banner por segmento.
	 *
	 * @param array<string, mixed> $atts `placement` (top o account), `height`.
	 */
	public static function banner( array $atts = array() ): string {
		$placement = 'top' === ( $atts['placement'] ?? 'account' ) ? 'top' : 'account';
		// Arriba es flotante (no empuja la página): no reserva espacio.
		$height = 'top' === $placement ? 0 : self::height( $atts['height'] ?? null, 'banner' );
		return self::html( 'banner', array( 'placement' => $placement ), $height );
	}

	/**
	 * «Avísame»: vuelve a tener stock o baja de precio.
	 *
	 * @param string $product_id Producto.
	 * @param string $kind       back_in_stock o price_drop.
	 * @param string $options    Producto con opciones (0.1.27): `any` (todo agotado: se ve desde el principio) o `wait`
	 *                           (el navegador lo muestra al elegir una agotada, así que no reserva espacio).
	 * @param bool   $auto       Lo puso el plugin solo.
	 */
	public static function bis( string $product_id, string $kind, string $options = '', bool $auto = false ): string {
		$ctx = array(
			'productId' => $product_id,
			'kind'      => 'price_drop' === $kind ? 'price_drop' : 'back_in_stock',
		);
		if ( '' !== $options ) {
			$ctx['options'] = $options;
		}
		return self::html( 'bis', $ctx, 'wait' === $options ? 0 : self::HEIGHTS['bis'], $auto );
	}

	/**
	 * Los «Avísame» de un producto: «cuando vuelva» si está agotado o alguna de sus opciones (talla, color) puede estarlo, y
	 * «si baja de precio» si tiene stock.
	 *
	 * @param \WC_Product $p    Producto.
	 * @param bool        $back Con «Avísame cuando vuelva».
	 * @param bool        $drop Con «Avísame si baja de precio».
	 * @param bool        $auto Lo puso el plugin solo.
	 */
	public static function watch_of( \WC_Product $p, bool $back, bool $drop, bool $auto = false ): string {
		$id      = (string) $p->get_id();
		$stock   = $p->is_in_stock();
		$options = $p->is_type( array( 'variable', 'variable-subscription' ) ) ? ( $stock ? 'wait' : 'any' ) : '';
		$html    = $back && ( ! $stock || '' !== $options ) ? self::bis( $id, 'back_in_stock', $options, $auto ) : '';
		return $html . ( $drop && $stock ? self::bis( $id, 'price_drop', '', $auto ) : '' );
	}

	/**
	 * `[igr_avisame]` y su widget de Elementor (0.1.27), para una ficha que no usa los ganchos de WooCommerce. No depende
	 * de la casilla de los elementos automáticos, solo de que los avisos estén activos en el hub.
	 *
	 * @param array<string, mixed> $atts `product_id`, `price_drop` (`1`: también «Avísame si baja de precio»).
	 */
	public static function watch( array $atts = array() ): string {
		$p = self::product_of( $atts['product_id'] ?? '' );
		if ( null === $p || ! TrackerConfig::watches() ) {
			return '';
		}
		return self::watch_of( $p, true, in_array( (string) ( $atts['price_drop'] ?? '' ), array( '1', 'true', 'yes' ), true ) );
	}

	/**
	 * «Gana N puntos».
	 *
	 * @param array<string, string> $ctx  `productId`, `price` o `cartTotal`.
	 * @param bool                  $auto Lo puso el plugin solo.
	 */
	public static function points( array $ctx, bool $auto = false ): string {
		return self::html( 'points', $ctx, self::HEIGHTS['points'], $auto );
	}

	/**
	 * «Gana N puntos» con un producto.
	 *
	 * @param \WC_Product $p    Producto.
	 * @param bool        $auto Lo puso el plugin solo.
	 */
	public static function points_of( \WC_Product $p, bool $auto = false ): string {
		return '' === (string) $p->get_price() ? '' : self::points(
			array(
				'productId' => (string) $p->get_id(),
				'price'     => Money::format( $p->get_price() ),
			),
			$auto
		);
	}

	/**
	 * `[igr_puntos]` y su widget de Elementor (0.1.27); sin un programa activo, el navegador recoge el espacio.
	 *
	 * @param array<string, mixed> $atts `product_id`.
	 */
	public static function product_points( array $atts = array() ): string {
		$p = self::product_of( $atts['product_id'] ?? '' );
		return null === $p ? '' : self::points_of( $p );
	}

	/**
	 * El producto indicado, el del bucle o el de la ficha.
	 *
	 * @param mixed $id ID (opcional).
	 */
	private static function product_of( mixed $id ): ?\WC_Product {
		global $product;
		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$id = self::numeric_id( $id );
		if ( null === $id && $product instanceof \WC_Product ) {
			return $product;
		}
		$p = wc_get_product( (int) ( $id ?? self::current_product() ) );
		return $p instanceof \WC_Product && 'publish' === $p->get_status() ? $p : null;
	}
}
