<?php
/**
 * «Avísame» por opción y «Avísame» y «Gana N puntos» en una ficha hecha con Elementor (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Onsite\Elementor\Registrar;
use ImaginaGrowth\Connector\Onsite\Store;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * El mismo HTML para todos los visitantes: lo que depende de la opción elegida lo decide el navegador.
 */
final class ProductSlots078Test extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->modules( array( 'loyalty' => true ) );
	}

	public function tear_down(): void {
		unset( $GLOBALS['product'] );
		parent::tear_down();
	}

	/**
	 * Módulos activos en el hub.
	 *
	 * @param array<string, bool> $onsite Módulos.
	 */
	private function modules( array $onsite ): void {
		update_option( RemoteConfig::OPTION, array( 'onsite' => $onsite ) );
		TrackerConfig::rebuild();
	}

	/**
	 * Los contextos de los slots de un tipo, con si los puso el plugin solo.
	 *
	 * @param string $html HTML.
	 * @param string $slot Tipo.
	 * @return list<array{ctx: array<string, mixed>, auto: bool, height: bool}>
	 */
	private function slots( string $html, string $slot ): array {
		$out = array();
		preg_match_all( '/<div [^>]*data-igr-slot="' . $slot . '"[^>]*>/', $html, $m );
		foreach ( $m[0] as $tag ) {
			preg_match( '/data-igr-ctx="([^"]*)"/', $tag, $ctx );
			$out[] = array(
				'ctx'    => (array) json_decode( html_entity_decode( $ctx[1], ENT_QUOTES ), true ),
				'auto'   => str_contains( $tag, 'data-igr-auto="1"' ),
				'height' => str_contains( $tag, 'min-height' ),
			);
		}
		return $out;
	}

	private function hook( \WC_Product $p, string $method ): string {
		$GLOBALS['product'] = $p; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Como en la plantilla de WooCommerce.
		ob_start();
		Store::$method();
		return (string) ob_get_clean();
	}

	public function test_un_producto_con_opciones_lleva_el_aviso_para_la_que_este_agotada(): void {
		[ $some ] = $this->variable_product(
			array(
				'1 sitio'  => array( 'stock' => 5 ),
				'3 sitios' => array( 'stock' => 0 ),
			)
		);
		$slots    = $this->slots( $this->hook( $some, 'product_watch' ), 'bis' );
		$this->assertCount( 1, $slots );
		$this->assertSame(
			array(
				'productId' => (string) $some->get_id(),
				'kind'      => 'back_in_stock',
				'options'   => 'wait',
			),
			$slots[0]['ctx']
		);
		$this->assertFalse( $slots[0]['height'], 'no reserva espacio: solo se ve al elegir una agotada' );

		[ $none ] = $this->variable_product( array( '1 sitio' => array( 'stock' => 0 ) ) );
		$slots    = $this->slots( $this->hook( $none, 'product_watch' ), 'bis' );
		$this->assertSame( 'any', $slots[0]['ctx']['options'] );
		$this->assertTrue( $slots[0]['height'] );

		// Con «si baja de precio» encendido van los dos.
		Settings::save( array( 'price_drop' => true ) );
		$this->modules( array() );
		$this->assertSame( array( 'back_in_stock', 'price_drop' ), array_column( array_column( $this->slots( $this->hook( $some, 'product_watch' ), 'bis' ), 'ctx' ), 'kind' ) );
	}

	public function test_los_codigos_cortos_pintan_lo_mismo_y_lo_automatico_va_marcado(): void {
		$sold = $this->product( '89900', array( 'stock' => 0 ) );
		$this->go_to( (string) get_permalink( $sold->get_id() ) );
		$own  = $this->slots( do_shortcode( '[igr_avisame]' ), 'bis' );
		$auto = $this->slots( $this->hook( $sold, 'product_watch' ), 'bis' );
		$this->assertSame( $auto[0]['ctx'], $own[0]['ctx'] );
		$this->assertSame( array( false, true ), array( $own[0]['auto'], $auto[0]['auto'] ), 'el navegador recoge el automático si está el del negocio' );

		$points = $this->slots( do_shortcode( '[igr_puntos]' ), 'points' );
		$this->assertSame(
			array(
				'productId' => (string) $sold->get_id(),
				'price'     => '89900.00',
			),
			$points[0]['ctx']
		);
		$this->assertTrue( $this->slots( $this->hook( $sold, 'product_points' ), 'points' )[0]['auto'] );
		$this->modules( array( 'reco_product' => true ) );
		$this->assertTrue( $this->slots( $this->hook( $sold, 'product_reco' ), 'reco' )[0]['auto'] );
		$this->assertFalse( $this->slots( do_shortcode( '[igr_reco type="bought_together" bundle="1"]' ), 'reco' )[0]['auto'] );

		// Con stock: nada, o «si baja de precio» si el negocio lo pide.
		$stock = $this->product( '120000' );
		unset( $GLOBALS['product'] );
		$id = $stock->get_id();
		$this->assertSame( '', do_shortcode( "[igr_avisame product_id=\"{$id}\"]" ) );
		$this->assertSame( 'price_drop', $this->slots( do_shortcode( "[igr_avisame product_id=\"{$id}\" price_drop=\"1\"]" ), 'bis' )[0]['ctx']['kind'] );
		$this->assertSame( '', do_shortcode( '[igr_avisame product_id="999999"]' ) );

		// No depende de la casilla de los automáticos, sí de que los avisos estén activos en el hub.
		Settings::save( array( 'bis' => false ) );
		$this->modules( array() );
		$this->assertSame( '', $this->hook( $sold, 'product_watch' ) );
		$this->assertNotSame( '', do_shortcode( '[igr_avisame]' ) );
		$this->modules( array( 'product_watch' => false ) );
		$this->assertSame( '', do_shortcode( '[igr_avisame]' ) );
	}

	public function test_los_widgets_de_elementor_pintan_lo_mismo_que_los_codigos_cortos(): void {
		$manager = new class() {
			/**
			 * Widgets registrados.
			 *
			 * @var array<string, object>
			 */
			public array $widgets = array();

			/**
			 * Registra un widget.
			 *
			 * @param object $widget Widget.
			 */
			public function register( object $widget ): void {
				$this->widgets[ $widget->get_name() ] = $widget;
			}
		};
		if ( ! class_exists( '\Elementor\Widget_Base' ) ) {
			Registrar::widgets( $manager );
			$this->assertSame( array(), $manager->widgets, 'sin Elementor no se carga ninguno' );
			require_once dirname( __DIR__ ) . '/fixtures/elementor.php';
		}
		Registrar::widgets( $manager );

		$sold = $this->product( '89900', array( 'stock' => 0 ) );
		$this->go_to( (string) get_permalink( $sold->get_id() ) );
		$this->assertSame( do_shortcode( '[igr_avisame]' ), $manager->widgets['igr_avisame']->html() );
		$this->assertSame( do_shortcode( '[igr_puntos]' ), $manager->widgets['igr_puntos']->html() );
		$stock = $this->product( '45000' );
		$this->go_to( (string) get_permalink( $stock->get_id() ) );
		$reco = $manager->widgets['igr_reco']->html(
			array(
				'type'   => 'bought_together',
				'bundle' => '1',
			)
		);
		$this->assertArrayHasKey( 'main', $this->slots( $reco, 'reco' )[0]['ctx'], '«Llévalos juntos» también en Elementor' );
	}
}
