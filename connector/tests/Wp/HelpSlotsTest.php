<?php
/**
 * La página de ayuda y el formulario de peticiones, quejas y reclamos en el sitio (0.1.32, hub 0.91.0, connector/CLAUDE.md §10).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\Elementor\CaseFormWidget;
use ImaginaGrowth\Connector\Onsite\Elementor\HelpWidget;
use ImaginaGrowth\Connector\Onsite\HelpSlots;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

require_once dirname( __DIR__ ) . '/fixtures/elementor.php';

/**
 * HTML fijo (cacheable), sin JavaScript, sin llamadas al hub al pintar, y nada si el negocio no lo tiene encendido.
 */
final class HelpSlotsTest extends WpTestCase {

	private const PAGE = array(
		'title'  => 'Ayuda de Velas del Sur',
		'topics' => array(
			array(
				'key'  => 'envios',
				'name' => 'Envíos',
			),
			array(
				'key'  => 'cambios',
				'name' => 'Cambios & devoluciones',
			),
		),
	);

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		HelpSlots::register();
		HelpSlots::register_blocks();
	}

	public function tear_down(): void {
		remove_all_actions( 'igr_purge_post' );
		parent::tear_down();
	}

	/**
	 * Lo que dice `/v1/s/config` de la ayuda y del formulario.
	 *
	 * @param array<string, mixed>|null $help `help`, o null: un hub anterior a la 0.91.0 no lo manda.
	 */
	private function hub( ?array $help ): void {
		update_option( RemoteConfig::OPTION, null === $help ? array( 'onsite' => array( 'loyalty' => true ) ) : array( 'help' => $help ), false );
		RemoteConfig::reset();
		TrackerConfig::rebuild();
	}

	/**
	 * La dirección pública del negocio en el hub.
	 */
	private function base(): string {
		$trk = TrackerConfig::get();
		$this->assertIsArray( $trk );
		return substr( (string) $trk['wu'], 0, -strlen( '/widgets.json' ) );
	}

	/**
	 * Un bloque como lo guarda el editor.
	 *
	 * @param string               $name  Nombre.
	 * @param array<string, mixed> $attrs Atributos.
	 */
	private function block( string $name, array $attrs = array() ): string {
		return render_block(
			array(
				'blockName'    => $name,
				'attrs'        => $attrs,
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	public function test_apagado_o_con_un_hub_anterior_no_pinta_nada(): void {
		foreach ( array(
			null,
			array(
				'page' => null,
				'form' => null,
			),
			array( 'page' => 'x' ),
			array( 'page' => array( 'title' => '' ) ),
		) as $help ) {
			$this->hub( $help );
			$this->assertSame( '', do_shortcode( '[igr_ayuda]' ) );
			$this->assertSame( '', do_shortcode( '[igr_pqr]' ) );
			$this->assertSame( '', $this->block( 'imagina-growth/help' ) );
			$this->assertSame( '', $this->block( 'imagina-growth/case-form' ) );
		}
	}

	public function test_la_ayuda_pinta_su_buscador_y_los_temas_sin_javascript(): void {
		$this->hub( array( 'page' => self::PAGE ) );
		$html = do_shortcode( '[igr_ayuda]' );
		$url  = $this->base() . '/ayuda';

		// Un formulario de los de siempre: funciona sin JavaScript y lo que se escribe llega como `q`.
		$this->assertStringContainsString( 'action="' . esc_url( $url ) . '" method="get"', $html );
		$this->assertStringContainsString( 'role="search"', $html );
		$this->assertSame( 1, preg_match( '/<label for="([^"]+)"[^>]*>Ayuda de Velas del Sur<\/label>/', $html, $m ) );
		$this->assertStringContainsString( 'id="' . $m[1] . '"', $html );
		$this->assertStringContainsString( 'type="search" name="q"', $html );
		$this->assertStringContainsString( '>Buscar</button>', $html );
		$this->assertMatchesRegularExpression( '#<a href="' . preg_quote( esc_url( $url . '/tema/envios' ), '#' ) . '"[^>]*>Envíos</a>#', $html );
		$this->assertStringContainsString( '>Cambios &amp; devoluciones</a>', $html );
		$this->assertMatchesRegularExpression( '#<a href="' . preg_quote( esc_url( $url ), '#' ) . '"[^>]*>Ver toda la ayuda</a>#', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertSame( array(), $this->http, 'pintar no llama al hub' );

		// Dos en la misma página no comparten el campo.
		$this->assertStringNotContainsString( 'id="' . $m[1] . '"', do_shortcode( '[igr_ayuda]' ) );
	}

	public function test_se_puede_poner_como_boton_o_enlace_con_otro_texto_y_sin_temas(): void {
		$this->hub( array( 'page' => self::PAGE ) );
		$url = esc_url( $this->base() . '/ayuda' );

		$button = do_shortcode( '[igr_ayuda style="button" label="¿Dudas con tu compra?"]' );
		$this->assertStringContainsString( 'href="' . $url . '"', $button );
		$this->assertStringContainsString( 'wp-element-button', $button );
		$this->assertStringContainsString( '>¿Dudas con tu compra?</a>', $button );
		$this->assertStringNotContainsString( '<form', $button );
		$this->assertStringNotContainsString( 'target=', $button, 'se abre ahí mismo: el botón de atrás devuelve a la tienda' );

		$link = do_shortcode( '[igr_ayuda style="link" new_tab="1"]' );
		$this->assertStringContainsString( '>Ayuda de Velas del Sur</a>', $link );
		$this->assertStringContainsString( 'target="_blank" rel="noopener"', $link );
		$this->assertStringNotContainsString( 'wp-element-button', $link );

		$plain = do_shortcode( '[igr_ayuda topics="0" label="Busca aquí"]' );
		$this->assertStringContainsString( '>Busca aquí</label>', $plain );
		$this->assertStringNotContainsString( '/tema/', $plain );
	}

	/**
	 * Un tema de bloques acomoda en la columna solo lo que ocupa un renglón: un enlace suelto queda pegado al borde de la pantalla.
	 */
	public function test_lo_que_va_solo_ocupa_su_renglon_y_un_enlace_dentro_de_un_texto_no(): void {
		$this->hub(
			array(
				'page' => self::PAGE,
				'form' => array( 'name' => 'Quejas' ),
			)
		);
		foreach ( array( do_shortcode( '[igr_pqr]' ), do_shortcode( '[igr_ayuda style="button"]' ), $this->block( 'imagina-growth/case-form' ) ) as $button ) {
			$this->assertStringStartsWith( '<span class="igr-help-line" style="display:block"><a ', $button, 'un <span> también sirve dentro de un párrafo' );
		}
		$this->assertStringStartsWith( '<p class="igr-help-line"><a ', $this->block( 'imagina-growth/case-form', array( 'style' => 'link' ) ) );
		$this->assertStringStartsWith( '<p class="igr-help-line"><a ', $this->block( 'imagina-growth/help', array( 'style' => 'link' ) ) );

		$text = apply_filters( 'the_content', 'Si algo salió mal, usa [igr_pqr style="link" label="este formulario"] o llámanos.' );
		$this->assertMatchesRegularExpression( '#<p>Si algo salió mal, usa <a class="igr-pqr"[^>]*>este formulario</a> o llámanos\.</p>#', $text );
		$alone = apply_filters( 'the_content', "Un renglón.\n\n[igr_ayuda style=\"link\"]\n\nOtro." );
		$this->assertMatchesRegularExpression( '#<p class="igr-help-line"><a class="igr-help"[^>]*>Ayuda de Velas del Sur</a></p>#', $alone );
		$block = apply_filters( 'the_content', "<!-- wp:shortcode -->\n[igr_pqr style=\"link\"]\n<!-- /wp:shortcode -->" );
		$this->assertMatchesRegularExpression( '#<p class="igr-help-line"><a class="igr-pqr"[^>]*>Quejas</a></p>#', $block );
	}

	public function test_el_formulario_sale_con_el_nombre_que_tiene_en_ese_pais(): void {
		$this->hub( array( 'form' => array( 'name' => 'Peticiones, quejas y reclamos' ) ) );
		$html = do_shortcode( '[igr_pqr]' );
		$this->assertStringContainsString( 'href="' . esc_url( $this->base() . '/pqr' ) . '"', $html );
		$this->assertStringContainsString( '>Peticiones, quejas y reclamos</a>', $html );
		$this->assertStringContainsString( 'wp-element-button', $html );
		$this->assertStringContainsString( '>Radicar un reclamo</a>', do_shortcode( '[igr_pqr label="Radicar un reclamo" style="link"]' ) );
		$this->assertSame( '', do_shortcode( '[igr_ayuda]' ), 'cada uno se enciende por aparte' );
	}

	public function test_sale_igual_para_todos_los_visitantes_y_sin_el_tracker(): void {
		$this->hub( array( 'page' => self::PAGE ) );
		$clean = static fn( string $html ): string => (string) preg_replace( '/igr-help-\d+/', 'igr-help-n', $html );
		$guest = $clean( do_shortcode( '[igr_ayuda]' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( $guest, $clean( do_shortcode( '[igr_ayuda]' ) ) );
		// No depende del tracker: es un enlace.
		\ImaginaGrowth\Connector\Settings::save( array( 'tracker' => false ) );
		$this->assertSame( $guest, $clean( do_shortcode( '[igr_ayuda]' ) ) );
	}

	public function test_los_bloques_y_los_widgets_de_elementor_pintan_lo_mismo_que_el_shortcode(): void {
		$this->hub(
			array(
				'page' => self::PAGE,
				'form' => array( 'name' => 'Quejas y sugerencias' ),
			)
		);
		$clean = static fn( string $html ): string => (string) preg_replace( '/igr-help-\d+/', 'igr-help-n', $html );
		$this->assertSame( $clean( do_shortcode( '[igr_ayuda]' ) ), $clean( $this->block( 'imagina-growth/help' ) ) );
		$this->assertSame( $clean( do_shortcode( '[igr_ayuda topics="0"]' ) ), $clean( $this->block( 'imagina-growth/help', array( 'topics' => false ) ) ) );
		$this->assertSame( do_shortcode( '[igr_pqr label="Cuéntanos"]' ), $this->block( 'imagina-growth/case-form', array( 'label' => 'Cuéntanos' ) ) );

		$button = array(
			'style' => 'button',
			'label' => 'Ayuda',
		);
		$this->assertSame( do_shortcode( '[igr_ayuda style="button" label="Ayuda"]' ), ( new HelpWidget() )->html( $button ) );
		$this->assertSame( do_shortcode( '[igr_pqr]' ), ( new CaseFormWidget() )->html( array( 'label' => '' ) ) );
		$manager = new class() {
			/**
			 * Widgets registrados.
			 *
			 * @var list<object>
			 */
			public array $widgets = array();

			/**
			 * Registra un widget.
			 *
			 * @param object $widget Widget.
			 */
			public function register( object $widget ): void {
				$this->widgets[] = $widget;
			}
		};
		HelpSlots::elementor( $manager );
		$this->assertSame( array( 'igr_help', 'igr_case_form' ), array_map( static fn( object $w ): string => $w->get_name(), $manager->widgets ) );
	}

	public function test_lo_que_manda_el_hub_se_escapa_y_lo_raro_no_pasa(): void {
		$this->hub(
			array(
				'page' => array(
					'title'  => '<script>alert(1)</script>',
					'topics' => array(
						array(
							'key'  => '../../otra',
							'name' => 'Fuera',
						),
						array(
							'key'  => 'pagos',
							'name' => '"><img src=x onerror=alert(1)>',
						),
						'nada',
					),
				),
				'form' => array( 'name' => '<b>PQR</b>' ),
			)
		);
		$html = do_shortcode( '[igr_ayuda]' ) . do_shortcode( '[igr_pqr]' ) . do_shortcode( '[igr_ayuda label="<i onmouseover=x>"]' );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'otra', $html );
		$this->assertStringContainsString( '/tema/pagos', $html );
	}

	public function test_sin_conexion_o_en_una_copia_de_prueba_no_pinta_nada(): void {
		$this->hub(
			array(
				'page' => self::PAGE,
				'form' => array( 'name' => 'PQR' ),
			)
		);
		Connection::mark_copy();
		$this->assertSame( '', do_shortcode( '[igr_ayuda][igr_pqr]' ) );
		Connection::clear_copy();
		$this->assertNotSame( '', do_shortcode( '[igr_ayuda][igr_pqr]' ) );
		Connection::forget();
		TrackerConfig::rebuild();
		$this->assertSame( '', do_shortcode( '[igr_ayuda][igr_pqr]' ) );
	}

	public function test_cuando_cambia_en_el_hub_se_limpia_la_cache_solo_de_las_paginas_que_lo_tienen(): void {
		$make   = fn( string $content, string $status = 'publish' ): int => (int) self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_content' => $content,
			)
		);
		$block  = $make( '<!-- wp:imagina-growth/help {"style":"search"} /-->' );
		$short  = $make( 'Escríbenos. [igr_pqr label="Radicar"]' );
		$widget = $make( 'Hecha con un constructor' );
		update_post_meta( $widget, '_elementor_data', '[{"elType":"widget","widgetType":"igr_help","settings":[]}]' );
		$make( 'Nada que ver con la ayuda' );
		$make( '[igr_ayuda]', 'draft' );
		$purged = array();
		add_action(
			'igr_purge_post',
			static function ( int $id ) use ( &$purged ): void {
				$purged[] = $id;
			}
		);
		$config          = array(
			'help' => array(
				'page' => self::PAGE,
				'form' => null,
			),
		);
		$this->responder = static function () use ( &$config ): array {
			return array(
				'status' => 200,
				'body'   => (string) wp_json_encode( $config ),
			);
		};

		$this->assertTrue( RemoteConfig::refresh() );
		sort( $purged );
		$this->assertSame( array( $block, $short, $widget ), $purged );

		// Sin cambios no se limpia nada, ni cuando cambia otra cosa.
		$purged           = array();
		$config['onsite'] = array( 'loyalty' => true );
		RemoteConfig::refresh();
		$this->assertSame( array(), $purged );

		// Al apagarla, la página guardada no se queda con un enlace que ya no abre nada.
		$config['help']['page'] = null;
		RemoteConfig::refresh();
		$this->assertCount( 3, $purged );
	}
}
