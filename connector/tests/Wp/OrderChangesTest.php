<?php
/**
 * Pedidos borrados, restaurados y editados en la tienda (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Collectors\OrderChanges;
use ImaginaGrowth\Connector\Collectors\OrderCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\OrderEvents;
use ImaginaGrowth\Connector\Events\OrderPayload;
use ImaginaGrowth\Connector\Installer;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Lo mismo con las tablas de pedidos de WooCommerce (HPOS) y con los pedidos como entradas de WordPress.
 */
final class OrderChangesTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->hub( 19 );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . OrderChanges::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		delete_option( OrderChanges::OPTION );
		delete_option( OrderChanges::NIGHT_OPTION );
		// La historia ya se importó.
		update_option(
			Runner::OPTION,
			array(
				'status' => 'completed',
				'from'   => gmdate( 'Y-m-d', time() - YEAR_IN_SECONDS ),
			),
			false
		);
		OrderCollector::register();
	}

	public function tear_down(): void {
		delete_option( Runner::OPTION );
		parent::tear_down();
	}

	/**
	 * Dónde viven los pedidos.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function storage(): array {
		return array(
			'tablas de pedidos (HPOS)' => array( 'yes' ),
			'entradas de WordPress'    => array( 'no' ),
		);
	}

	private function use_storage( string $hpos ): void {
		// Con el filtro y no con la opción: WooCommerce no deja cambiarla con pedidos sin sincronizar.
		add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static fn(): string => $hpos );
		$this->assertSame( 'yes' === $hpos, OrderChanges::hpos() );
	}

	/**
	 * El hub anuncia hasta qué contrato entiende.
	 *
	 * @param int $schema Versión.
	 */
	private function hub( int $schema ): void {
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => $schema ) ), false );
		RemoteConfig::reset();
	}

	/**
	 * Mueve la fecha de modificación del pedido (la prueba no espera los 2 minutos).
	 *
	 * @param int $order_id Pedido.
	 * @param int $minutes  Minutos atrás.
	 */
	private function moved( int $order_id, int $minutes = 5 ): \WC_Order {
		$at = time() - MINUTE_IN_SECONDS * $minutes;
		if ( OrderChanges::hpos() ) {
			$order = wc_get_order( $order_id );
			$order->set_date_modified( $at );
			$order->save();
			return wc_get_order( $order_id );
		}
		// WordPress pone la hora de ahora al guardar una entrada: se cambia en la tabla.
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->posts,
			array(
				'post_modified'     => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $at ) ),
				'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', $at ),
			),
			array( 'ID' => $order_id )
		);
		clean_post_cache( $order_id );
		return wc_get_order( $order_id );
	}

	/** Pedido pagado que el hub ya tiene. */
	private function known( string $email = 'ana@example.com' ): \WC_Order {
		$order = $this->order( array( 'email' => $email ) );
		OrderCollector::on_checkout_processed( $order->get_id(), array(), $order );
		$order->set_status( 'processing' );
		$order->save();
		$order = $this->moved( $order->get_id(), 30 );
		$this->flush();
		return $order;
	}

	/** Manda lo pendiente y olvida lo enviado. */
	private function flush(): void {
		global $wpdb;
		Flusher::run( 5 );
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Una noche completa. */
	private function night(): void {
		OrderChanges::start_night();
		OrderChanges::run();
	}

	/** @dataProvider storage */
	public function test_un_pedido_editado_se_manda_una_vez_y_solo_si_cambio_algo_que_importa( string $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->known();
		OrderChanges::run();
		$this->assertSame( array(), $this->outbox(), 'recién comprado no hay nada que mandar' );

		// Una nota, una meta de otro plugin o volver a guardar no cuentan.
		$order->add_order_note( 'Empacado' );
		$order->update_meta_data( '_otro_plugin', '1' );
		$order->save();
		$this->moved( $order->get_id(), 20 );
		update_option( OrderChanges::OPTION, array( 'at' => time() - HOUR_IN_SECONDS ), false );
		OrderChanges::run();
		$this->assertSame( array(), $this->outbox() );

		// Quien atiende corrige el teléfono y quita una unidad.
		$order = wc_get_order( $order->get_id() );
		$order->set_billing_phone( '300 123 9999' );
		foreach ( $order->get_items() as $item ) {
			$item->set_quantity( 1 );
			$item->set_subtotal( '150000' );
			$item->set_total( '150000' );
			$item->save();
		}
		$order->calculate_totals( false );
		$order->save();
		$this->moved( $order->get_id(), 4 );
		$this->assertSame( array(), $this->outbox(), 'guardar el pedido no manda ni calcula nada: lo hace la tarea' );
		update_option( OrderChanges::OPTION, array( 'at' => time() - HOUR_IN_SECONDS ), false );
		OrderChanges::run();
		$events = $this->outbox();
		$this->assertSame( array( 'order.updated' ), array_column( $events, 'event' ) );
		$this->assertContract( $this->outbox_raw() );
		$this->assertSame( 'edited', $events[0]['properties']['reason'] );
		$this->assertSame( '150000.00', $events[0]['properties']['order']['totals']['total'] );
		$this->assertSame( 1, $events[0]['properties']['order']['items'][0]['qty'] );
		$this->assertSame( '+573001239999', $events[0]['identity']['phone'] );

		// Mientras espera en la cola, encontrarlo otra vez no lo repite; y ya enviado, tampoco.
		$this->night();
		$this->assertCount( 1, $this->outbox() );
		$this->flush();
		$this->night();
		$this->assertSame( array(), $this->outbox() );
		$this->assertFalse( get_option( OrderChanges::NIGHT_OPTION ), 'la revisión terminó' );
	}

	/** @dataProvider storage */
	public function test_borrar_restaurar_y_vaciar_la_papelera( string $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->known();
		$id    = $order->get_id();
		$order->delete( false );
		$events = $this->outbox();
		$this->assertSame( array( 'order.status_changed' ), array_column( $events, 'event' ), 'un solo aviso, aunque avisen WooCommerce y WordPress' );
		$this->assertContract( $this->outbox_raw() );
		$this->assertSame( array( (string) $id, 'processing', 'trash' ), array( $events[0]['properties']['order_id'], $events[0]['properties']['from'], $events[0]['properties']['to'] ) );
		$this->assertArrayNotHasKey( 'order', $events[0]['properties'] );
		$this->assertStringNotContainsString( 'ana@example.com', $this->outbox_raw()[0] );
		$this->flush();

		// Restaurarlo no es otra compra ni otro pago.
		if ( 'yes' === $hpos ) {
			wc_get_order( $id )->untrash();
		} else {
			wp_untrash_post( $id );
		}
		$events = $this->outbox();
		$this->assertSame( array( 'order.status_changed' ), array_column( $events, 'event' ) );
		$this->assertContract( $this->outbox_raw() );
		$this->assertSame( array( 'trash', 'processing' ), array( $events[0]['properties']['from'], $events[0]['properties']['to'] ) );
		$this->assertSame( 'processing', $events[0]['properties']['order']['status'] );
		$this->flush();

		// Borrado para siempre desde la papelera: ya se había avisado.
		wc_get_order( $id )->delete( false );
		$this->assertCount( 1, $this->outbox() );
		$this->flush();
		wc_get_order( $id )->delete( true );
		$this->assertSame( array(), $this->outbox() );
		$this->assertFalse( wc_get_order( $id ) );

		// Uno borrado de una vez, sin pasar por la papelera, sí; y un borrador del checkout, nunca.
		$direct = $this->known( 'luz@example.com' );
		$direct->delete( true );
		$this->assertSame( array( 'trash' ), array_column( array_column( $this->outbox(), 'properties' ), 'to' ) );
		$this->flush();
		$draft = $this->order( array( 'status' => 'checkout-draft' ) );
		$this->flush();
		$draft->delete( true );
		$this->assertSame( array(), $this->outbox() );
	}

	/** @dataProvider storage */
	public function test_la_revision_de_la_noche_encuentra_lo_que_se_perdio( string $hpos ): void {
		$this->use_storage( $hpos );
		$this->known();
		$lost    = $this->order( array( 'email' => 'perdido@example.com' ) );
		$trashed = $this->known( 'borrado@example.com' )->get_id();
		$old     = $this->order( array( 'email' => 'viejo@example.com' ) );
		$private = $this->order( array( 'email' => 'anonimo@example.com' ) );
		$private->update_meta_data( '_anonymized', 'yes' );
		$private->save();
		// Un aviso que se perdió: el pedido está en la papelera y el hub no lo sabe.
		remove_all_actions( 'woocommerce_before_trash_order' );
		remove_all_actions( 'wp_trash_post' );
		wc_get_order( $trashed )->delete( false );
		$old->set_date_created( time() - 40 * DAY_IN_SECONDS );
		$old->save();
		foreach ( array( $lost->get_id(), $old->get_id(), $private->get_id(), $trashed ) as $id ) {
			$this->moved( $id );
		}
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		update_option( OrderChanges::OPTION, array( 'at' => time() - 120 ), false ); // la de cada 5 minutos ya pasó

		$this->night();
		$events = $this->outbox();
		$this->assertContract( $this->outbox_raw() );
		$this->assertEqualsCanonicalizing(
			array( array( 'order.updated', (string) $lost->get_id() ), array( 'order.status_changed', (string) $trashed ) ),
			array_map( static fn( array $e ): array => array( $e['event'], $e['properties']['order_id'] ), $events )
		);
		$this->assertSame( 'review', array_column( $events, null, 'event' )['order.updated']['properties']['reason'] );
		$this->assertSame( (string) Outbox::LANE_NORMAL, $wpdb->get_var( $wpdb->prepare( 'SELECT lane FROM ' . Outbox::table() . ' WHERE event = %s', 'order.updated' ) ), 'no se adelanta a las compras de ahora' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		$this->flush();
		$this->night();
		$this->assertSame( array(), $this->outbox(), 'la noche siguiente ya no hay nada distinto' );
	}

	public function test_sin_importar_la_historia_la_noche_no_manda_los_pedidos_de_antes_de_conectar(): void {
		delete_option( Runner::OPTION );
		$before = $this->order();
		$before->set_date_created( time() - 3 * DAY_IN_SECONDS );
		$before->save();
		$this->moved( $before->get_id() );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		update_option( OrderChanges::OPTION, array( 'at' => time() - 120 ), false );
		$this->night();
		$this->assertSame( array(), $this->outbox() );
	}

	public function test_un_hub_anterior_no_recibe_pedidos_editados_pero_si_los_borrados(): void {
		$this->hub( 17 );
		$order = $this->known();
		$order->set_billing_phone( '300 123 9999' );
		$this->moved( $order->get_id() );
		$this->night();
		$this->assertSame( array(), $this->outbox() );
		$this->assertNotFalse( get_option( OrderChanges::NIGHT_OPTION ), 'queda para cuando el hub lo entienda' );
		$order->delete( false );
		$this->assertSame( array( 'trash' ), array_column( array_column( $this->outbox(), 'properties' ), 'to' ) );
		$this->assertContract( $this->outbox_raw() );
	}

	public function test_si_hay_muchos_movidos_sigue_donde_quedo(): void {
		$first  = $this->order( array( 'email' => 'uno@example.com' ) );
		$second = $this->order( array( 'email' => 'dos@example.com' ) );
		$this->moved( $first->get_id(), 6 );
		$this->moved( $second->get_id(), 6 );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		$modified = wc_get_order( $first->get_id() )->get_date_modified()->getTimestamp();
		wc_get_order( $second->get_id() );
		// La pasada anterior llegó hasta el primero, en ese mismo segundo.
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . $wpdb->prefix . 'wc_orders SET date_updated_gmt = %s WHERE id IN (%d, %d)', gmdate( 'Y-m-d H:i:s', $modified ), $first->get_id(), $second->get_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		update_option(
			OrderChanges::OPTION,
			array(
				'at' => $modified,
				'id' => $first->get_id(),
			),
			false
		);
		OrderChanges::run();
		$this->assertSame( array( (string) $second->get_id() ), array_column( array_column( $this->outbox(), 'properties' ), 'order_id' ) );
	}

	public function test_la_huella_no_depende_de_lo_que_cambia_solo_ni_de_como_viaja(): void {
		$order = $this->order(
			array(
				'shipping' => true,
				'status'   => 'processing',
			)
		);
		$photo = OrderPayload::from( $order );
		$sent  = ( new OrderEvents( new EventFactory( self::SITE_ID, 'woocommerce' ) ) )->created( $order );
		$sent  = json_decode( \ImaginaGrowth\Connector\Support\Json::encode( $sent ), true )['properties']['order'];
		$hash  = OrderChanges::fingerprint( $photo );
		$this->assertSame( $hash, OrderChanges::fingerprint( $sent ) );

		$same                             = $photo;
		$same['items'][0]['cost']         = '1.00';
		$same['items'][0]['category_ids'] = array( '99' );
		$same['items'][0]['brand']        = 'Otra';
		$same['modified_at']              = '2030-01-01T00:00:00+00:00';
		$this->assertSame( $hash, OrderChanges::fingerprint( $same ) );
		foreach ( array( 'status' => 'completed', 'coupons' => array( 'DIEZ' ), 'customer_ref' => 'wc:9', 'shipping_method' => null ) as $key => $value ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			$this->assertNotSame( $hash, OrderChanges::fingerprint( array( $key => $value ) + $photo ), $key );
		}
	}

	public function test_sin_la_tabla_nueva_el_envio_sigue_y_al_actualizar_queda_lista(): void {
		$db = Connection::state()['db'];
		Connection::update_state( array( 'db' => '2' ) );
		try {
			$this->assertTrue( Outbox::has_lanes() );
			$this->order( array( 'status' => 'processing' ) );
			$this->assertGreaterThan( 0, Flusher::run( 5 )['sent'] );
			$this->night();
			$this->assertFalse( get_option( OrderChanges::NIGHT_OPTION ) );
			Installer::maybe_upgrade();
			$this->assertTrue( OrderChanges::ready() );
		} finally {
			Connection::update_state( array( 'db' => $db ) );
		}
	}

	public function test_corre_en_las_tareas_que_ya_habia(): void {
		// Sin tareas nuevas: la de cada 5 minutos y la de la noche del catálogo (Plugin::register_collectors).
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Plugin.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( "add_action( Scheduler::PENDING, array( OrderChanges::class, 'run' )", $source );
		$this->assertStringContainsString( "add_action( Scheduler::RECONCILE, array( OrderChanges::class, 'start_night' )", $source );
		$this->assertSame( 'igr_pending_payments', Scheduler::PENDING );
	}
}
