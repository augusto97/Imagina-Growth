<?php
/**
 * «Tengo un problema con este pedido» en Mi cuenta → Pedidos (0.1.32, hub 0.91.0, api-connector.md §7.3).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\OrderHelp;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\PageToken;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Apagado de fábrica, solo en los pedidos de quien tiene la sesión abierta y con una firma que el hub comprueba.
 */
final class OrderHelpTest extends WpTestCase {

	/**
	 * El cliente con la sesión abierta.
	 *
	 * @var int
	 */
	private int $customer = 0;

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		OrderHelp::register();
		$this->customer = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $this->customer );
	}

	public function tear_down(): void {
		remove_filter( 'woocommerce_my_account_my_orders_actions', array( OrderHelp::class, 'actions' ), 50 );
		remove_action( 'woocommerce_order_details_after_order_table', array( OrderHelp::class, 'after_details' ), 20 );
		remove_all_filters( 'woocommerce_order_number' );
		unset( $_GET['tab'] );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Prende o apaga el botón en el plugin y el formulario en el hub.
	 *
	 * @param bool $local Casilla de «En el sitio».
	 * @param bool $form  El formulario de casos en el hub.
	 */
	private function turn( bool $local, bool $form = true ): void {
		update_option( RemoteConfig::OPTION, array( 'help' => array( 'form' => $form ? array( 'name' => 'Peticiones, quejas y reclamos' ) : null ) ), false );
		RemoteConfig::reset();
		Settings::save( array( 'order_help' => $local ) );
	}

	/**
	 * El botón de un pedido, o null.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<string, string>|null
	 */
	private function button( \WC_Order $order ): ?array {
		return wc_get_account_orders_actions( $order )[ OrderHelp::ACTION ] ?? null;
	}

	/**
	 * Los datos de su enlace.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<string, string>
	 */
	private function query( \WC_Order $order ): array {
		$button = $this->button( $order );
		$this->assertIsArray( $button );
		parse_str( (string) wp_parse_url( $button['url'], PHP_URL_QUERY ), $query );
		return array_map( 'strval', $query );
	}

	public function test_viene_apagado_y_necesita_el_formulario_del_hub(): void {
		$order = $this->order( array( 'customer' => $this->customer ) );
		$this->assertFalse( Settings::get( 'order_help' ) );
		update_option( RemoteConfig::OPTION, array( 'help' => array( 'form' => array( 'name' => 'PQR' ) ) ), false );
		TrackerConfig::rebuild();
		$this->assertNull( $this->button( $order ), 'apagado de fábrica' );
		$this->turn( true, false );
		$this->assertNull( $this->button( $order ), 'el formulario está apagado: el botón no abriría nada' );
		$this->turn( true );
		$this->assertNotNull( $this->button( $order ) );
	}

	public function test_lleva_al_formulario_con_el_numero_y_una_firma_que_dice_de_quien_es(): void {
		$this->turn( true );
		$order = $this->order( array( 'customer' => $this->customer ) );
		add_filter( 'woocommerce_order_number', static fn( string $number ): string => 'VS-' . $number );
		$button = $this->button( $order );
		$this->assertSame( 'Tengo un problema', $button['name'] );
		$this->assertStringStartsWith( str_replace( '/widgets.json', '/pqr?', (string) TrackerConfig::get()['wu'] ), $button['url'] );

		$query = $this->query( $order );
		$this->assertSame( array( 'tipo', 'pedido', 'firma' ), array_keys( $query ) );
		$this->assertSame( 'claim', $query['tipo'] );
		$this->assertSame( 'VS-' . $order->get_id(), $query['pedido'], 'el número que conoce el cliente' );
		$payload = PageToken::verify( $query['firma'], array( self::SECRET ), self::SITE_ID );
		$this->assertIsArray( $payload );
		$this->assertEqualsWithDelta( time() + DAY_IN_SECONDS, $payload['exp'], 5 );
		unset( $payload['exp'] );
		$this->assertSame(
			array(
				'typ'          => 'order_help',
				'site'         => self::SITE_ID,
				'order_ref'    => (string) $order->get_id(),
				'customer_ref' => 'wc:' . $this->customer,
			),
			$payload
		);
		// No sirve para nada más: ni para ver los puntos de esa persona ni como la compra de la página de gracias.
		foreach ( array( PageToken::TYP_USER, PageToken::TYP_ORDER, PageToken::TYP_CART ) as $typ ) {
			$this->assertNull( PageToken::verify( $query['firma'], array( self::SECRET ), self::SITE_ID, null, $typ ) );
		}
		$this->assertStringNotContainsString( 'ana@example.com', rawurldecode( $button['url'] ) );
		$this->assertSame( array(), $this->http, 'pintar el botón no llama al hub' );
	}

	public function test_solo_sale_en_los_pedidos_de_quien_tiene_la_sesion(): void {
		$this->turn( true );
		$this->assertNull( $this->button( $this->order() ), 'un pedido de invitado no tiene de quién ser' );
		$this->assertNull( $this->button( $this->order( array( 'customer' => self::factory()->user->create() ) ) ), 'el pedido de otra persona' );
		$mine = $this->order( array( 'customer' => $this->customer ) );
		wp_set_current_user( 0 );
		$this->assertNull( $this->button( $mine ), 'sin sesión (el enlace de seguimiento de un pedido)' );
	}

	public function test_no_sale_en_la_pagina_de_gracias(): void {
		$this->turn( true );
		$order = $this->order( array( 'customer' => $this->customer ) );
		global $wp;
		$before         = $wp->query_vars;
		$wp->query_vars = array( 'order-received' => (string) $order->get_id() );
		$found          = $this->button( $order );
		$wp->query_vars = $before;
		$this->assertNull( $found, 'acaba de comprar: todavía no hay problema que contar' );
	}

	public function test_se_ve_en_la_lista_y_en_el_pedido_y_dice_de_cual_habla(): void {
		$this->turn( true );
		$order = $this->order( array( 'customer' => $this->customer ) );
		ob_start();
		wc_get_template(
			'myaccount/orders.php',
			array(
				'current_page'    => 1,
				'customer_orders' => (object) array(
					'orders'        => array( $order ),
					'total'         => 1,
					'max_num_pages' => 1,
				),
				'has_orders'      => true,
				'wp_button_class' => '',
			)
		);
		$list = (string) ob_get_clean();
		$this->assertStringContainsString( OrderHelp::ACTION, $list );
		$this->assertStringContainsString( 'aria-label="Tengo un problema con el pedido ' . $order->get_order_number() . '"', $list );
		$this->assertMatchesRegularExpression( '#>\s*Tengo un problema\s*</a>#', $list, 'en la lista, corto: el renglón ya dice cuál es' );

		$detail = $this->detail( $order, 'view-order' );
		$this->assertMatchesRegularExpression( '#<p class="igr-order-help"[^>]*><a href="[^"]+/pqr\?tipo=claim&\#038;pedido=' . $order->get_order_number() . '&\#038;firma=[^"]+" class="button wp-element-button" style="display:inline-block[^"]*">Tengo un problema con este pedido</a></p>#', $detail );
		$this->assertSame( 1, substr_count( $detail, '/pqr?' ), 'una sola vez: entre las acciones se partiría en dos renglones' );
		$this->assertStringNotContainsString( '/pqr?', $this->detail( $order, 'order-received' ), 'en la página de gracias, no' );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertStringNotContainsString( '/pqr?', $this->detail( $order, 'view-order' ), 'el pedido de otra persona' );
	}

	/**
	 * El detalle de un pedido, como lo pinta WooCommerce en esa página de la cuenta.
	 *
	 * @param \WC_Order $order    Pedido.
	 * @param string    $endpoint `view-order` u `order-received`.
	 */
	private function detail( \WC_Order $order, string $endpoint ): string {
		global $wp;
		$before         = $wp->query_vars;
		$wp->query_vars = array( $endpoint => (string) $order->get_id() );
		ob_start();
		wc_get_template(
			'order/order-details.php',
			array(
				'order_id'       => $order->get_id(),
				'show_downloads' => false,
			)
		);
		$wp->query_vars = $before;
		return (string) ob_get_clean();
	}

	public function test_se_enciende_en_la_pestana_en_el_sitio_y_dice_que_falta(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'onsite';
		$page        = static function (): string {
			ob_start();
			AdminPage::render();
			return (string) ob_get_clean();
		};
		$this->turn( false, false );
		$this->assertStringContainsString( 'name="igr_order_help" value="1">', $page() );
		$this->turn( true, false );
		$html = $page();
		$this->assertStringContainsString( 'name="igr_order_help" value="1" checked>', $html );
		$this->assertStringContainsString( 'Se verá cuando enciendas el formulario', $html );
		$this->assertStringContainsString( '[igr_ayuda]', $html );
		$this->assertStringContainsString( '[igr_pqr]', $html );
		$this->turn( true );
		$this->assertStringNotContainsString( 'Se verá cuando enciendas el formulario', $page() );
	}
}
