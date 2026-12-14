<?php
/**
 * Pedidos desde el chat con WooCommerce real (hub 0.48.0, plugin 0.1.16): `order.prepay_offer`, `order.prepay_revert`,
 * `order.cancel` y `order.update_address`.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Collectors\OrderCollector;
use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Onsite\PrepayOffer;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Support\Shipping;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Cada comando cambia el pedido solo si no se despachó y está pendiente, en espera o procesando; el stock no se
 * mueve de más, repetir no duplica nada y los eventos de siempre salen por el outbox con el contrato.
 */
final class CommandsOrderActionsTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->connect();
		OrderCollector::register();
		PrepayOffer::register();
	}

	public function tear_down(): void {
		global $wp;
		if ( $wp instanceof \WP ) {
			unset( $wp->query_vars['order-pay'] );
		}
		remove_all_filters( 'igr_shipped_statuses' );
		remove_all_filters( 'wc_order_statuses' );
		parent::tear_down();
	}

	/**
	 * Ejecuta un comando firmado como el hub, cada vez con un `request_id` nuevo (como el hub).
	 *
	 * @param string               $command Comando.
	 * @param array<string, mixed> $args    Argumentos.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function command( string $command, array $args ): array {
		$body    = (string) wp_json_encode(
			array(
				'command'    => $command,
				'args'       => (object) $args,
				'request_id' => '01JQ' . wp_generate_password( 22, false ),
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
	 * Notas del pedido.
	 *
	 * @param int $order_id Pedido.
	 * @return list<string>
	 */
	private function notes( int $order_id ): array {
		return array_values( array_map( static fn( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ) );
	}

	/**
	 * Pedido contraentrega «Procesando» de 2 × $150.000 + $12.000 de envío ($312.000), como queda tras el checkout:
	 * WooCommerce ya descontó el stock (20 → 18).
	 *
	 * @param array<string, mixed> $args Ajustes del pedido.
	 */
	private function cod_order( array $args = array() ): \WC_Order {
		return $this->order(
			$args + array(
				'status'        => 'processing',
				'gateway'       => 'cod',
				'gateway_title' => 'Pago contra entrega',
				'shipping'      => true,
			)
		);
	}

	/**
	 * Stock actual de un producto.
	 *
	 * @param \WC_Order $order Pedido (su primer producto).
	 */
	private function stock( \WC_Order $order ): int {
		foreach ( $order->get_items() as $item ) {
			if ( $item instanceof \WC_Order_Item_Product ) {
				return (int) wc_get_product( $item->get_product_id() )->get_stock_quantity();
			}
		}
		return -1;
	}

	/**
	 * Agrega el estado «Enviado» (`wc-shipped`) de un plugin de envíos.
	 */
	private function register_shipped_status(): void {
		add_filter(
			'wc_order_statuses',
			static fn( array $statuses ): array => $statuses + array( 'wc-shipped' => 'Enviado' )
		);
	}

	public function test_la_oferta_deja_el_pedido_pendiente_sin_contraentrega_con_el_descuento_y_sin_devolver_stock(): void {
		$order = $this->cod_order();
		$id    = $order->get_id();
		$this->assertSame( 18, $this->stock( $order ), 'el checkout ya descontó el stock' );
		// Una contraentrega que pasa a «Procesando» sin la pasarela cargada (API REST, otro plugin) queda con fecha de
		// pago aunque nadie haya pagado: el comando no la usa para saber si está pagada.
		$order->set_date_paid( time() - HOUR_IN_SECONDS );
		$order->save();

		[ $status, $body ] = $this->command(
			'order.prepay_offer',
			array(
				'order_id'       => (string) $id,
				'discount_type'  => 'percent',
				'discount_value' => '5',
				'note'           => 'Laura le ofreció el 5 % por WhatsApp',
			)
		);

		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$data = $body['data'];
		$this->assertSame( (string) $id, $data['order_id'] );
		$this->assertSame( 'pending', $data['status'] );
		$this->assertSame( '15600.00', $data['discount'] );
		$this->assertSame( '296400.00', $data['total'] );
		$this->assertSame( 'COP', $data['currency'] );
		$this->assertFalse( $data['already'] );
		$this->assertStringContainsString( 'pay_for_order=true', $data['url'] );

		$fresh = wc_get_order( $id );
		$this->assertSame( 'pending', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_payment_method() );
		$this->assertNull( $fresh->get_date_paid(), 'la contraentrega no estaba pagada' );
		$this->assertSame( $data['url'], $fresh->get_checkout_payment_url() );
		$fees = array_values( $fresh->get_fees() );
		$this->assertCount( 1, $fees );
		$this->assertSame( 'Descuento por pago anticipado', $fees[0]->get_name() );
		$this->assertEqualsWithDelta( -15600.0, (float) $fees[0]->get_total(), 0.001 );
		$this->assertSame( 'none', $fees[0]->get_tax_status() );
		$this->assertEqualsWithDelta( 296400.0, (float) $fresh->get_total(), 0.001 );

		$offer = PrepayOffer::get( $fresh );
		$this->assertSame( 'open', $offer['state'] );
		$this->assertSame( 'processing', $offer['prev_status'] );
		$this->assertSame( 'cod', $offer['method'] );
		$this->assertSame( 'Pago contra entrega', $offer['method_title'] );
		$this->assertSame( (string) $fees[0]->get_id(), $offer['fee_id'] );
		$this->assertSame( '15600.00', $offer['discount'] );
		$this->assertNotNull( $offer['prev_paid_at'] );

		// El stock sigue descontado (WooCommerce lo devuelve al pasar a «Pendiente de pago»; aquí no).
		$this->assertSame( 18, $this->stock( $fresh ) );
		$this->assertTrue( (bool) $fresh->get_data_store()->get_stock_reduced( $id ) );
		$this->assertSame( 10, has_action( 'woocommerce_order_status_pending', 'wc_maybe_increase_stock_levels' ), 'el hook de WooCommerce vuelve a su lugar' );

		$notes = $this->notes( $id );
		$this->assertStringContainsString( 'pago anticipado', $notes[0] );
		$this->assertStringContainsString( 'Laura le ofreció el 5 %', $notes[0] );

		// El cambio de estado sale por el outbox con el contrato (sin método de pago).
		$this->assertContract( $this->outbox_raw( 'order.status_changed' ) );

		// Repetir (otro `request_id`): la misma oferta, sin otro descuento ni otra nota.
		[ $again, $repeat ] = $this->command(
			'order.prepay_offer',
			array(
				'order_id'       => (string) $id,
				'discount_type'  => 'percent',
				'discount_value' => '5',
			)
		);
		$this->assertSame( 200, $again );
		$this->assertTrue( $repeat['data']['already'] );
		$this->assertSame( $data['url'], $repeat['data']['url'] );
		$this->assertSame( '296400.00', $repeat['data']['total'] );
		$this->assertCount( 1, wc_get_order( $id )->get_fees() );
		$this->assertCount( count( $notes ), $this->notes( $id ) );
	}

	public function test_descuento_fijo_sin_descuento_y_argumentos_invalidos(): void {
		$order             = $this->cod_order();
		[ $status, $body ] = $this->command(
			'order.prepay_offer',
			array(
				'order_id'       => (string) $order->get_id(),
				'discount_type'  => 'fixed',
				'discount_value' => '20000',
				'label'          => 'Ahorro por pagar ya',
			)
		);
		$this->assertSame( 200, $status );
		$this->assertSame( '20000.00', $body['data']['discount'] );
		$this->assertSame( '292000.00', $body['data']['total'] );
		$this->assertSame( 'Ahorro por pagar ya', array_values( wc_get_order( $order->get_id() )->get_fees() )[0]->get_name() );

		$plain             = $this->cod_order();
		[ $status, $body ] = $this->command(
			'order.prepay_offer',
			array(
				'order_id'      => (string) $plain->get_id(),
				'discount_type' => 'none',
			)
		);
		$this->assertSame( 200, $status );
		$this->assertSame( '0.00', $body['data']['discount'] );
		$this->assertSame( '312000.00', $body['data']['total'] );
		$this->assertCount( 0, wc_get_order( $plain->get_id() )->get_fees() );

		$other = $this->cod_order();
		foreach (
			array(
				array( 'percent', '0' ),
				array( 'percent', '30.5' ),
				array( 'percent', null ),
				array( 'fixed', '312000' ),
				array( 'fixed', '0' ),
				array( 'otro', '5' ),
				array( 'percent', '5%' ),
			) as [ $type, $value ]
		) {
			$args = array(
				'order_id'      => (string) $other->get_id(),
				'discount_type' => $type,
			);
			if ( null !== $value ) {
				$args['discount_value'] = $value;
			}
			[ $code, $refused ] = $this->command( 'order.prepay_offer', $args );
			$this->assertSame( 422, $code, $type . ' ' . $value );
			$this->assertSame( 'invalid_args', $refused['error']['code'] );
		}
		$this->assertSame( 'processing', wc_get_order( $other->get_id() )->get_status(), 'un argumento inválido no toca el pedido' );
	}

	public function test_la_oferta_se_niega_si_no_es_contraentrega_ya_se_pago_se_despacho_o_esta_en_otro_estado(): void {
		$card         = $this->order( array( 'status' => 'pending' ) );
		[ $code, $b ] = $this->command( 'order.prepay_offer', $this->offer_args( $card ) );
		$this->assertSame( array( 409, 'not_cod' ), array( $code, $b['error']['code'] ) );

		// Contraentrega confirmada como pagada desde el chat (`order.mark_paid`) o con una transacción registrada.
		$confirmed = $this->cod_order();
		$confirmed->update_meta_data( 'igr_paid_from_chat', gmdate( 'c' ) );
		$confirmed->save();
		$with_tx = $this->cod_order();
		$with_tx->set_transaction_id( 'NEQUI-123' );
		$with_tx->save();
		foreach ( array( $confirmed, $with_tx ) as $paid ) {
			[ $code, $b ] = $this->command( 'order.prepay_offer', $this->offer_args( $paid ) );
			$this->assertSame( array( 409, 'paid' ), array( $code, $b['error']['code'] ) );
		}

		// Despachado por estado (un plugin de envíos) y por guía.
		$this->register_shipped_status();
		$shipped = $this->cod_order( array( 'status' => 'shipped' ) );
		$this->assertSame( 'shipped', $shipped->get_status() );
		$tracked = $this->cod_order();
		$tracked->update_meta_data(
			'_wc_shipment_tracking_items',
			array(
				array(
					'tracking_provider' => 'servientrega',
					'tracking_number'   => 'SV123456',
				),
			)
		);
		$tracked->save();
		foreach ( array( $shipped, $tracked ) as $out ) {
			[ $code, $b ] = $this->command( 'order.prepay_offer', $this->offer_args( $out ) );
			$this->assertSame( array( 409, 'shipped' ), array( $code, $b['error']['code'] ), $out->get_status() );
			$this->assertSame( $out->get_status(), wc_get_order( $out->get_id() )->get_status() );
		}

		// Otro estado: fallido.
		$failed       = $this->cod_order( array( 'status' => 'failed' ) );
		[ $code, $b ] = $this->command( 'order.prepay_offer', $this->offer_args( $failed ) );
		$this->assertSame( array( 409, 'not_allowed' ), array( $code, $b['error']['code'] ) );
		$this->assertStringContainsString( wc_get_order_status_name( 'failed' ), $b['error']['message'] );

		// No existe o el ID no es válido.
		[ $code, $b ] = $this->command( 'order.prepay_offer', array( 'order_id' => '999999' ) + $this->offer_args( $card ) );
		$this->assertSame( array( 404, 'not_found' ), array( $code, $b['error']['code'] ) );
		[ $code ] = $this->command( 'order.prepay_offer', array( 'order_id' => '12; DROP' ) + $this->offer_args( $card ) );
		$this->assertSame( 422, $code );
	}

	/**
	 * Argumentos de una oferta del 5 %.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<string, string>
	 */
	private function offer_args( \WC_Order $order ): array {
		return array(
			'order_id'       => (string) $order->get_id(),
			'discount_type'  => 'percent',
			'discount_value' => '5',
		);
	}

	public function test_la_pagina_de_pago_no_ofrece_contraentrega_con_la_oferta_abierta_ni_woocommerce_la_cancela_por_tiempo(): void {
		$order = $this->cod_order();
		$plain = $this->cod_order( array( 'status' => 'pending' ) );
		$this->command( 'order.prepay_offer', $this->offer_args( $order ) );

		global $wp;
		$var      = WC()->query->get_query_vars()['order-pay'];
		$gateways = static fn(): array => array(
			'cod'  => new \WC_Gateway_COD(),
			'bacs' => new \WC_Gateway_BACS(),
		);

		$wp->query_vars[ $var ] = (string) $order->get_id();
		$available              = apply_filters( 'woocommerce_available_payment_gateways', $gateways() );
		$this->assertArrayNotHasKey( 'cod', $available );
		$this->assertArrayHasKey( 'bacs', $available );

		// Un pedido sin la oferta (o fuera de la página de pago) conserva la contraentrega.
		$wp->query_vars[ $var ] = (string) $plain->get_id();
		$this->assertArrayHasKey( 'cod', apply_filters( 'woocommerce_available_payment_gateways', $gateways() ) );
		unset( $wp->query_vars[ $var ] );
		$this->assertArrayHasKey( 'cod', apply_filters( 'woocommerce_available_payment_gateways', $gateways() ) );

		// El tiempo de reserva del stock no cancela el pedido con la oferta abierta (era un pedido confirmado).
		$this->assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( $order->get_id() ) ) );
		$this->assertTrue( apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( $plain->get_id() ) ) );
	}

	public function test_revertir_devuelve_el_pedido_como_estaba_sin_descontar_otra_vez_el_stock(): void {
		$order  = $this->cod_order();
		$id     = $order->get_id();
		$before = time() - HOUR_IN_SECONDS;
		$order->set_date_paid( $before );
		$order->save();
		$this->command( 'order.prepay_offer', $this->offer_args( $order ) );
		$this->assertSame( 18, $this->stock( $order ) );
		reset_phpmailer_instance();

		[ $status, $body ] = $this->command( 'order.prepay_revert', array( 'order_id' => (string) $id ) );

		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$this->assertSame(
			array(
				'order_id'     => (string) $id,
				'number'       => (string) $order->get_order_number(),
				'status'       => 'processing',
				'total'        => '312000.00',
				'reverted'     => true,
				'already_paid' => false,
			),
			$body['data']
		);
		$fresh = wc_get_order( $id );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'cod', $fresh->get_payment_method() );
		$this->assertSame( 'Pago contra entrega', $fresh->get_payment_method_title() );
		$this->assertCount( 0, $fresh->get_fees() );
		$this->assertEqualsWithDelta( 312000.0, (float) $fresh->get_total(), 0.001 );
		$this->assertSame( $before, $fresh->get_date_paid()->getTimestamp(), 'la fecha que tenía antes de la oferta' );
		// WooCommerce ve que el pedido ya había descontado el stock: no lo descuenta otra vez.
		$this->assertSame( 18, $this->stock( $fresh ) );
		$this->assertTrue( (bool) $fresh->get_data_store()->get_stock_reduced( $id ) );
		$this->assertSame( 'reverted', PrepayOffer::get( $fresh )['state'] );
		$this->assertNotEmpty( PrepayOffer::get( $fresh )['reverted_at'] );
		$this->assertStringContainsString( 'contraentrega', $this->notes( $id )[0] );
		// Volver a «Procesando» no es un pedido nuevo: ni el cliente ni la tienda reciben otro correo.
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );

		// Sin una oferta abierta.
		[ $code, $b ] = $this->command( 'order.prepay_revert', array( 'order_id' => (string) $id ) );
		$this->assertSame( array( 409, 'not_open' ), array( $code, $b['error']['code'] ) );
		$never        = $this->cod_order();
		[ $code, $b ] = $this->command( 'order.prepay_revert', array( 'order_id' => (string) $never->get_id() ) );
		$this->assertSame( array( 409, 'not_open' ), array( $code, $b['error']['code'] ) );

		// Ofrecer otra vez después de revertir funciona (el pedido volvió a ser contraentrega).
		[ $again, $offer ] = $this->command( 'order.prepay_offer', $this->offer_args( $fresh ) );
		$this->assertSame( 200, $again );
		$this->assertFalse( $offer['data']['already'] );
		$this->assertCount( 1, wc_get_order( $id )->get_fees() );
	}

	public function test_pagar_la_oferta_la_cierra_y_revertir_despues_no_toca_el_pedido(): void {
		$order = $this->cod_order();
		$id    = $order->get_id();
		$this->command( 'order.prepay_offer', $this->offer_args( $order ) );

		// El cliente paga con una pasarela en la página de pago.
		$paying = wc_get_order( $id );
		$paying->set_payment_method( 'bacs' );
		$paying->set_payment_method_title( 'Transferencia' );
		$paying->save();
		$this->assertTrue( wc_get_order( $id )->payment_complete( 'WOMPI-777' ) );

		$fresh = wc_get_order( $id );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 18, $this->stock( $fresh ), 'pagar no descuenta otra vez el stock' );
		$offer = PrepayOffer::get( $fresh );
		$this->assertSame( 'paid', $offer['state'] );
		$this->assertNotEmpty( $offer['paid_at'] );
		// El pago sale como cualquier otro.
		$paid = array_values( array_filter( $this->outbox( 'order.paid' ), static fn( array $e ): bool => (string) ( $e['properties']['order']['order_id'] ?? '' ) === (string) $id ) );
		$this->assertCount( 1, $paid );
		$this->assertContract( $this->outbox_raw( 'order.paid' ) );

		[ $status, $body ] = $this->command( 'order.prepay_revert', array( 'order_id' => (string) $id ) );
		$this->assertSame( 200, $status );
		$this->assertTrue( $body['data']['already_paid'] );
		$this->assertFalse( $body['data']['reverted'] );
		$this->assertSame( 'processing', $body['data']['status'] );
		$this->assertSame( '296400.00', $body['data']['total'] );
		$this->assertSame( 'bacs', wc_get_order( $id )->get_payment_method() );

		// Ofrecer otra vez un pedido ya pagado por la pasarela: no es contraentrega.
		[ $code, $b ] = $this->command( 'order.prepay_offer', $this->offer_args( $fresh ) );
		$this->assertSame( array( 409, 'not_cod' ), array( $code, $b['error']['code'] ) );
	}

	public function test_revertir_un_pedido_que_se_cancelo_solo_cierra_la_oferta(): void {
		$order = $this->cod_order();
		$id    = $order->get_id();
		$this->command( 'order.prepay_offer', $this->offer_args( $order ) );
		[ $cancelled ] = $this->command( 'order.cancel', array( 'order_id' => (string) $id ) );
		$this->assertSame( 200, $cancelled );
		$this->assertSame( 20, $this->stock( $order ), 'al cancelar, WooCommerce devuelve el stock que seguía descontado' );

		[ $status, $body ] = $this->command( 'order.prepay_revert', array( 'order_id' => (string) $id ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'cancelled', $body['data']['status'] );
		$this->assertFalse( $body['data']['reverted'] );
		$this->assertFalse( $body['data']['already_paid'] );
		$fresh = wc_get_order( $id );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( 'closed', PrepayOffer::get( $fresh )['state'] );
		$this->assertSame( 20, $this->stock( $fresh ) );
	}

	public function test_cancelar_un_pedido_sin_pagar_devuelve_el_stock_y_repetir_no_cambia_nada(): void {
		$order = $this->cod_order();
		$id    = $order->get_id();

		[ $status, $body ] = $this->command(
			'order.cancel',
			array(
				'order_id' => (string) $id,
				'reason'   => 'Ya no lo necesita',
			)
		);

		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$this->assertSame( 'cancelled', $body['data']['status'] );
		$this->assertSame( wc_get_order_status_name( 'cancelled' ), $body['data']['status_label'] );
		$this->assertFalse( $body['data']['already'] );
		$this->assertSame( 'cancelled', wc_get_order( $id )->get_status() );
		$this->assertSame( 20, $this->stock( $order ), 'WooCommerce devuelve el stock' );
		$notes = $this->notes( $id );
		$this->assertStringContainsString( 'Ya no lo necesita', implode( "\n", $notes ) );
		$this->assertContract( $this->outbox_raw( 'order.cancelled' ) );

		[ $again, $repeat ] = $this->command( 'order.cancel', array( 'order_id' => (string) $id ) );
		$this->assertSame( 200, $again );
		$this->assertTrue( $repeat['data']['already'] );
		$this->assertCount( count( $notes ), $this->notes( $id ) );
		$this->assertSame( 20, $this->stock( $order ) );

		// Un pedido pendiente de una pasarela (sin pagar) también.
		$pending           = $this->order( array( 'status' => 'pending' ) );
		[ $status, $body ] = $this->command( 'order.cancel', array( 'order_id' => (string) $pending->get_id() ) );
		$this->assertSame( 200, $status );
		$this->assertSame( 'cancelled', $body['data']['status'] );
	}

	public function test_cancelar_se_niega_si_esta_pagado_despachado_o_en_otro_estado(): void {
		// Pagado por una pasarela.
		$paid = $this->order( array( 'status' => 'processing' ) );
		$this->assertNotNull( wc_get_order( $paid->get_id() )->get_date_paid() );
		[ $code, $b ] = $this->command( 'order.cancel', array( 'order_id' => (string) $paid->get_id() ) );
		$this->assertSame( array( 409, 'paid' ), array( $code, $b['error']['code'] ) );
		$this->assertStringContainsString( 'devuelve el dinero', $b['error']['message'] );
		$this->assertSame( 'processing', wc_get_order( $paid->get_id() )->get_status() );

		// Contraentrega despachada: por estado y por guía (de AfterShip).
		$this->register_shipped_status();
		$shipped = $this->cod_order( array( 'status' => 'shipped' ) );
		$tracked = $this->order(
			array(
				'status'  => 'on-hold',
				'gateway' => 'bacs',
			)
		);
		$tracked->update_meta_data( '_aftership_tracking_number', 'IR-998877' );
		$tracked->save();
		foreach ( array( $shipped, $tracked ) as $out ) {
			[ $code, $b ] = $this->command( 'order.cancel', array( 'order_id' => (string) $out->get_id() ) );
			$this->assertSame( array( 409, 'shipped' ), array( $code, $b['error']['code'] ), $out->get_status() );
		}
		// Un estado que el sitio agrega con el filtro también cuenta como despachado.
		add_filter( 'igr_shipped_statuses', static fn( array $s ): array => array_merge( $s, array( 'on-hold' ) ) );
		$held         = $this->order(
			array(
				'status'  => 'on-hold',
				'gateway' => 'bacs',
			)
		);
		[ $code, $b ] = $this->command( 'order.cancel', array( 'order_id' => (string) $held->get_id() ) );
		$this->assertSame( array( 409, 'shipped' ), array( $code, $b['error']['code'] ) );
		remove_all_filters( 'igr_shipped_statuses' );

		// Otro estado.
		$failed       = $this->order( array( 'status' => 'failed' ) );
		[ $code, $b ] = $this->command( 'order.cancel', array( 'order_id' => (string) $failed->get_id() ) );
		$this->assertSame( array( 409, 'not_allowed' ), array( $code, $b['error']['code'] ) );
		$this->assertSame( 'failed', wc_get_order( $failed->get_id() )->get_status() );

		// El motivo tiene un tope.
		$long     = $this->cod_order();
		[ $code ] = $this->command(
			'order.cancel',
			array(
				'order_id' => (string) $long->get_id(),
				'reason'   => str_repeat( 'a', 201 ),
			)
		);
		$this->assertSame( 422, $code );
	}

	public function test_cambiar_la_direccion_de_envio_deja_la_anterior_en_la_nota(): void {
		$order = $this->cod_order();
		$id    = $order->get_id();
		$order->set_shipping_address_1( 'Calle 10 # 5-20' );
		$order->set_shipping_address_2( 'Casa 4' );
		$order->save();

		[ $status, $body ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $id,
				'address'  => array(
					'address_1' => 'Carrera 23 # 65-10',
					'address_2' => 'Apto 301',
					'city'      => 'Manizales',
					'state'     => 'caldas',
					'phone'     => '300 765 4321',
				),
				'note'     => 'Lo pidió por WhatsApp',
			)
		);

		$this->assertSame( 200, $status, (string) wp_json_encode( $body ) );
		$this->assertTrue( $body['data']['changed'] );
		$this->assertSame( 'Carrera 23 # 65-10, Apto 301, Manizales, Caldas', $body['data']['address'] );
		$fresh = wc_get_order( $id );
		$this->assertSame( 'Carrera 23 # 65-10', $fresh->get_shipping_address_1() );
		$this->assertSame( 'Apto 301', $fresh->get_shipping_address_2() );
		$this->assertSame( 'CO-CAL', $fresh->get_shipping_state(), 'el nombre del departamento se guarda como el código de WooCommerce' );
		$this->assertSame( 'CO', $fresh->get_shipping_country() );
		$this->assertSame( '300 765 4321', $fresh->get_shipping_phone() );
		$this->assertSame( 'Ana', $fresh->get_shipping_first_name(), 'sin nombre de envío toma el de facturación' );
		$this->assertSame( 'Ruiz', $fresh->get_shipping_last_name() );
		$this->assertSame( '', $fresh->get_billing_address_1(), 'la de facturación no cambia' );
		$note = $this->notes( $id )[0];
		$this->assertStringContainsString( 'Antes: Calle 10 # 5-20, Casa 4, Manizales, Caldas', $note );
		$this->assertStringContainsString( 'no se recalculó', $note );
		$this->assertStringContainsString( 'Lo pidió por WhatsApp', $note );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertEqualsWithDelta( 312000.0, (float) $fresh->get_total(), 0.001, 'el envío no se recalcula' );

		// La misma dirección: nada que cambiar, sin otra nota.
		$notes             = count( $this->notes( $id ) );
		[ $status, $same ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $id,
				'address'  => array(
					'address_1' => 'Carrera 23 # 65-10',
					'address_2' => 'Apto 301',
					'city'      => 'Manizales',
					'state'     => 'CO-CAL',
				),
			)
		);
		$this->assertSame( 200, $status );
		$this->assertFalse( $same['data']['changed'] );
		$this->assertCount( $notes, $this->notes( $id ) );

		// Una dirección nueva sin `address_2` no arrastra el apartamento de la anterior.
		[ , $moved ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $id,
				'address'  => array(
					'address_1' => 'Avenida Santander # 50-12',
					'city'      => 'Manizales',
				),
			)
		);
		$this->assertTrue( $moved['data']['changed'] );
		$this->assertSame( '', wc_get_order( $id )->get_shipping_address_2() );
		$this->assertSame( 'CO-CAL', wc_get_order( $id )->get_shipping_state(), 'el departamento se conserva si no viene' );
	}

	public function test_la_direccion_se_valida_y_no_cambia_si_el_pedido_salio(): void {
		$order = $this->cod_order();
		foreach (
			array(
				array( 'city' => 'Manizales' ),
				array( 'address_1' => 'Carrera 23 # 65-10' ),
				array(
					'address_1' => 'Carrera 23 # 65-10',
					'city'      => 'Manizales',
					'country'   => 'Colombia',
				),
				array(
					'address_1' => 'Carrera 23 # 65-10',
					'city'      => 'Manizales',
					'postcode'  => str_repeat( '1', 21 ),
				),
				array(
					'address_1' => 'Carrera 23 # 65-10',
					'city'      => 'Manizales',
					'phone'     => 'llámame',
				),
				array( 'Carrera 23', 'Manizales' ),
			) as $i => $address
		) {
			[ $code, $b ] = $this->command(
				'order.update_address',
				array(
					'order_id' => (string) $order->get_id(),
					'address'  => $address,
				)
			);
			$this->assertSame( 422, $code, (string) $i );
			$this->assertSame( 'invalid_args', $b['error']['code'] );
		}
		[ $code ] = $this->command( 'order.update_address', array( 'order_id' => (string) $order->get_id() ) );
		$this->assertSame( 422, $code );

		$valid = array(
			'address_1' => 'Carrera 23 # 65-10',
			'city'      => 'Manizales',
		);
		$order->update_meta_data( 'ywot_tracking_code', 'ENV-55' );
		$order->save();
		$this->assertTrue( Shipping::dispatched( wc_get_order( $order->get_id() ) ) );
		[ $code, $b ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $order->get_id(),
				'address'  => $valid,
			)
		);
		$this->assertSame( array( 409, 'shipped' ), array( $code, $b['error']['code'] ) );

		$completed    = $this->order( array( 'status' => 'completed' ) );
		[ $code, $b ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $completed->get_id(),
				'address'  => $valid,
			)
		);
		$this->assertSame( array( 409, 'shipped' ), array( $code, $b['error']['code'] ) );

		$cancelled    = $this->order( array( 'status' => 'cancelled' ) );
		[ $code, $b ] = $this->command(
			'order.update_address',
			array(
				'order_id' => (string) $cancelled->get_id(),
				'address'  => $valid,
			)
		);
		$this->assertSame( array( 409, 'not_allowed' ), array( $code, $b['error']['code'] ) );
		$this->assertSame( '', wc_get_order( $cancelled->get_id() )->get_shipping_address_1() );

		// Una meta de guía vacía no cuenta como despachado.
		$empty = $this->cod_order();
		$empty->update_meta_data( '_tracking_number', '  ' );
		$empty->update_meta_data( '_wc_shipment_tracking_items', array() );
		$empty->save();
		$this->assertFalse( Shipping::dispatched( wc_get_order( $empty->get_id() ) ) );
	}
}
