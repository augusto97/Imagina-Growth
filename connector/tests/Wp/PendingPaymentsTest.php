<?php
/**
 * «Pago pendiente» con cualquier pasarela y lo que el pedido informa de sus cupones (0.1.25, hub 0.75.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Collectors\OrderCollector;
use ImaginaGrowth\Connector\Collectors\PendingPayments;
use ImaginaGrowth\Connector\Commands\Handlers\ConfigRefresh;
use ImaginaGrowth\Connector\Connection\Capabilities;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\OrderPayload;
use ImaginaGrowth\Connector\Onsite\PrepayOffer;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * La tarea de cada 5 minutos, sus exclusiones, los datos de la cuenta y la configuración que manda el dueño.
 */
final class PendingPaymentsTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->hub_settings( array() );
		delete_option( PendingPayments::OPTION );
	}

	/**
	 * Configuración que manda un hub 0.75.0.
	 *
	 * @param array<string, mixed> $settings Ajustes de pedidos.
	 */
	private function hub_settings( array $settings, int $schema = 17 ): void {
		update_option(
			RemoteConfig::OPTION,
			array(
				'settings' => $settings,
				'events'   => array( 'schema_version' => $schema ),
			),
			false
		);
		RemoteConfig::reset();
	}

	/**
	 * Pedido sin pagar que se movió hace `$minutes`.
	 *
	 * @param int                  $minutes Minutos.
	 * @param array<string, mixed> $args    Opciones de `order()` más `via` y `created` (minutos).
	 */
	private function unpaid( int $minutes, array $args = array() ): \WC_Order {
		$order = $this->order( $args + array( 'gateway' => 'wompi_pse' ) );
		$order->set_status( $args['status'] ?? 'pending' );
		$order->set_created_via( $args['via'] ?? 'checkout' );
		$order->set_date_created( time() - MINUTE_IN_SECONDS * ( $args['created'] ?? $minutes ) );
		$order->set_date_modified( time() - MINUTE_IN_SECONDS * $minutes );
		$order->save();
		return wc_get_order( $order->get_id() );
	}

	/**
	 * Pedidos avisados.
	 *
	 * @return list<string>
	 */
	private function announced(): array {
		return array_map( static fn( array $e ): string => (string) $e['properties']['order_id'], $this->outbox( 'order.payment_pending' ) );
	}

	public function test_a_los_20_minutos_avisa_una_vez_con_cualquier_pasarela_sin_tocar_el_pedido(): void {
		$recent = $this->unpaid( 10 );
		$pse    = $this->unpaid( 22, array( 'email' => 'pse@example.com' ) );
		$efecty = $this->unpaid(
			25,
			array(
				'gateway' => 'woo-mercado-pago-ticket',
				'status'  => 'on-hold',
				'email'   => 'efecty@example.com',
			)
		);
		$before = $pse->get_date_modified()->getTimestamp();

		PendingPayments::run();
		$this->assertEqualsCanonicalizing( array( (string) $pse->get_id(), (string) $efecty->get_id() ), $this->announced() );
		$this->assertNotContains( (string) $recent->get_id(), $this->announced() );
		$this->assertContract( $this->outbox_raw( 'order.payment_pending' ) );
		$props = array_column( array_column( $this->outbox( 'order.payment_pending' ), 'properties' ), null, 'order_id' );
		$this->assertStringContainsString( 'pay_for_order=true', $props[ $pse->get_id() ]['pay_url'] );
		$this->assertNull( $props[ $pse->get_id() ]['pay_instructions'] );
		// «En espera» no se paga en el checkout: va la página de gracias, donde está el comprobante.
		$this->assertStringContainsString( 'order-received', $props[ $efecty->get_id() ]['pay_url'] );
		// La fecha del pedido no se mueve: WooCommerce lo cancela a su hora.
		$this->assertSame( $before, wc_get_order( $pse->get_id() )->get_date_modified()->getTimestamp() );
		$this->assertSame( '', (string) wc_get_order( $pse->get_id() )->get_meta( '_igr_pending', true ) );

		// Otra pasada (o que alguien mueva el pedido) no lo repite.
		PendingPayments::run();
		update_option( PendingPayments::OPTION, time() - HOUR_IN_SECONDS, false );
		PendingPayments::run();
		$this->assertCount( 2, $this->announced() );
	}

	public function test_no_avisa_contraentrega_pagados_viejos_del_admin_ni_si_ya_hizo_otro_pedido(): void {
		$this->unpaid( 22, array( 'gateway' => 'cod' ) );
		$paid = $this->unpaid( 22, array( 'email' => 'pagado@example.com' ) );
		$paid->update_meta_data( '_igr_paid_sent', '1' );
		$paid->set_date_modified( time() - 22 * MINUTE_IN_SECONDS );
		$paid->save();
		$this->unpaid(
			22,
			array(
				'email' => 'admin@example.com',
				'via'   => 'admin',
			)
		);
		$this->unpaid(
			22,
			array(
				'email'   => 'viejo@example.com',
				'created' => 3 * 1440,
			)
		);
		// Contraentrega con la oferta de pagar antes: queda «pendiente» sin método y su mensaje ya salió por el chat.
		$prepay = $this->unpaid( 22, array( 'email' => 'oferta@example.com' ) );
		$prepay->set_payment_method( '' );
		PrepayOffer::put( $prepay, array( 'state' => PrepayOffer::OPEN ) );
		$prepay->set_date_modified( time() - 22 * MINUTE_IN_SECONDS );
		$prepay->save();
		$this->unpaid( 30, array( 'email' => 'otra-vez@example.com' ) );
		$again = $this->unpaid(
			5,
			array(
				'email'  => 'otra-vez@example.com',
				'status' => 'processing',
			)
		);
		PendingPayments::run();
		$this->assertSame( array(), $this->announced() );
		$this->assertSame( 'processing', $again->get_status() );

		// Un método que el dueño marcó como contraentrega tampoco.
		$this->hub_settings( array( 'cod_gateways' => array( 'domicilio' ) ) );
		delete_option( PendingPayments::OPTION );
		$this->unpaid(
			22,
			array(
				'gateway' => 'domicilio',
				'email'   => 'domicilio@example.com',
			)
		);
		PendingPayments::run();
		$this->assertNotContains( 'domicilio', array_column( array_column( $this->outbox( 'order.payment_pending' ), 'properties' ), 'payment_method' ) );
	}

	public function test_con_transferencia_manda_los_datos_de_la_cuenta_que_la_tienda_ya_muestra(): void {
		update_option(
			'woocommerce_bacs_accounts',
			array(
				array(
					'account_name'   => 'Pinturas La 14 SAS',
					'account_number' => '123-456789-00',
					'bank_name'      => 'Bancolombia ahorros',
					'sort_code'      => '',
					'iban'           => '',
					'bic'            => '',
				),
			)
		);
		$gateway                           = WC()->payment_gateways()->payment_gateways()['bacs'];
		$gateway->settings['instructions'] = "Envíanos el <b>comprobante</b>\npor WhatsApp.";
		$this->unpaid(
			22,
			array(
				'gateway' => 'bacs',
				'status'  => 'on-hold',
			)
		);
		PendingPayments::run();
		$event = $this->outbox( 'order.payment_pending' )[0];
		$this->assertSame( 'Bancolombia ahorros 123-456789-00 (Pinturas La 14 SAS) · Envíanos el comprobante por WhatsApp.', $event['properties']['pay_instructions'] );
		$this->assertContract( $this->outbox_raw( 'order.payment_pending' ) );
		$gateway->settings['instructions'] = '';
		delete_option( 'woocommerce_bacs_accounts' );
	}

	public function test_un_hub_anterior_no_recibe_las_propiedades_que_no_conoce(): void {
		$this->hub_settings( array(), 16 );
		$this->unpaid( 22 );
		PendingPayments::run();
		$event = $this->outbox( 'order.payment_pending' )[0];
		$this->assertSame( 16, $event['schema_version'] );
		$this->assertArrayNotHasKey( 'pay_instructions', $event['properties'] );
		$this->assertArrayNotHasKey( 'coupon_discounts', $event['properties']['order'] );
	}

	public function test_un_dia_con_muchos_pedidos_sin_pagar_se_revisa_por_partes(): void {
		$product = $this->product();
		for ( $i = 0; $i < 55; $i++ ) {
			$this->unpaid(
				50 - intdiv( $i, 2 ),
				array(
					'product' => $product,
					'email'   => 'c' . $i . '@example.com',
				)
			);
		}
		PendingPayments::run();
		$this->assertCount( 50, $this->announced() );
		PendingPayments::run();
		$this->assertCount( 55, $this->announced() );
	}

	public function test_la_tarea_queda_programada(): void {
		Scheduler::ensure_recurring();
		$this->assertTrue( as_has_scheduled_action( Scheduler::PENDING, array(), Scheduler::GROUP ) );
	}

	public function test_el_pedido_informa_lo_que_cada_cupon_rebajo(): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'SALDO-AAAA1111' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 35000 );
		$coupon->save();
		// Productos por 20.000 y envío de 12.000: el cupón solo rebaja los productos.
		$order    = $this->order(
			array(
				'product' => $this->product( '20000' ),
				'qty'     => 1,
			)
		);
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Domicilio' );
		$shipping->set_total( '12000' );
		$order->add_item( $shipping );
		$order->apply_coupon( 'saldo-aaaa1111' );
		$order->save();
		$this->assertSame(
			array(
				array(
					'code'   => 'saldo-aaaa1111',
					'amount' => '20000.00',
				),
			),
			OrderPayload::from( $order )['coupon_discounts']
		);
	}

	public function test_un_pedido_pagado_que_se_despacha_no_vuelve_a_avisar_el_pago(): void {
		OrderCollector::register();
		$order = $this->order( array( 'status' => 'pending' ) );
		$order->update_status( 'processing' );
		add_filter( 'wc_order_statuses', static fn( array $s ): array => $s + array( 'wc-shipped' => 'Enviado' ) );
		$this->assertTrue( RemoteConfig::is_paid( 'shipped', 'wompi_pse' ) );
		$order->update_status( 'shipped' );
		$this->assertCount( 1, $this->outbox( 'order.paid' ) );
	}

	public function test_el_sitio_informa_sus_estados_y_metodos_de_pago_con_nombre(): void {
		$add          = static fn( array $s ): array => $s + array( 'wc-empacado' => 'Empacado' );
		add_filter( 'wc_order_statuses', $add );
		$cod          = WC()->payment_gateways()->payment_gateways()['cod'];
		$cod->enabled = 'yes';
		$cod->title   = 'Pagas al recibir';
		$found        = (array) Json::decode( Json::encode( Capabilities::detect() ) );
		remove_filter( 'wc_order_statuses', $add );
		$cod->enabled = 'no';
		$this->assertSame( 'Empacado', $found['order_statuses']['empacado'] );
		$this->assertArrayHasKey( 'processing', $found['order_statuses'] );
		$this->assertSame( 'Pagas al recibir', $found['payment_methods']['cod'] );
		$this->assertContains( 'cod', $found['gateways'], 'la lista de siempre sigue para un hub anterior' );
	}

	public function test_config_refresh_toma_ya_lo_que_el_dueno_cambio(): void {
		$this->assertTrue( RemoteConfig::is_paid( 'processing', 'nequi_manual' ) );
		$this->responder = static fn( array $req ): array => str_contains( $req['url'], '/v1/s/config' )
			? array(
				'status' => 200,
				'body'   => '{"settings":{"paid_statuses":["completed"],"offline_gateways":["nequi_manual"]}}',
			)
			: array(
				'status' => 404,
				'body'   => '{}',
			);
		$this->assertSame( array( 'refreshed' => true ), ( new ConfigRefresh() )->handle( array() ) );
		$this->assertFalse( RemoteConfig::is_paid( 'processing', 'nequi_manual' ) );
		$this->assertTrue( RemoteConfig::is_offline( 'nequi_manual' ) );
	}
}
