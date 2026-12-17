<?php
/**
 * 0.67.0 (auditoría G1): el outbox resiste a los bots sin perder pedidos.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Collectors\VisitorGuard;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Filtro de bots, límite por IP y por sesión, tope de la cola del navegador, prioridad de los pedidos y purga.
 */
final class OutboxCapTest extends WpTestCase {

	private const CART_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
	private const CART_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		CartCollector::reset_token();
		CartCollector::register();
		$this->clear();
	}

	public function tear_down(): void {
		WC()->cart->empty_cart();
		CartCollector::reset_token();
		WC()->session->set( 'igr_ev', null );
		remove_all_filters( 'igr_cart_sessions_per_ip' );
		remove_all_filters( 'igr_outbox_max_pending' );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_un_bot_o_un_user_agent_vacio_no_registra_eventos_del_carrito(): void {
		$product = $this->product();
		foreach ( array( 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'python-requests/2.32.3', 'curl/8.5.0', '' ) as $ua ) {
			$_SERVER['HTTP_USER_AGENT'] = $ua;
			VisitorGuard::reset();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
		}
		$this->assertSame( array(), $this->outbox( 'cart.item_added' ), 'ningún bot llena el outbox' );
		$this->assertSame( 4, (int) WC()->cart->get_cart_contents_count(), 'el carrito sigue funcionando igual' );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 13; CUBOT X70) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';
		VisitorGuard::reset();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->assertCount( 1, $this->outbox( 'cart.item_added' ), 'un celular CUBOT no es un bot' );
	}

	public function test_una_ip_registra_un_numero_limitado_de_sesiones_nuevas_por_minuto(): void {
		add_filter( 'igr_cart_sessions_per_ip', static fn(): int => 3 );
		$product                = $this->product();
		$_SERVER['REMOTE_ADDR'] = '181.49.10.20';
		for ( $i = 0; $i < 5; $i++ ) {
			$this->new_session();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
		}
		$this->assertCount( 3, $this->outbox( 'cart.item_added' ), 'la cuarta y la quinta sesión nuevas de la IP no se registran' );

		// Otra IP (otra persona) sigue registrando, y la misma sesión ya admitida también.
		$_SERVER['REMOTE_ADDR'] = '186.155.3.4';
		$this->new_session();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		VisitorGuard::reset();
		WC()->cart->add_to_cart( $product->get_id(), 2 );
		$this->assertCount( 5, $this->outbox( 'cart.item_added' ) );

		// Con Cloudflare delante cuenta la IP del visitante, no la del proxy.
		$_SERVER['REMOTE_ADDR']           = '172.70.1.1';
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '181.49.10.20';
		$this->new_session();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		unset( $_SERVER['HTTP_CF_CONNECTING_IP'] );
		$this->assertCount( 5, $this->outbox( 'cart.item_added' ), 'la IP de la primera prueba ya llegó al límite' );

		// Una cuenta iniciada no cuenta contra la IP.
		$_SERVER['REMOTE_ADDR'] = '181.49.10.20';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->new_session();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->assertCount( 6, $this->outbox( 'cart.item_added' ) );
	}

	public function test_una_sesion_registra_como_maximo_200_eventos_del_carrito(): void {
		$product = $this->product();
		WC()->session->set( 'igr_ev', VisitorGuard::EVENTS_PER_SESSION - 2 );
		WC()->cart->add_to_cart( $product->get_id(), 1 ); // `cart.updated` y `cart.item_added`.
		$this->assertCount( 2, $this->outbox() );
		VisitorGuard::reset();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		$this->assertCount( 2, $this->outbox(), 'la sesión ya registró sus 200 eventos' );
		$this->assertSame( 2, (int) WC()->cart->get_cart_contents_count(), 'el carrito sigue funcionando igual' );
	}

	public function test_con_la_cola_llena_se_descartan_los_eventos_del_navegador_y_nunca_un_pedido(): void {
		add_filter( 'igr_outbox_max_pending', static fn(): int => 100 );
		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->assertTrue( Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_A ) ) ) );
		}
		$this->assertTrue( Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_A ) ) ), 'hasta que el envío cuenta la cola' );
		Outbox::refresh_guard();
		$this->assertTrue( Outbox::overflowing() );
		$this->assertFalse( Outbox::insert( $f->make( 'cart.item_added', array( 'cart_token' => self::CART_A ) ) ) );
		$this->assertFalse( Outbox::insert( $f->make( 'checkout.started', array( 'cart_token' => self::CART_A ) ) ) );
		$this->assertTrue( Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_A ) ) ) ), 'un pedido nunca se descarta' );
		$this->assertTrue( Outbox::insert( $f->make( 'form.submitted', array( 'form_id' => '1' ) ) ) );
		$this->assertTrue( Outbox::insert( $f->make( 'customer.registered', array() ) ) );

		// Al bajar del 90 % vuelven a entrar.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Outbox::table() . ' WHERE event = %s LIMIT 15', 'cart.updated' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		Outbox::refresh_guard();
		$this->assertFalse( Outbox::overflowing() );
		$this->assertTrue( Outbox::insert( $f->make( 'cart.item_added', array( 'cart_token' => self::CART_A ) ) ) );
	}

	public function test_el_tope_se_lee_sin_consultas_en_la_peticion_del_visitante(): void {
		global $wpdb;
		$before = $wpdb->num_queries;
		$this->assertFalse( Outbox::overflowing() );
		$this->assertSame( $before, $wpdb->num_queries, 'la opción es autocargada y fresca' );
	}

	public function test_con_cola_los_pedidos_en_vivo_salen_antes_y_llevan_su_carrito(): void {
		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		Outbox::insert( $f->make( 'cart.item_added', array( 'cart_token' => self::CART_B ) ) );
		for ( $i = 0; $i < 7; $i++ ) {
			Outbox::insert( $f->make( 'catalog.product_upserted', array( 'i' => $i ) ) );
		}
		Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_B ) ) );
		Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_B ) ) ) );
		Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_A ) ), array( 'type' => 'import' ) ) );
		Outbox::insert( $f->make( 'catalog.product_upserted', array( 'i' => 99 ) ) );

		$rows = Outbox::claim( 5, 1024 * 1024 );
		$this->assertSame(
			array( 'cart.item_added', 'catalog.product_upserted', 'catalog.product_upserted', 'cart.updated', 'order.created' ),
			array_column( $rows, 'event' ),
			'el pedido se adelanta con el carrito que cierra, en orden de llegada'
		);
		$ids = array_column( $rows, 'id' );
		$this->assertSame( $ids, array_values( array_unique( $ids ) ) );
		$sorted = $ids;
		sort( $sorted );
		$this->assertSame( $sorted, $ids );
		$this->assertStringContainsString( self::CART_B, $rows[4]['payload'], 'el pedido en vivo, no el importado' );

		// Lo que esperaba sigue en orden y la importación histórica no se adelanta.
		$rest = Outbox::claim( 50, 1024 * 1024 );
		$this->assertSame( array_fill( 0, 5, 'catalog.product_upserted' ), array_slice( array_column( $rest, 'event' ), 0, 5 ) );
		$this->assertSame( array( 'order.created', 'catalog.product_upserted' ), array_slice( array_column( $rest, 'event' ), 5 ) );
	}

	public function test_sin_cola_todo_sale_en_orden_de_llegada(): void {
		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		Outbox::insert( $f->make( 'catalog.product_upserted', array() ) );
		Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_A ) ) );
		Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_A ) ) ) );
		$this->assertSame( array( 'catalog.product_upserted', 'cart.updated', 'order.created' ), array_column( Outbox::claim( 500, 1024 * 1024 ), 'event' ) );
	}

	public function test_la_purga_borra_eventos_del_navegador_de_mas_de_14_dias_y_nunca_un_pedido(): void {
		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_A ) ) );
		Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_A ) ) ) );
		Outbox::insert( $f->make( 'cart.item_added', array( 'cart_token' => self::CART_B ) ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Outbox::table() . ' SET created_at = %s WHERE event IN (%s, %s)', Dates::mysql_utc( time() - 15 * DAY_IN_SECONDS ), 'cart.updated', 'order.created' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		Outbox::purge();
		$this->assertSame( array( 'order.created', 'cart.item_added' ), array_column( $this->outbox(), 'event' ) );
	}

	public function test_la_tabla_tiene_los_carriles_y_sin_ellos_el_outbox_sigue_como_antes(): void {
		global $wpdb;
		$this->assertTrue( Outbox::has_lanes() );
		$this->assertNotNull( $wpdb->get_var( 'SHOW COLUMNS FROM ' . Outbox::table() . " LIKE 'lane'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$f = new EventFactory( self::SITE_ID, 'woocommerce' );
		Outbox::insert( $f->make( 'order.created', array( 'order' => array( 'cart_token' => self::CART_A ) ) ) );
		$this->assertSame( array( '0' ), $wpdb->get_col( 'SELECT lane FROM ' . Outbox::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		// Si la tabla no se pudo actualizar, el plugin sigue con el esquema anterior.
		$db = Connection::state()['db'];
		Connection::update_state( array( 'db' => '1' ) );
		try {
			$this->assertFalse( Outbox::has_lanes() );
			$this->assertTrue( Outbox::insert( $f->make( 'cart.updated', array( 'cart_token' => self::CART_A ) ) ) );
			$first  = Outbox::claim( 1, 1024 * 1024 );
			$second = Outbox::claim( 1, 1024 * 1024 );
			$this->assertSame( array( 'order.created', 'cart.updated' ), array_merge( array_column( $first, 'event' ), array_column( $second, 'event' ) ), 'en orden de llegada' );
		} finally {
			Connection::update_state( array( 'db' => $db ) );
		}
	}

	/**
	 * Una visita nueva: sesión de WooCommerce sin eventos y carrito vacío.
	 */
	private function new_session(): void {
		WC()->cart->empty_cart();
		CartCollector::reset_token();
		WC()->session->set( 'igr_ev', null );
		VisitorGuard::reset();
	}

	/**
	 * Vacía el outbox.
	 */
	private function clear(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}
}
