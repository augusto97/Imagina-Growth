<?php
/**
 * Preguntas frecuentes en la ficha del producto (0.1.19, hub 0.56.0, api-connector.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Support\PageCache;
use ImaginaGrowth\Connector\Support\Woo;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * El hub manda con `product.qa.set` la lista publicada completa de un producto; el plugin la guarda en la meta `_igr_qa`
 * (JSON) y la pinta en la pestaña «Preguntas frecuentes» (`woocommerce_product_tabs`) y en `[igr_preguntas]`. El HTML
 * sale del servidor y es el mismo para todos los visitantes (compatible con la caché de página): sin JavaScript, sin
 * llamadas al hub y sin consultas extra en la ficha (la meta del producto ya está en la caché de objetos). Debajo, un
 * enlace «¿Tienes otra pregunta? Escríbenos» a WhatsApp solo si el sitio tiene los números del negocio en el plugin.
 */
final class ProductQa {

	public const META      = '_igr_qa';
	public const TAB       = 'igr_qa';
	public const MAX_ITEMS = 30;
	public const MAX_Q     = 300;
	public const MAX_A     = 1000;
	public const MAX_ID    = 40;

	/**
	 * Registra la pestaña (solo con WooCommerce: `Plugin::boot`). El shortcode lo registra `Shortcodes` siempre.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_product_tabs', array( self::class, 'tabs' ), 20 );
	}

	/**
	 * ¿Encendido? (`qa` de `igr_state`: el hub y el interruptor de «En el sitio»; no depende del tracker).
	 */
	public static function enabled(): bool {
		return TrackerConfig::flag( 'qa' );
	}

	/**
	 * Agrega la pestaña si el producto tiene preguntas publicadas.
	 *
	 * @param mixed $tabs Pestañas de WooCommerce.
	 * @return mixed
	 */
	public static function tabs( mixed $tabs ): mixed {
		if ( ! is_array( $tabs ) || ! self::enabled() ) {
			return $tabs;
		}
		$id = self::current_product();
		if ( null === $id || array() === self::items( $id ) ) {
			return $tabs;
		}
		$tabs[ self::TAB ] = array(
			'title'    => __( 'Preguntas frecuentes', 'imagina-growth' ),
			'priority' => 25,
			'callback' => array( self::class, 'tab_content' ),
		);
		return $tabs;
	}

	/**
	 * Contenido de la pestaña.
	 */
	public static function tab_content(): void {
		$id = self::current_product();
		if ( null !== $id ) {
			echo self::html( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escapado en html().
		}
	}

	/**
	 * `[igr_preguntas]` (producto actual) o `[igr_preguntas id="88"]`.
	 *
	 * @param mixed $atts Atributos.
	 */
	public static function shortcode( mixed $atts ): string {
		$atts = is_array( $atts ) ? $atts : array();
		$id   = Slots::numeric_id( $atts['id'] ?? '' );
		$id   = null !== $id ? (int) $id : self::current_product();
		if ( null === $id || ! self::enabled() ) {
			return '';
		}
		return self::html( $id );
	}

	/**
	 * El producto de la ficha actual (también dentro de la descripción o de un constructor), o null.
	 */
	private static function current_product(): ?int {
		global $product;
		if ( $product instanceof \WC_Product ) {
			return (int) $product->get_id();
		}
		$id = Slots::current_product();
		return null !== $id ? (int) $id : null;
	}

	/**
	 * HTML de las preguntas de un producto (vacío si no tiene o no es un producto publicado).
	 *
	 * @param int $product_id Producto.
	 */
	public static function html( int $product_id ): string {
		if ( ! Woo::active() ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || $product->is_type( 'variation' ) || 'publish' !== $product->get_status() ) {
			return '';
		}
		$items = self::items( $product_id );
		if ( array() === $items ) {
			return '';
		}
		$out  = '<div class="igr-qa">';
		$out .= '<h2>' . esc_html__( 'Preguntas frecuentes', 'imagina-growth' ) . '</h2>';
		foreach ( $items as $item ) {
			$out .= '<details class="igr-qa-item" style="border-bottom:1px solid rgba(0,0,0,.1);padding:10px 0">'
				. '<summary style="cursor:pointer;font-weight:600">' . esc_html( $item['q'] ) . '</summary>'
				. '<div class="igr-qa-answer" style="margin-top:8px">' . wpautop( esc_html( $item['a'] ) ) . '</div>'
				. '</details>';
		}
		$ask = self::ask_url( html_entity_decode( wp_strip_all_tags( $product->get_name() ), ENT_QUOTES ) );
		if ( null !== $ask ) {
			$out .= '<p class="igr-qa-ask" style="margin-top:12px"><a href="' . esc_url( $ask ) . '" target="_blank" rel="noopener">' . esc_html__( '¿Tienes otra pregunta? Escríbenos', 'imagina-growth' ) . '</a></p>';
		}
		return $out . '</div>';
	}

	/**
	 * Enlace de WhatsApp para preguntar, solo si el sitio tiene los números del negocio en el plugin (los mismos de la
	 * atribución de WhatsApp: al tocarlo, el tracker le agrega la referencia corta y cuenta el clic). Igual para todos.
	 *
	 * @param string $product_name Nombre del producto.
	 */
	public static function ask_url( string $product_name ): ?string {
		$trk     = TrackerConfig::get();
		$numbers = is_array( $trk['wa']['numbers'] ?? null ) ? array_values( $trk['wa']['numbers'] ) : array();
		$number  = (string) ( $numbers[0] ?? '' );
		if ( 1 !== preg_match( '/^\d{8,15}$/', $number ) ) {
			return null;
		}
		/* translators: %s: nombre del producto. */
		$text = sprintf( __( 'Hola, tengo una pregunta sobre %s', 'imagina-growth' ), mb_substr( $product_name, 0, 200 ) );
		return 'https://wa.me/' . $number . '?text=' . rawurlencode( $text );
	}

	/**
	 * Preguntas guardadas de un producto (revisadas otra vez al leer).
	 *
	 * @param int $product_id Producto.
	 * @return list<array{id: string, q: string, a: string}>
	 */
	public static function items( int $product_id ): array {
		$raw  = get_post_meta( $product_id, self::META, true );
		$list = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
		if ( ! is_array( $list ) ) {
			return array();
		}
		$out = array();
		foreach ( array_slice( $list, 0, self::MAX_ITEMS ) as $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['q'] ?? null ) || ! is_string( $item['a'] ?? null ) || '' === $item['q'] || '' === $item['a'] ) {
				continue;
			}
			$out[] = array(
				'id' => is_string( $item['id'] ?? null ) ? $item['id'] : '',
				'q'  => $item['q'],
				'a'  => $item['a'],
			);
		}
		return $out;
	}

	/**
	 * Guarda la lista completa (vacía la borra) y limpia la caché de la página del producto.
	 *
	 * @param int                                           $product_id Producto.
	 * @param list<array{id: string, q: string, a: string}> $items      Lista ya normalizada.
	 */
	public static function save( int $product_id, array $items ): void {
		if ( array() === $items ) {
			delete_post_meta( $product_id, self::META );
		} else {
			update_post_meta( $product_id, self::META, wp_slash( Json::encode( $items ) ) );
		}
		PageCache::purge_post( $product_id );
	}

	/**
	 * Valida y limpia `items` de `product.qa.set` (sin WordPress: lo prueba la suite unitaria). Texto plano: se quita el
	 * HTML y se vuelve a cortar (300 la pregunta, 1.000 la respuesta). Un `id` inválido, una pregunta o una respuesta
	 * vacías o más de 30 elementos responden `422 invalid_args`.
	 *
	 * @param mixed $value Lista del hub.
	 * @return list<array{id: string, q: string, a: string}>
	 * @throws \ImaginaGrowth\Connector\Commands\CommandError Si no es válida.
	 */
	public static function normalize( mixed $value ): array {
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los mensajes van en la respuesta JSON del comando, no en HTML.
		if ( ! is_array( $value ) || ! array_is_list( $value ) ) {
			throw Args::invalid( 'items', 'debe ser una lista' );
		}
		if ( count( $value ) > self::MAX_ITEMS ) {
			throw Args::invalid( 'items', sprintf( 'admite hasta %d preguntas', self::MAX_ITEMS ) );
		}
		$out = array();
		foreach ( $value as $i => $item ) {
			if ( ! is_array( $item ) ) {
				throw Args::invalid( 'items.' . $i, 'debe ser un objeto con id, q y a' );
			}
			$id = $item['id'] ?? null;
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,' . self::MAX_ID . '}$/', $id ) ) {
				throw Args::invalid( 'items.' . $i . '.id', sprintf( 'debe tener de 1 a %d letras, números, guiones o guiones bajos', self::MAX_ID ) );
			}
			$q = is_string( $item['q'] ?? null ) ? self::plain( $item['q'], self::MAX_Q, false ) : '';
			$a = is_string( $item['a'] ?? null ) ? self::plain( $item['a'], self::MAX_A, true ) : '';
			if ( '' === $q ) {
				throw Args::invalid( 'items.' . $i . '.q', 'es obligatorio' );
			}
			if ( '' === $a ) {
				throw Args::invalid( 'items.' . $i . '.a', 'es obligatorio' );
			}
			$out[] = array(
				'id' => $id,
				'q'  => $q,
				'a'  => $a,
			);
		}
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		return $out;
	}

	/**
	 * Texto plano: sin HTML (ni el contenido de `script` y `style`), sin caracteres de control, UTF-8 válido, espacios
	 * normalizados (la respuesta conserva los saltos de línea, como mucho una línea en blanco) y cortado.
	 *
	 * @param string $text      Texto.
	 * @param int    $max       Largo máximo en caracteres.
	 * @param bool   $multiline ¿Conserva los saltos de línea?
	 */
	public static function plain( string $text, int $max, bool $multiline ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = (string) mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );
		$text = strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Función pura (también sin WordPress); `script` y `style` ya se quitaron arriba.
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $text );
		if ( $multiline ) {
			$text = (string) preg_replace( '/[^\S\n]+/u', ' ', $text );
			$text = (string) preg_replace( '/ *\n */u', "\n", $text );
			$text = (string) preg_replace( '/\n{3,}/u', "\n\n", $text );
		} else {
			$text = (string) preg_replace( '/\s+/u', ' ', $text );
		}
		return trim( mb_substr( trim( $text ), 0, $max ) );
	}
}
