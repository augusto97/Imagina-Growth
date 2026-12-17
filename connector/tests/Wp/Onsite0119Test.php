<?php
/**
 * Plugin 0.1.19 (hub 0.56.0): preguntas en la ficha, canje de puntos en el checkout, código de afiliado y GTIN.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Catalog\CatalogCollector;
use ImaginaGrowth\Connector\Catalog\ProductPayload;
use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Onsite\AffiliateCode;
use ImaginaGrowth\Connector\Onsite\PointsCoupon;
use ImaginaGrowth\Connector\Onsite\ProductQa;
use ImaginaGrowth\Connector\Onsite\Shortcodes;
use ImaginaGrowth\Connector\Onsite\Wallet;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * `product.qa.set` y la pestaña, `?wc-ajax=igr_points_apply`, `igr-aff.js` y `gtin` en el catálogo (eventos v15).
 */
final class Onsite0119Test extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->connect();
		Shortcodes::register();
	}

	public function tear_down(): void {
		delete_option( Settings::OPTION );
		wp_set_current_user( 0 );
		unset( $GLOBALS['product'] );
		parent::tear_down();
	}

	/**
	 * Módulos que el hub enciende en `onsite`.
	 *
	 * @param array<string, bool> $onsite Módulos.
	 */
	private function hub_modules( array $onsite ): void {
		update_option( RemoteConfig::OPTION, array( 'onsite' => $onsite ), false );
		RemoteConfig::reset();
		TrackerConfig::rebuild();
	}

	/**
	 * Ejecuta un comando firmado como el hub.
	 *
	 * @param string               $command Comando.
	 * @param array<string, mixed> $args    Argumentos.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function run_command( string $command, array $args = array() ): array {
		$body    = (string) wp_json_encode(
			array(
				'command'    => $command,
				'args'       => (object) $args,
				'request_id' => '01JF' . wp_generate_password( 22, false ),
				'nonce'      => bin2hex( random_bytes( 16 ) ),
				'issued_at'  => gmdate( 'c' ),
			)
		);
		$request = new \WP_REST_Request( 'POST', '/' . CommandsController::NAMESPACE_V1 . '/commands' );
		$request->set_body( $body );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-igr-signature', Hmac::header( self::SECRET, $body ) );
		$response = rest_get_server()->dispatch( $request );
		return array( $response->get_status(), (array) json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
	}

	/**
	 * Dos preguntas como las manda el hub.
	 *
	 * @return list<array<string, string>>
	 */
	private function items(): array {
		return array(
			array(
				'id' => 'pq_01JF0QA000000000000000001',
				'q'  => '¿Sirve para exteriores?',
				'a'  => "Sí, resiste lluvia y sol.\n\nSe seca en 2 horas.",
			),
			array(
				'id' => 'pq_01JF0QA000000000000000002',
				'q'  => '¿Cuánto <b>rinde</b> el galón?',
				'a'  => 'Unos 35 m² a dos manos.<script>alert(1)</script>',
			),
		);
	}

	public function test_product_qa_set_reemplaza_la_lista_y_limpia_la_cache_de_la_ficha(): void {
		$product = $this->product( '89000' );
		$purged  = array();
		$spy     = static function ( int $id, string $url ) use ( &$purged ): void {
			$purged[] = array( $id, $url );
		};
		add_action( 'igr_purge_post', $spy, 10, 2 );

		[ $status, $body ] = $this->run_command(
			'product.qa.set',
			array(
				'product_id' => (string) $product->get_id(),
				'items'      => $this->items(),
			)
		);
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$this->assertTrue( $body['ok'] );
		$this->assertSame(
			array(
				'product_id' => (string) $product->get_id(),
				'count'      => 2,
			),
			$body['data']
		);
		$saved = ProductQa::items( $product->get_id() );
		$this->assertCount( 2, $saved );
		$this->assertSame( '¿Cuánto rinde el galón?', $saved[1]['q'], 'texto plano: sin HTML' );
		$this->assertSame( 'Unos 35 m² a dos manos.', $saved[1]['a'] );
		$this->assertSame( "Sí, resiste lluvia y sol.\n\nSe seca en 2 horas.", $saved[0]['a'] );
		$this->assertSame( array( array( $product->get_id(), (string) get_permalink( $product->get_id() ) ) ), $purged );

		// Idempotente: la misma lista deja lo mismo; una lista vacía la borra.
		$this->assertSame( 200, $this->run_command( 'product.qa.set', array( 'product_id' => (string) $product->get_id(), 'items' => $this->items() ) )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- una línea.
		$this->assertCount( 2, ProductQa::items( $product->get_id() ) );
		[ $s_empty, $b_empty ] = $this->run_command(
			'product.qa.set',
			array(
				'product_id' => (string) $product->get_id(),
				'items'      => array(),
			)
		);
		$this->assertSame( 200, $s_empty );
		$this->assertSame( 0, $b_empty['data']['count'] );
		$this->assertSame( '', get_post_meta( $product->get_id(), ProductQa::META, true ) );
		remove_action( 'igr_purge_post', $spy, 10 );
	}

	public function test_product_qa_set_valida_los_argumentos_y_el_producto(): void {
		$product = $this->product();
		$cases   = array(
			array( array( 'product_id' => (string) $product->get_id() ), 422 ),
			array(
				array(
					'product_id' => 'abc',
					'items'      => array(),
				),
				422,
			),
			array(
				array(
					'product_id' => (string) $product->get_id(),
					'items'      => array_fill( 0, 31, $this->items()[0] ),
				),
				422,
			),
			array(
				array(
					'product_id' => (string) $product->get_id(),
					'items'      => array(
						array(
							'id' => 'pq_1',
							'q'  => '<b></b>',
							'a'  => 'Sí.',
						),
					),
				),
				422,
			),
			array(
				array(
					'product_id' => '999999',
					'items'      => $this->items(),
				),
				404,
			),
		);
		foreach ( $cases as $i => [ $args, $expected ] ) {
			[ $status, $body ] = $this->run_command( 'product.qa.set', $args );
			$this->assertSame( $expected, $status, 'caso ' . $i );
			$this->assertSame( 404 === $expected ? 'not_found' : 'invalid_args', $body['error']['code'], 'caso ' . $i );
		}

		// Una variación no tiene ficha propia.
		[ $variable, $variations ] = $this->variable_product( array( 'Blanco', 'Gris' ) );
		unset( $variable );
		[ $status ] = $this->run_command(
			'product.qa.set',
			array(
				'product_id' => (string) reset( $variations )->get_id(),
				'items'      => $this->items(),
			)
		);
		$this->assertSame( 404, $status );
		$this->assertSame( array(), ProductQa::items( $product->get_id() ) );
	}

	public function test_pestana_y_shortcode_solo_con_preguntas_y_el_modulo_encendido(): void {
		$product = $this->product( '89000' );
		ProductQa::save( $product->get_id(), ProductQa::normalize( $this->items() ) );
		$GLOBALS['product'] = $product; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- como en la ficha.

		// Sin la señal del hub: nada.
		$this->hub_modules( array() );
		$this->assertSame( array(), ProductQa::tabs( array() ) );
		$this->assertSame( '', do_shortcode( '[igr_preguntas]' ) );

		$this->hub_modules( array( 'product_qa' => true ) );
		$tabs = ProductQa::tabs( array( 'description' => array( 'priority' => 10 ) ) );
		$this->assertSame( array( 'description', ProductQa::TAB ), array_keys( $tabs ) );
		$this->assertSame( 'Preguntas frecuentes', $tabs[ ProductQa::TAB ]['title'] );
		$this->assertSame( 25, $tabs[ ProductQa::TAB ]['priority'] );

		ob_start();
		ProductQa::tab_content();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<summary style="cursor:pointer;font-weight:600">¿Sirve para exteriores?</summary>', $html );
		$this->assertStringContainsString( '<p>Sí, resiste lluvia y sol.</p>', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'wa.me', $html, 'sin los números del negocio no hay enlace' );
		$this->assertSame( $html, do_shortcode( '[igr_preguntas]' ) );
		$this->assertSame( $html, do_shortcode( '[igr_preguntas id="' . $product->get_id() . '"]' ) );

		// Igual para todos los visitantes (caché de página).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->assertSame( $html, do_shortcode( '[igr_preguntas]' ) );

		// Con los números del negocio, el enlace «¿Tienes otra pregunta? Escríbenos».
		Settings::save( array( 'wa_numbers' => '+57 300 123 4567' ) );
		$ask = do_shortcode( '[igr_preguntas]' );
		$this->assertStringContainsString( 'href="https://wa.me/573001234567?text=Hola%2C%20tengo%20una%20pregunta%20sobre%20', $ask );
		$this->assertStringContainsString( '>¿Tienes otra pregunta? Escríbenos</a>', $ask );
		$this->assertStringContainsString( 'rel="noopener"', $ask );

		// El interruptor local de «En el sitio» la apaga.
		Settings::save( array( 'product_qa' => false ) );
		$this->assertSame( array(), ProductQa::tabs( array() ) );
		$this->assertSame( '', do_shortcode( '[igr_preguntas]' ) );

		// Un producto sin preguntas o en borrador: nada.
		Settings::save( array( 'product_qa' => true ) );
		$other = $this->product();
		$this->assertSame( '', ProductQa::html( $other->get_id() ) );
		$product->set_status( 'draft' );
		$product->save();
		$this->assertSame( '', ProductQa::html( $product->get_id() ) );
	}

	public function test_canje_de_puntos_aplica_solo_un_cupon_de_imagina_growth_sin_llamar_al_hub(): void {
		$this->hub_modules( array( 'points_checkout' => true ) );
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		$user = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'ana@example.com',
			)
		);
		wp_set_current_user( $user );

		// Solo el canje de puntos: el bloque de puntos sin el de saldo.
		$html = Wallet::html();
		$this->assertStringContainsString( 'data-igr-slot="wallet"', $html );
		$this->assertStringContainsString( 'data-points-ajax="', $html );
		$this->assertStringContainsString( 'wc-ajax=' . PointsCoupon::ACTION, $html );
		$this->assertStringContainsString( 'data-igr-points hidden', $html );
		$this->assertStringNotContainsString( 'data-igr-wallet ', $html );
		$this->assertStringNotContainsString( 'igr_wallet_redeem', $html );

		WC()->cart->add_to_cart( $this->product( '120000' )->get_id(), 1 );
		WC()->cart->calculate_totals();
		// El hub lo crea con coupon.create dentro de /me/redeem (api-connector.md §5.5).
		( new CouponCreate() )->handle(
			array(
				'code'               => 'PUNTOS-7K2Q9XAB',
				'kind'               => 'fixed_cart',
				'amount'             => '10000.00',
				'expires_at'         => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
				'usage_limit'        => 1,
				'email_restrictions' => array( 'ana@example.com' ),
				'source'             => 'loyalty',
			)
		);
		$owner = new \WC_Coupon();
		$owner->set_code( 'BLACKFRIDAY' );
		$owner->set_amount( 50 );
		$owner->set_discount_type( 'percent' );
		$owner->save();

		$calls = count( $this->http );
		$this->assertFalse( PointsCoupon::apply( 'BLACKFRIDAY' )['ok'], 'un cupón del dueño no se aplica por aquí' );
		$this->assertFalse( PointsCoupon::apply( 'NOEXISTE1' )['ok'] );
		$this->assertFalse( PointsCoupon::apply( 'con espacios' )['ok'] );
		$this->assertSame( array(), WC()->cart->get_applied_coupons() );

		$ok = PointsCoupon::apply( 'PUNTOS-7K2Q9XAB' );
		$this->assertTrue( $ok['ok'], $ok['message'] );
		$this->assertSame( 'Listo: aplicamos tu cupón.', $ok['message'] );
		$this->assertTrue( WC()->cart->has_discount( 'puntos-7k2q9xab' ) );
		$this->assertSame( array(), wc_get_notices(), 'sin avisos repetidos de WooCommerce' );
		$this->assertSame( 'Tu cupón ya está aplicado.', PointsCoupon::apply( 'PUNTOS-7K2Q9XAB' )['message'] );
		$this->assertCount( $calls, $this->http, 'no llama al hub' );

		// Sin sesión no hay bloque.
		wp_set_current_user( 0 );
		$this->assertSame( '', Wallet::html() );
		WC()->cart->empty_cart();
	}

	public function test_igr_aff_solo_con_el_modulo_y_junto_al_tracker(): void {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_register_script( 'igr-tracker', 'https://tienda.test/tracker.min.js', array(), '1', true );
		$this->hub_modules( array() );
		AffiliateCode::enqueue();
		$this->assertFalse( wp_script_is( AffiliateCode::HANDLE, 'enqueued' ) );

		$this->hub_modules( array( 'affiliate_codes' => true ) );
		AffiliateCode::enqueue();
		$this->assertTrue( wp_script_is( AffiliateCode::HANDLE, 'enqueued' ) );
		$script = wp_scripts()->registered[ AffiliateCode::HANDLE ];
		$this->assertStringEndsWith( 'assets/igr-aff.js', $script->src );
		$this->assertSame( array( 'igr-tracker' ), $script->deps );
		$this->assertSame( 'defer', wp_scripts()->get_data( AffiliateCode::HANDLE, 'strategy' ) );

		// El interruptor local lo apaga.
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_register_script( 'igr-tracker', 'https://tienda.test/tracker.min.js', array(), '1', true );
		Settings::save( array( 'affiliate_codes' => false ) );
		AffiliateCode::enqueue();
		$this->assertFalse( wp_script_is( AffiliateCode::HANDLE, 'enqueued' ) );
	}

	public function test_el_catalogo_manda_el_gtin_v15(): void {
		$this->assertGreaterThanOrEqual( 15, EventFactory::SCHEMA_VERSION, 'el GTIN del catálogo llegó en la v15' );
		$native = $this->product( '45000' );
		if ( method_exists( $native, 'set_global_unique_id' ) ) {
			$native->set_global_unique_id( '7702001000012' );
			$native->save();
			$this->assertSame( '7702001000012', ProductPayload::from( wc_get_product( $native->get_id() ) )['gtin'] );
		}

		$meta = $this->product( '45000' );
		$meta->update_meta_data( '_woocommerce_gpf_data', array( 'gtin' => '4006381333931' ) );
		$meta->save();
		$this->assertSame( '4006381333931', ProductPayload::from( wc_get_product( $meta->get_id() ) )['gtin'] );

		$custom = $this->product( '45000' );
		$custom->update_meta_data( 'codigo_barras', '0-36000-29145-2' );
		$custom->save();
		$this->assertNull( ProductPayload::from( wc_get_product( $custom->get_id() ) )['gtin'], 'una meta que no está en la lista no cuenta' );
		$filter = static fn( array $keys ): array => array_merge( array( 'codigo_barras' ), $keys );
		add_filter( 'igr_gtin_meta_keys', $filter );
		$this->assertSame( '036000291452', ProductPayload::from( wc_get_product( $custom->get_id() ) )['gtin'] );
		remove_filter( 'igr_gtin_meta_keys', $filter );

		$bad = $this->product( '45000' );
		$bad->update_meta_data( '_ean', '7702001000015' );
		$bad->save();
		$props = ProductPayload::from( wc_get_product( $bad->get_id() ) );
		$this->assertArrayHasKey( 'gtin', $props, 'siempre va, null si no hay uno válido' );
		$this->assertNull( $props['gtin'] );

		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		foreach ( array( $meta, $bad ) as $p ) {
			$this->assertTrue( CatalogCollector::upsert( $f, wc_get_product( $p->get_id() ), true, 'import' ) );
		}
		$this->assertContract( $this->outbox_raw( 'catalog.product_upserted' ) );
	}
}
