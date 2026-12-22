<?php
/**
 * Guías de los pedidos (`shipment.updated`, v13, plugin 0.1.17) contra el contrato del hub.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Collectors\ShipmentCollector;
use ImaginaGrowth\Connector\Commands\Handlers\OrderStatus;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Support\Shipping;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Los plugins de seguimiento no están en la suite: se escriben sus metas como ellos las dejan.
 */
final class ShipmentCollectorTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		ShipmentCollector::register();
		ShipmentCollector::flush();
	}

	public function tear_down(): void {
		remove_all_filters( 'igr_shipment_trackings' );
		ShipmentCollector::flush();
		parent::tear_down();
	}

	/**
	 * Pedido en proceso, sin eventos de guías en el outbox.
	 *
	 * @param array<string, mixed> $args Ajustes de `order()`.
	 */
	private function processing( array $args = array() ): \WC_Order {
		$order = $this->order( $args + array( 'status' => 'processing' ) );
		ShipmentCollector::flush();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Guía de WooCommerce Shipment Tracking.
	 *
	 * @param \WC_Order $order  Pedido.
	 * @param string    $number Número.
	 */
	private function shipment_tracking( \WC_Order $order, string $number = '9400111899223' ): void {
		$order->update_meta_data(
			'_wc_shipment_tracking_items',
			array(
				array(
					'tracking_provider'        => '',
					'custom_tracking_provider' => 'Servientrega',
					'custom_tracking_link'     => 'https://www.servientrega.com/rastreo?guia=' . $number,
					'tracking_number'          => $number,
					'date_shipped'             => (string) time(),
					'tracking_id'              => md5( $number ),
				),
			)
		);
		$order->save();
	}

	/**
	 * Sobres `shipment.updated` del outbox, validados contra el contrato.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function shipments(): array {
		$raw = $this->outbox_raw( 'shipment.updated' );
		if ( array() !== $raw ) {
			$this->assertContract( $raw );
		}
		return $this->outbox( 'shipment.updated' );
	}

	public function test_registra_los_hooks(): void {
		$this->assertSame( 30, has_action( 'woocommerce_after_order_object_save', array( ShipmentCollector::class, 'on_order_saved' ) ) );
		$this->assertSame( 20, has_action( 'added_post_meta', array( ShipmentCollector::class, 'on_meta' ) ) );
		$this->assertSame( 20, has_action( 'updated_post_meta', array( ShipmentCollector::class, 'on_meta' ) ) );
	}

	public function test_una_guia_nueva_se_envia_una_vez_al_final_de_la_peticion(): void {
		$order = $this->processing();
		$this->shipment_tracking( $order );
		$this->assertSame( array(), $this->shipments(), 'nada se envía mientras se guarda el pedido' );
		$this->assertNotFalse( has_action( 'shutdown', array( ShipmentCollector::class, 'flush' ) ), 'queda para el final de la petición' );

		ShipmentCollector::flush();
		$events = $this->shipments();
		$this->assertCount( 1, $events );
		$props = $events[0]['properties'];
		$this->assertSame( (string) $order->get_id(), $props['order_id'] );
		$this->assertSame( '9400111899223', $props['tracking_number'] );
		$this->assertSame( 'Servientrega', $props['carrier'] );
		$this->assertSame( 'https://www.servientrega.com/rastreo?guia=9400111899223', $props['tracking_url'] );
		$this->assertSame( 'shipped', $props['status'] );
		$this->assertNull( $props['detail'] );
		$this->assertSame( 'wc_shipment_tracking', $props['source'] );
		$this->assertSame( RemoteConfig::schema_version(), $events[0]['schema_version'] );
		$this->assertArrayHasKey( 'email', $events[0]['identity'] );

		// Guardar otra vez no repite nada.
		$order = wc_get_order( $order->get_id() );
		$order->save();
		ShipmentCollector::flush();
		$this->assertSame( 0, ShipmentCollector::check( wc_get_order( $order->get_id() ) ) );
		$this->assertCount( 1, $this->shipments() );
	}

	public function test_el_estado_de_trackship_se_envia_cada_vez_que_cambia(): void {
		$order = $this->processing();
		$this->shipment_tracking( $order );
		ShipmentCollector::flush();

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( 'shipment_status', array( array( 'status' => 'out_for_delivery' ) ) );
		$order->save();
		ShipmentCollector::flush();
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( 'shipment_status', array( array( 'status' => 'available_for_pickup' ) ) );
		$order->save();
		ShipmentCollector::flush();

		$events = $this->shipments();
		$this->assertSame( array( 'shipped', 'out_for_delivery', 'exception' ), array_map( static fn( array $e ): string => $e['properties']['status'], $events ) );
		$this->assertSame( 'available_for_pickup', $events[2]['properties']['detail'] );
		$this->assertCount( 3, array_unique( array_column( $events, 'event_id' ) ), 'cada estado es un evento distinto' );
	}

	public function test_aftership_yith_y_las_metas_genericas(): void {
		$order = $this->processing();
		$order->update_meta_data(
			'_aftership_tracking_items',
			array(
				array(
					'tracking_number' => 'AS-1',
					'slug'            => 'coordinadora',
					'tracking_link'   => 'https://track.aftership.com/AS-1',
				),
			)
		);
		$order->update_meta_data( 'ywot_tracking_code', 'YT-2' );
		$order->update_meta_data( 'ywot_carrier_name', 'Interrapidísimo' );
		$order->update_meta_data( '_tracking_number', ' GN 3 ' );
		$order->update_meta_data( '_tracking_provider', 'Coordinadora' );
		$order->update_meta_data( '_tracking_url', 'javascript:alert(1)' );
		$order->save();

		$list = Shipping::trackings( wc_get_order( $order->get_id() ) );
		$this->assertSame( array( 'AS-1', 'YT-2', 'GN 3' ), array_column( $list, 'number' ) );
		$this->assertSame( array( 'aftership', 'yith', 'generic' ), array_column( $list, 'source' ) );
		$this->assertSame( 'Interrapidísimo', $list[1]['carrier'] );
		$this->assertSame( '', $list[2]['url'], 'un enlace que no es http ni https no viaja' );

		ShipmentCollector::flush();
		$this->assertCount( 3, $this->shipments() );
	}

	public function test_no_repite_la_misma_guia_y_tiene_tope(): void {
		$order = $this->processing();
		$order->update_meta_data( '_tracking_number', 'AB 12' );
		$order->update_meta_data( '_aftership_tracking_number', 'ab12' );
		$order->save();
		$this->assertCount( 1, Shipping::trackings( wc_get_order( $order->get_id() ) ) );

		add_filter(
			'igr_shipment_trackings',
			static fn(): array => array_map( static fn( int $i ): array => array( 'number' => 'F-' . $i ), range( 1, 9 ) )
		);
		$this->assertCount( Shipping::MAX_TRACKINGS, Shipping::trackings( wc_get_order( $order->get_id() ) ) );
	}

	public function test_el_filtro_suma_guias_de_otros_plugins(): void {
		$order = $this->processing();
		add_filter(
			'igr_shipment_trackings',
			static fn( array $found, \WC_Order $o ): array => array(
				array(
					'number'  => 'X-' . $o->get_id(),
					'carrier' => 'Mi transportadora',
					'url'     => 'https://envios.example.com/X',
					'status'  => 'delivered',
				),
			),
			10,
			2
		);
		$this->assertSame( 1, ShipmentCollector::check( wc_get_order( $order->get_id() ) ) );
		$props = $this->shipments()[0]['properties'];
		$this->assertSame( 'delivered', $props['status'] );
		$this->assertSame( 'filter', $props['source'] );
		$this->assertSame( 'Mi transportadora', $props['carrier'] );
	}

	public function test_pedidos_viejos_cancelados_o_sin_guia_no_envian_nada(): void {
		$order = $this->processing();
		$this->assertSame( 0, ShipmentCollector::check( $order ), 'sin guía' );

		$order->update_meta_data( '_tracking_number', 'OLD-1' );
		$order->set_date_created( time() - ( ShipmentCollector::MAX_AGE_DAYS + 1 ) * DAY_IN_SECONDS );
		$order->save();
		ShipmentCollector::flush();
		$this->assertSame( 0, ShipmentCollector::check( wc_get_order( $order->get_id() ) ), 'pedido de hace más de 60 días' );

		$cancelled = $this->processing();
		$cancelled->update_meta_data( '_tracking_number', 'C-1' );
		$cancelled->set_status( 'cancelled' );
		$cancelled->save();
		ShipmentCollector::flush();
		$this->assertSame( array(), $this->shipments() );

		// Durante la importación no se envía nada.
		$fresh = $this->processing();
		$fresh->update_meta_data( '_tracking_number', 'IMP-1' );
		$fresh->save();
		Recorder::suppress( static fn() => ShipmentCollector::flush() );
		$this->assertSame( array(), $this->shipments() );
	}

	public function test_una_meta_de_guia_suelta_pone_el_pedido_en_la_cola(): void {
		$order = $this->processing();
		$order->update_meta_data( '_tracking_number', 'META-1' );
		$order->save_meta_data();
		ShipmentCollector::on_meta( 1, $order->get_id(), '_tracking_number' );
		ShipmentCollector::on_meta( 1, $order->get_id(), '_edit_lock' );
		ShipmentCollector::flush();
		$events = $this->shipments();
		$this->assertCount( 1, $events );
		$this->assertSame( 'META-1', $events[0]['properties']['tracking_number'] );
	}

	public function test_el_estado_del_pedido_para_el_chat_lee_las_mismas_guias(): void {
		$order = $this->processing();
		$this->shipment_tracking( $order, '777' );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( 'shipment_status', array( array( 'status' => 'in_transit' ) ) );
		$order->save();
		$tracking = ( new \ReflectionMethod( OrderStatus::class, 'tracking' ) )->invoke( null, wc_get_order( $order->get_id() ) );
		$this->assertSame( '777', $tracking[0]['number'] );
		$this->assertSame( 'Servientrega', $tracking[0]['provider'] );
		$this->assertSame( 'in_transit', $tracking[0]['status'] );
	}
}
