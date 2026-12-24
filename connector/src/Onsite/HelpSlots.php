<?php
/**
 * La página de ayuda del negocio y su formulario de peticiones, quejas y reclamos en el sitio (0.1.32, hub 0.91.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\Elementor\CaseFormWidget;
use ImaginaGrowth\Connector\Onsite\Elementor\HelpWidget;
use ImaginaGrowth\Connector\Support\PageCache;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * `[igr_ayuda]` pinta el buscador de la ayuda con sus temas (o un botón, o un enlace) y `[igr_pqr]`, el botón del formulario. También como
 * bloques de Gutenberg y widgets de Elementor. Es HTML fijo (compatible con la caché de página) y **sin JavaScript**: un formulario y enlaces a las
 * páginas del hub, sin llamarlo al pintar y sin depender del tracker. Si el negocio no los tiene encendidos en el panel (`help` de
 * `/v1/s/config`, api-connector.md §5.1), no se pinta nada: un enlace que no abre nada es peor que no tenerlo.
 */
final class HelpSlots {

	/**
	 * Lo que se busca en el contenido para saber en qué páginas están (la caché solo se limpia en esas).
	 */
	private const MARKS = array( '[igr_ayuda', '[igr_pqr', '<!-- wp:imagina-growth/help', '<!-- wp:imagina-growth/case-form' );

	/**
	 * Lo mismo en una página hecha con Elementor, que guarda sus widgets aparte.
	 */
	private const ELEMENTOR_MARKS = array( '"widgetType":"igr_help"', '"widgetType":"igr_case_form"', '[igr_ayuda', '[igr_pqr' );

	/**
	 * Cuántas páginas se limpian como mucho cada vez.
	 */
	private const MAX_PAGES = 50;

	/** Un botón que es un enlace: sin esto, un texto largo en el celular se parte y el fondo de un renglón tapa el otro. */
	public const BUTTON = 'display:inline-block;max-width:100%;box-sizing:border-box';

	/**
	 * Registra shortcodes, bloques y widgets de Elementor (siempre: sin conexión no pintan nada, pero no se ven como texto).
	 */
	public static function register(): void {
		add_shortcode( 'igr_ayuda', static fn( mixed $atts ): string => self::help( is_array( $atts ) ? $atts : array() ) );
		add_shortcode( 'igr_pqr', static fn( mixed $atts ): string => self::case_form( is_array( $atts ) ? $atts : array() ) );
		// Con la misma prioridad que `shortcode_unautop`, que va antes: le quita el párrafo a un código que está solo en su renglón.
		add_filter( 'the_content', array( self::class, 'own_line' ), 10 );
		if ( did_action( 'init' ) ) {
			self::register_blocks();
		} else {
			add_action( 'init', array( self::class, 'register_blocks' ) );
		}
		add_action( 'enqueue_block_editor_assets', array( self::class, 'editor_state' ) );
		add_action( 'elementor/widgets/register', array( self::class, 'elementor' ) );
	}

	/**
	 * La ayuda: `search` (el buscador y los temas), `button` o `link`.
	 *
	 * @param array<string, mixed> $atts `style`, `label` (el título del buscador o el texto del botón), `topics` (1|0), `new_tab` (0|1).
	 */
	public static function help( array $atts ): string {
		$page = TrackerConfig::flag( 'hp' ) ? self::remote( 'page' ) : null;
		$base = self::base();
		$name = self::text( $page['title'] ?? null );
		if ( null === $base || '' === $name ) {
			return '';
		}
		$url   = $base . '/ayuda';
		$label = self::text( $atts['label'] ?? null );
		$label = '' !== $label ? $label : $name;
		$style = $atts['style'] ?? 'search';
		if ( in_array( $style, array( 'button', 'link' ), true ) ) {
			return self::link( 'igr-help', $url, $label, 'button' === $style, $atts );
		}
		$id  = wp_unique_id( 'igr-help-' );
		$new = self::on( $atts['new_tab'] ?? '0' );
		$out = '<div class="igr-help"><form class="igr-help-form" role="search" action="' . esc_url( $url ) . '" method="get"' . ( $new ? ' target="_blank"' : '' ) . ' style="margin:0">'
			. '<label for="' . esc_attr( $id ) . '" class="igr-help-label" style="display:block;margin:0 0 8px;font-weight:600">' . esc_html( $label ) . '</label>'
			. '<div class="igr-help-row" style="display:flex;flex-wrap:wrap;gap:8px">'
			// 16 px: con menos, el iPhone acerca la página al tocar el campo.
			. '<input id="' . esc_attr( $id ) . '" class="igr-help-input" type="search" name="q" maxlength="120" autocomplete="off" placeholder="' . esc_attr__( 'Escribe tu pregunta', 'imagina-growth' ) . '" style="flex:1 1 220px;min-width:0;min-height:44px;margin:0;padding:8px 12px;box-sizing:border-box;font-size:16px">'
			. '<button type="submit" class="igr-help-button button wp-element-button" style="min-height:44px;margin:0">' . esc_html__( 'Buscar', 'imagina-growth' ) . '</button>'
			. '</div></form>';
		if ( self::on( $atts['topics'] ?? '1' ) ) {
			$out .= self::topics( $url, is_array( $page['topics'] ?? null ) ? $page['topics'] : array(), $new );
		}
		return $out . '</div>';
	}

	/**
	 * El formulario de peticiones, quejas y reclamos: un botón (o un enlace) a su página, con el nombre que tiene en el país del negocio.
	 *
	 * @param array<string, mixed> $atts `style` (button|link), `label`, `new_tab` (0|1).
	 */
	public static function case_form( array $atts ): string {
		$form = TrackerConfig::flag( 'cf' ) ? self::remote( 'form' ) : null;
		$url  = self::case_url();
		$name = self::text( $form['name'] ?? null );
		if ( null === $url || '' === $name ) {
			return '';
		}
		$label  = self::text( $atts['label'] ?? null );
		$button = 'link' !== ( $atts['style'] ?? 'button' );
		return self::link( 'igr-pqr', $url, '' !== $label ? $label : $name, $button, $atts );
	}

	/**
	 * La dirección del formulario, o null si el sitio no está conectado. Con datos, los que ya se saben (`OrderHelp`).
	 *
	 * @param array<string, string> $query Datos.
	 */
	public static function case_url( array $query = array() ): ?string {
		$base = self::base();
		if ( null === $base ) {
			return null;
		}
		return $base . '/pqr' . ( array() === $query ? '' : '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * `{hub}/p/{clave}`, o null si el sitio no está conectado (o es una copia de prueba).
	 */
	private static function base(): ?string {
		$trk = TrackerConfig::get();
		$wu  = is_array( $trk ) ? (string) ( $trk['wu'] ?? '' ) : '';
		return str_ends_with( $wu, '/widgets.json' ) ? substr( $wu, 0, -strlen( '/widgets.json' ) ) : null;
	}

	/**
	 * Lo que dijo el hub (`help` de `/v1/s/config`). Solo se lee donde está el bloque: la opción no se carga sola en cada página.
	 *
	 * @param string $what `page` o `form`.
	 * @return array<string, mixed>
	 */
	private static function remote( string $what ): array {
		$stored = get_option( RemoteConfig::OPTION, array() );
		$data   = is_array( $stored ) ? ( $stored['help'][ $what ] ?? null ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Un texto corto en una línea, o vacío.
	 *
	 * @param mixed $value Valor.
	 */
	private static function text( mixed $value ): string {
		return is_string( $value ) ? mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', $value ) ), 0, 120 ) : '';
	}

	/**
	 * ¿Encendido? (un shortcode manda textos y un bloque, sí o no).
	 *
	 * @param mixed $value Valor.
	 */
	private static function on( mixed $value ): bool {
		return is_bool( $value ) ? $value : ! in_array( strtolower( trim( is_scalar( $value ) ? (string) $value : '' ) ), array( '', '0', 'false', 'no' ), true );
	}

	/**
	 * Le devuelve su párrafo a un enlace que va solo en su renglón (`[igr_pqr style="link"]`).
	 *
	 * @param mixed $content El contenido, antes de `do_shortcode`.
	 */
	public static function own_line( mixed $content ): mixed {
		if ( ! is_string( $content ) || ( ! str_contains( $content, '[igr_ayuda' ) && ! str_contains( $content, '[igr_pqr' ) ) ) {
			return $content;
		}
		return preg_replace( '/^[ \t]*(\[igr_(?:ayuda|pqr)\b[^\]\n]*\bstyle=["\']?link\b[^\]\n]*\])[ \t]*$/m', '<p class="igr-help-line">$1</p>', $content ) ?? $content;
	}

	/**
	 * Lo que pinta un bloque: un enlace va en su párrafo. Un tema de bloques solo acomoda en la columna lo que ocupa un renglón; un enlace suelto
	 * queda pegado al borde de la pantalla.
	 *
	 * @param string $html Lo que pinta el código.
	 */
	private static function line( string $html ): string {
		return str_starts_with( $html, '<a ' ) ? '<p class="igr-help-line">' . $html . '</p>' : $html;
	}

	/**
	 * Un botón (en su propio renglón, con un `<span>` que también sirve dentro de un párrafo) o un enlace, que puede ir en medio de un texto.
	 *
	 * @param string               $css    Clase.
	 * @param string               $url    Dirección.
	 * @param string               $label  Texto.
	 * @param bool                 $button Como botón.
	 * @param array<string, mixed> $atts   `new_tab`.
	 */
	private static function link( string $css, string $url, string $label, bool $button, array $atts ): string {
		$link = sprintf(
			'<a class="%1$s%2$s" href="%3$s"%4$s>%5$s</a>',
			esc_attr( $css ),
			$button ? ' ' . esc_attr( $css ) . '-button button wp-element-button" style="' . self::BUTTON : '',
			esc_url( $url ),
			self::on( $atts['new_tab'] ?? '0' ) ? ' target="_blank" rel="noopener"' : '',
			esc_html( $label )
		);
		return $button ? '<span class="igr-help-line" style="display:block">' . $link . '</span>' : $link;
	}

	/**
	 * Los temas, como enlaces.
	 *
	 * @param string       $url    La página de ayuda.
	 * @param list<mixed>  $topics `[{key, name}]`.
	 * @param bool         $new    En otra pestaña.
	 */
	private static function topics( string $url, array $topics, bool $new ): string {
		$links = array();
		// El relleno deja cada tema fácil de tocar con el dedo.
		$target = ' style="display:inline-block;padding:7px 0"' . ( $new ? ' target="_blank" rel="noopener"' : '' );
		foreach ( $topics as $topic ) {
			$key  = is_array( $topic ) && is_string( $topic['key'] ?? null ) ? $topic['key'] : '';
			$name = is_array( $topic ) ? self::text( $topic['name'] ?? null ) : '';
			if ( '' !== $name && 1 === preg_match( '/^[a-z0-9-]{1,80}$/', $key ) ) {
				$links[] = '<li><a href="' . esc_url( $url . '/tema/' . $key ) . '"' . $target . '>' . esc_html( $name ) . '</a></li>';
			}
		}
		$links[] = '<li><a href="' . esc_url( $url ) . '"' . $target . '>' . esc_html__( 'Ver toda la ayuda', 'imagina-growth' ) . '</a></li>';
		return '<ul class="igr-help-topics" style="display:flex;flex-wrap:wrap;gap:0 20px;margin:8px 0 0;padding:0;list-style:none">' . implode( '', $links ) . '</ul>';
	}

	/**
	 * Bloques dinámicos «Ayuda del negocio» y «Peticiones, quejas y reclamos».
	 */
	public static function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			'igr-blocks-help',
			plugins_url( 'assets/igr-blocks-help.js', IGR_PLUGIN_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			IGR_VERSION,
			true
		);
		wp_set_script_translations( 'igr-blocks-help', 'imagina-growth', dirname( IGR_PLUGIN_FILE ) . '/languages' );
		$text   = array(
			'type'    => 'string',
			'default' => '',
		);
		$blocks = array(
			'imagina-growth/help'      => array(
				'attributes' => array(
					'style'   => array(
						'type'    => 'string',
						'default' => 'search',
					),
					'label'   => $text,
					'topics'  => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'new_tab' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'render'     => static fn( mixed $attrs ): string => self::line( self::help( is_array( $attrs ) ? $attrs : array() ) ),
			),
			'imagina-growth/case-form' => array(
				'attributes' => array(
					'style'   => array(
						'type'    => 'string',
						'default' => 'button',
					),
					'label'   => $text,
					'new_tab' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
				'render'     => static fn( mixed $attrs ): string => self::line( self::case_form( is_array( $attrs ) ? $attrs : array() ) ),
			),
		);
		foreach ( $blocks as $name => $block ) {
			if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
				continue;
			}
			register_block_type(
				$name,
				array(
					'api_version'     => 3,
					'editor_script'   => 'igr-blocks-help',
					'attributes'      => $block['attributes'],
					'render_callback' => $block['render'],
					'supports'        => array( 'html' => false ),
				)
			);
		}
	}

	/**
	 * Solo en el editor: si ya están encendidos en el panel, para decir ahí mismo por qué el bloque todavía no se ve en la tienda.
	 */
	public static function editor_state(): void {
		$state = array(
			'help' => TrackerConfig::flag( 'hp' ),
			'form' => TrackerConfig::flag( 'cf' ),
		);
		wp_add_inline_script( 'igr-blocks-help', 'window.igrHelpBlocks=' . wp_json_encode( $state ) . ';', 'before' );
	}

	/**
	 * Widgets de Elementor (solo con Elementor activo; no hace falta la versión Pro).
	 *
	 * @param mixed $manager \Elementor\Widgets_Manager.
	 */
	public static function elementor( mixed $manager ): void {
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'register' ) || ! class_exists( '\Elementor\Widget_Base' ) ) {
			return;
		}
		$manager->register( new HelpWidget() );
		$manager->register( new CaseFormWidget() );
	}

	/**
	 * Limpia la caché de las páginas donde están, cuando algo de eso cambia en el hub: sin esto, una página guardada seguiría días sin el bloque o
	 * con un enlace que ya no abre nada. Solo desde la tarea que lee la configuración (`RemoteConfig::refresh`), nunca en una visita.
	 */
	public static function purge_pages(): void {
		global $wpdb;
		$types = array_values( array_diff( get_post_types( array( 'public' => true ) ), array( 'attachment' ) ) );
		if ( array() === $types ) {
			return;
		}
		$in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		$any  = static fn( string $column, array $marks ): string => '(' . implode( ' OR ', array_fill( 0, count( $marks ), $column . ' LIKE %s' ) ) . ')';
		$like = static fn( array $marks ): array => array_map( static fn( string $mark ): string => '%' . $wpdb->esc_like( $mark ) . '%', $marks );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- Aquí solo se arman listas de %s: los valores van en prepare().
		$ids = array_merge(
			$wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$in}) AND post_status = 'publish' AND " . $any( 'post_content', self::MARKS ) . ' LIMIT %d', array_merge( $types, $like( self::MARKS ), array( self::MAX_PAGES ) ) ) ),
			// Sin Elementor no hay ninguna `_elementor_data`: el índice de `meta_key` responde enseguida.
			$wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_elementor_data' AND p.post_status = 'publish' AND " . $any( 'm.meta_value', self::ELEMENTOR_MARKS ) . ' LIMIT %d', array_merge( $like( self::ELEMENTOR_MARKS ), array( self::MAX_PAGES ) ) ) )
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders
		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			PageCache::purge_post( $id );
		}
	}
}
