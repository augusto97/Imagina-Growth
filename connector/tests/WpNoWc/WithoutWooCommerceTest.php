<?php
/**
 * Un sitio sin WooCommerce (connector/CLAUDE.md §1): corporativo, de servicios o una landing.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\WpNoWc;

use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Catalog\CatalogSync;
use ImaginaGrowth\Connector\Collectors\OrderChanges;
use ImaginaGrowth\Connector\Collectors\OrderCollector;
use ImaginaGrowth\Connector\Collectors\SubscriptionCollector;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Commands\Handlers\OrderCancel;
use ImaginaGrowth\Connector\Commands\Handlers\OrderPrepayOffer;
use ImaginaGrowth\Connector\Commands\Handlers\OrderPrepayRevert;
use ImaginaGrowth\Connector\Commands\Handlers\OrderUpdateAddress;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Installer;
use ImaginaGrowth\Connector\Onsite\OrderHelp;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * El plugin funciona sin tienda, aunque queden productos o categorías de un WooCommerce que se desinstaló.
 */
final class WithoutWooCommerceTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->assertFalse( class_exists( 'WooCommerce' ), 'esta suite corre sin WooCommerce (IGR_TESTS_NO_WC=1)' );
		$this->connect();
		delete_option( Runner::OPTION );
	}

	public function tear_down(): void {
		unset( $_GET['tab'] );
		delete_option( Runner::OPTION );
		delete_option( CatalogSync::STATE_OPTION );
		parent::tear_down();
	}

	/**
	 * Lo que deja un WooCommerce que se quitó: un producto y una categoría en la base de datos, sin el plugin.
	 */
	private function leftovers(): void {
		global $wpdb;
		$product = wp_insert_post(
			array(
				'post_type'   => 'product',
				'post_status' => 'publish',
				'post_title'  => 'Producto de prueba',
			)
		);
		$this->assertGreaterThan( 0, $product );
		// La taxonomía no existe sin WooCommerce: el término se escribe directo, como lo dejó WooCommerce.
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->terms,
			array(
				'name' => 'Sin categoría',
				'slug' => 'sin-categoria',
			)
		);
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->term_taxonomy,
			array(
				'term_id'     => (int) $wpdb->insert_id,
				'taxonomy'    => 'product_cat',
				'description' => '',
			)
		);
		// Sin WooCommerce no cuentan como catálogo.
		$this->assertSame( 0, CatalogSync::product_count() );
		$this->assertSame( 0, CatalogSync::category_count() );
	}

	/**
	 * Corre la importación hasta que termina o falla.
	 *
	 * @return array<string, mixed>
	 */
	private function run_backfill(): array {
		$guard = 0;
		do {
			$state = Runner::step( false );
		} while ( in_array( $state['status'] ?? '', array( 'queued', 'running' ), true ) && ++$guard < 30 );
		return $state;
	}

	public function test_importa_sin_tienda_aunque_queden_productos_de_un_woocommerce_que_se_quito(): void {
		$this->leftovers();
		self::factory()->user->create( array( 'role' => 'subscriber' ) );

		$this->assertTrue( Runner::start( null, true, array( 'delay' => 0 ) ) );
		$state = $this->run_backfill();

		$this->assertSame( 'completed', $state['status'], (string) ( $state['error'] ?? '' ) );
		$this->assertNull( $state['error'] );
		// Sin tienda solo hay usuarios que importar: nada de productos, pedidos ni reseñas.
		$this->assertSame( array( 'customers' ), array_keys( $state['entities'] ) );
		$this->assertSame( 1, $state['entities']['customers']['sent'] );
		$this->assertCount( 1, $this->outbox( 'customer.registered' ) );
		$this->assertSame( array(), array_filter( $this->outbox(), static fn( array $e ): bool => str_starts_with( (string) $e['event'], 'catalog.' ) ) );
		$this->assertContract( $this->outbox_raw() );
		foreach ( $this->outbox() as $envelope ) {
			$this->assertSame( 'wordpress', $envelope['source']['platform'] ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Valor del contrato (source.platform).
		}
	}

	public function test_la_conciliacion_del_catalogo_no_corre_sin_tienda(): void {
		$this->leftovers();
		CatalogSync::queue();
		CatalogSync::run( 5 );
		$this->assertSame( array(), $this->http, 'sin WooCommerce no se piden los hashes del catálogo al hub' );
		$this->assertSame( array(), $this->outbox() );
	}

	public function test_una_importacion_que_fallo_se_reanuda_sola_al_actualizar_el_plugin(): void {
		$this->leftovers();
		// Así quedó un sitio con la 0.1.4: falló en los productos.
		update_option(
			Runner::OPTION,
			array(
				'status'     => 'failed',
				'from'       => '2024-12-06',
				'phase'      => 'products',
				'cursor'     => 0,
				'entities'   => array(
					'products'   => array(
						'total' => 1,
						'sent'  => 0,
					),
					'categories' => array(
						'total' => 1,
						'sent'  => 0,
					),
					'customers'  => array(
						'total' => 0,
						'sent'  => 0,
					),
				),
				'error'      => 'Call to undefined function ImaginaGrowth\\Connector\\Backfill\\wc_get_product()',
				'batch_size' => 200,
				'delay'      => 0,
			),
			false
		);
		Connection::update_state( array( 'pv' => '0.0.1' ) );
		Installer::maybe_upgrade();
		$this->assertNotFalse( has_action( 'init', array( Installer::class, 'after_update' ) ) );
		Installer::after_update();

		$state = Runner::state();
		$this->assertSame( 'queued', $state['status'] );
		$this->assertNull( $state['error'] );
		$this->assertSame( '2024-12-06', $state['from'], 'conserva la fecha desde la que se importaba' );
		$this->assertSame( 'completed', $this->run_backfill()['status'] );
	}

	public function test_la_pagina_del_plugin_habla_del_sitio_y_no_de_una_tienda(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		Runner::start( null, true, array( 'delay' => 0 ) );
		$this->run_backfill();
		$_GET['tab'] = 'status';
		ob_start();
		AdminPage::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'los datos de tu sitio llegan a Imagina Growth', $html );
		$this->assertStringNotContainsString( 'de tu tienda', $html );
		$this->assertStringNotContainsString( 'en tu tienda', $html );
		$this->assertStringNotContainsString( '<th style="width:240px">Productos</th>', $html );
		$this->assertStringContainsString( '<th style="width:240px">Clientes</th>', $html );
		$this->assertStringContainsString( 'Tu sitio no tiene WooCommerce', $html );
	}

	public function test_sin_tienda_los_pedidos_desde_el_chat_responden_que_falta_woocommerce_y_no_hay_suscripciones(): void {
		$commands = array(
			array(
				new OrderPrepayOffer(),
				array(
					'order_id'      => '12',
					'discount_type' => 'none',
				),
			),
			array( new OrderPrepayRevert(), array( 'order_id' => '12' ) ),
			array( new OrderCancel(), array( 'order_id' => '12' ) ),
			array(
				new OrderUpdateAddress(),
				array(
					'order_id' => '12',
					'address'  => array(
						'address_1' => 'Carrera 23 # 65-10',
						'city'      => 'Manizales',
					),
				),
			),
		);
		foreach ( $commands as [ $handler, $args ] ) {
			try {
				$handler->handle( $args );
				$this->fail( get_class( $handler ) . ' debió fallar sin WooCommerce' );
			} catch ( CommandError $e ) {
				$this->assertSame( 'woocommerce_missing', $e->error_code, get_class( $handler ) );
				$this->assertSame( 409, $e->status );
			}
		}

		$this->assertFalse( SubscriptionCollector::active() );
		SubscriptionCollector::register();
		$this->assertFalse( has_action( 'woocommerce_subscription_renewal_payment_failed', array( SubscriptionCollector::class, 'on_renewal_failed' ) ) );
	}

	public function test_sin_tienda_la_ayuda_y_el_formulario_tambien_se_pueden_poner_0_1_32(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			RemoteConfig::OPTION,
			array(
				'help' => array(
					'page' => array(
						'title'  => 'Ayuda del consultorio',
						'topics' => array(),
					),
					'form' => array( 'name' => 'Peticiones, quejas y reclamos' ),
				),
			),
			false
		);
		TrackerConfig::rebuild();
		$this->assertStringContainsString( '>Ayuda del consultorio</label>', do_shortcode( '[igr_ayuda]' ) );
		$this->assertStringContainsString( '/pqr"', do_shortcode( '[igr_pqr]' ) );
		$this->assertFalse( has_filter( 'woocommerce_my_account_my_orders_actions', array( OrderHelp::class, 'actions' ) ) );
		$_GET['tab'] = 'onsite';
		ob_start();
		AdminPage::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '[igr_ayuda]', $html );
		$this->assertStringNotContainsString( 'igr_order_help', $html, 'sin tienda no hay pedidos: la casilla no sale' );
	}

	public function test_sin_tienda_no_se_revisan_pedidos_y_el_envio_sigue_0_1_26(): void {
		$this->assertTrue( OrderChanges::ready(), 'la tabla se crea igual: la tienda puede llegar después' );
		$this->assertFalse( has_action( Scheduler::PENDING, array( OrderChanges::class, 'run' ) ) );
		$this->assertFalse( has_action( 'wp_trash_post', array( OrderCollector::class, 'on_post_deleted' ) ) );
		Recorder::record( EventFactory::current()->make( 'site.heartbeat', array( 'ok' => true ) ) );
		$this->assertSame( 1, Flusher::run( 5 )['sent'] );
	}
}
