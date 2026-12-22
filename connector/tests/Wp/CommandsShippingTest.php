<?php
/**
 * El envío dentro del enlace de pago del chat (hub 0.80.0), con WooCommerce real.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * `shipping.quote` y `order.create_payment_link` con `shipping`: la tarifa y el total son los de la tienda.
 */
final class CommandsShippingTest extends WpTestCase {

	private int $flat = 0;

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->connect();
		update_option( 'woocommerce_default_country', 'CO:CO-DC' );
		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Caldas' );
		$zone->add_location( 'CO:CO-CAL', 'state' );
		$zone->save();
		$this->flat = $this->method(
			$zone,
			'flat_rate',
			array(
				'title'      => 'Transportadora',
				'cost'       => '12000',
				'tax_status' => 'taxable',
			)
		);
		$this->method(
			$zone,
			'local_pickup',
			array(
				'title' => 'Recoger en tienda',
				'cost'  => '0',
			)
		);
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		WC()->shipping()->reset_shipping();
	}

	/**
	 * Una forma de envío en la zona, con sus ajustes.
	 *
	 * @param \WC_Shipping_Zone     $zone     Zona.
	 * @param string                $type     Tipo.
	 * @param array<string, string> $settings Ajustes.
	 */
	private function method( \WC_Shipping_Zone $zone, string $type, array $settings ): int {
		$id = $zone->add_shipping_method( $type );
		update_option( "woocommerce_{$type}_{$id}_settings", $settings );
		return $id;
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
	 * Un ítem del carrito del chat.
	 *
	 * @param \WC_Product $product Producto.
	 * @param int         $qty     Cantidad.
	 * @return array{product_id: string, qty: int}
	 */
	private static function item( \WC_Product $product, int $qty = 1 ): array {
		return array(
			'product_id' => (string) $product->get_id(),
			'qty'        => $qty,
		);
	}

	private function orders(): int {
		return count( wc_get_orders( array( 'limit' => -1 ) ) );
	}

	public function test_sin_departamento_dice_que_falta_y_trae_la_lista_de_la_tienda(): void {
		$items             = array( self::item( $this->product( '150000' ) ) );
		[ $status, $body ] = $this->run_command( 'shipping.quote', array( 'items' => $items ) );
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$data = $body['data'];
		$this->assertTrue( $data['needs_shipping'] );
		$this->assertSame( 'CO', $data['country'] );
		$this->assertContains( 'state', $data['missing'] );
		$this->assertSame( array(), $data['rates'] );
		$this->assertContains(
			array(
				'code' => 'CO-CAL',
				'name' => 'Caldas',
			),
			$data['states']
		);
		$this->assertTrue( $data['fields']['state']['required'] );

		// Un departamento que la tienda no reconoce no da la tarifa de otra zona.
		[ , $body ] = $this->run_command(
			'shipping.quote',
			array(
				'items'   => $items,
				'address' => array(
					'state' => 'Narnia',
					'city'  => 'Manizales',
				),
			)
		);
		$this->assertContains( 'state', $body['data']['missing'] );
	}

	public function test_trae_las_tarifas_de_la_zona_con_el_total_y_no_deja_nada(): void {
		global $wpdb;
		$product           = $this->product( '150000' );
		$sessions          = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$before            = $this->orders();
		[ $status, $body ] = $this->run_command(
			'shipping.quote',
			array(
				'items'   => array( self::item( $product, 2 ) ),
				'address' => array(
					'state' => 'caldas',
					'city'  => 'Manizales',
				),
			)
		);
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$this->assertSame( 'CO-CAL', $body['data']['state'] );
		$this->assertSame( array(), $body['data']['missing'] );
		$rates = array_column( $body['data']['rates'], null, 'id' );
		$this->assertSame(
			array(
				'id'    => 'flat_rate:' . $this->flat,
				'label' => 'Transportadora',
				'cost'  => '12000.00',
				'total' => '312000.00',
			),
			$rates[ 'flat_rate:' . $this->flat ]
		);
		$this->assertCount( 2, $rates );
		$this->assertSame( '300000.00', $body['data']['rates'][1]['total'] );

		$this->assertCount( $before, wc_get_orders( array( 'limit' => -1 ) ) );
		$this->assertTrue( WC()->cart->is_empty() );
		WC()->session->save_data();
		$this->assertSame( $sessions, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_sessions" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), array_filter( $this->outbox(), static fn( array $e ): bool => str_starts_with( $e['event'], 'cart.' ) ), 'no es un carrito de un cliente' );
	}

	public function test_el_pedido_cobra_el_envio_y_los_impuestos_que_calcula_la_tienda(): void {
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		$tax         = \WC_Tax::_insert_tax_rate(
			array(
				'tax_rate_country'  => 'CO',
				'tax_rate_state'    => '',
				'tax_rate'          => '19.0000',
				'tax_rate_name'     => 'IVA',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 1,
				'tax_rate_class'    => '',
			)
		);
		$items       = array( self::item( $this->product( '100000' ), 1 ) );
		$address     = array(
			'country'   => 'CO',
			'state'     => 'CO-CAL',
			'city'      => 'Manizales',
			'address_1' => 'Carrera 23 # 65-10',
			'address_2' => 'Apto 301',
		);
		[ , $quote ] = $this->run_command(
			'shipping.quote',
			array(
				'items'   => $items,
				'address' => $address,
			)
		);
		$rate        = array_column( $quote['data']['rates'], null, 'id' )[ 'flat_rate:' . $this->flat ];
		$this->assertSame( array( '14280.00', '133280.00' ), array( $rate['cost'], $rate['total'] ) );

		[ $status, $body ] = $this->run_command(
			'order.create_payment_link',
			array(
				'items'    => $items,
				'billing'  => array(
					'email'      => 'ana@example.com',
					'phone'      => '+573001234567',
					'first_name' => 'Ana',
					'last_name'  => 'Ruiz',
				),
				'shipping' => array(
					'address' => $address,
					'rate_id' => $rate['id'],
					'total'   => $rate['total'],
				),
			)
		);
		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$data = $body['data'];
		$this->assertSame( array( '133280.00', '14280.00', '119000.00', 'Transportadora' ), array( $data['total'], $data['shipping_total'], $data['items_total'], $data['shipping_label'] ) );
		$order = wc_get_order( (int) $data['order_id'] );
		$this->assertInstanceOf( \WC_Order::class, $order );
		$this->assertSame( 133280.0, (float) $order->get_total() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'imagina-growth', $order->get_created_via() );
		$this->assertSame( '1', $order->get_meta( 'igr_payment_link' ) );
		$this->assertSame( 'flat_rate', current( $order->get_items( 'shipping' ) )->get_method_id() );
		$this->assertSame( array( 'Carrera 23 # 65-10', 'Manizales', 'CO-CAL', 'CO', 'Ana' ), array( $order->get_shipping_address_1(), $order->get_shipping_city(), $order->get_shipping_state(), $order->get_shipping_country(), $order->get_shipping_first_name() ) );
		$this->assertSame( 'Carrera 23 # 65-10', $order->get_billing_address_1() );
		$this->assertSame( 'ana@example.com', $order->get_billing_email() );
		$this->assertStringContainsString( 'order-pay', $data['url'] );
		// Volver a calcular en WooCommerce da lo mismo.
		$this->assertSame( 133280.0, (float) $order->calculate_totals() );
		\WC_Tax::_delete_tax_rate( $tax );
	}

	public function test_si_la_tarifa_o_el_total_cambiaron_no_crea_el_pedido(): void {
		$items   = array( self::item( $this->product( '150000' ) ) );
		$address = array(
			'state'     => 'CO-CAL',
			'city'      => 'Manizales',
			'address_1' => 'Carrera 23 # 65-10',
		);
		$before  = $this->orders();
		$send    = fn( array $shipping ): array => $this->run_command(
			'order.create_payment_link',
			array(
				'items'    => $items,
				'shipping' => $shipping,
			)
		);

		[ $s1, $b1 ] = $send(
			array(
				'address' => $address,
				'rate_id' => 'flat_rate:' . $this->flat,
				'total'   => '150000.00',
			)
		);
		$this->assertSame( array( 409, 'total_changed' ), array( $s1, $b1['error']['code'] ) );
		[ $s2, $b2 ] = $send(
			array(
				'address' => $address,
				'rate_id' => 'flat_rate:9999',
				'total'   => '162000.00',
			)
		);
		$this->assertSame( array( 409, 'shipping_unavailable' ), array( $s2, $b2['error']['code'] ) );
		[ $s3, $b3 ] = $send(
			array(
				'address' => array(
					'state' => 'CO-CAL',
					'city'  => 'Manizales',
				),
				'rate_id' => 'flat_rate:' . $this->flat,
				'total'   => '162000.00',
			)
		);
		$this->assertSame( array( 422, 'invalid_args' ), array( $s3, $b3['error']['code'] ), 'sin la calle no hay a dónde enviar' );
		$this->assertSame( $before, $this->orders() );
	}

	public function test_un_servicio_no_pide_envio(): void {
		$service = $this->product( '80000' );
		$service->set_virtual( true );
		$service->save();
		[ $status, $body ] = $this->run_command(
			'shipping.quote',
			array(
				'items'   => array( self::item( $service ) ),
				'address' => array(
					'state' => 'CO-CAL',
					'city'  => 'Manizales',
				),
			)
		);
		$this->assertSame( 200, $status );
		$this->assertFalse( $body['data']['needs_shipping'] );
		$this->assertSame( array(), $body['data']['rates'] );
	}
}
