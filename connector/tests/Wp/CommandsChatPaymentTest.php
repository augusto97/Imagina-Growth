<?php
/**
 * `order.mark_paid` con WooCommerce real (hub 0.32.0, plugin 0.1.11).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Collectors\OrderCollector;
use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * «Confirmar pago» desde el chat: solo un pedido en espera o pendiente pasa a pagado, con su nota y su `order.paid`;
 * repetir no cambia nada y un pedido pagado, cancelado o reembolsado nunca se mueve.
 */
final class CommandsChatPaymentTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->connect();
		OrderCollector::register();
	}

	/**
	 * Ejecuta un comando firmado como el hub, cada vez con un `request_id` nuevo (como el hub).
	 *
	 * @param array<string, mixed> $args Argumentos.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function mark_paid( array $args ): array {
		$body    = (string) wp_json_encode(
			array(
				'command'    => 'order.mark_paid',
				'args'       => (object) $args,
				'request_id' => '01JP' . wp_generate_password( 22, false ),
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
	 * Las notas privadas del pedido, la más nueva primero.
	 *
	 * @param int $order_id Pedido.
	 * @return list<string>
	 */
	private function notes( int $order_id ): array {
		return array_values( array_map( static fn( $n ): string => (string) $n->content, wc_get_order_notes( array( 'order_id' => $order_id ) ) ) );
	}

	public function test_un_pedido_en_espera_pasa_a_procesando_con_la_nota_y_su_evento_de_pago(): void {
		$order = $this->order(
			array(
				'status'        => 'on-hold',
				'gateway'       => 'bacs',
				'gateway_title' => 'Transferencia bancaria',
			)
		);
		$note  = 'Pago confirmado desde el chat por Laura · comprobante de Bancolombia por $300.000 (ref. M123)';

		[ $status, $body ] = $this->mark_paid(
			array(
				'order_id' => (string) $order->get_id(),
				'note'     => $note,
			)
		);

		$this->assertSame( 200, $status );
		$this->assertSame( 'processing', $body['data']['status'] );
		$this->assertFalse( $body['data']['already'] );
		$this->assertSame( (string) $order->get_order_number(), $body['data']['number'] );
		$this->assertNotNull( $body['data']['paid_at'] );
		$fresh = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertNotSame( '', (string) $fresh->get_meta( 'igr_paid_from_chat' ) );
		$this->assertContains( $note, $this->notes( $order->get_id() ) );
		// El hub se entera por la ingesta de siempre: el pedido sale como pagado.
		$paid = array_values( array_filter( $this->outbox( 'order.paid' ), static fn( array $e ): bool => (string) ( $e['properties']['order']['order_id'] ?? '' ) === (string) $order->get_id() ) );
		$this->assertCount( 1, $paid );
		$this->assertContract( $this->outbox_raw( 'order.paid' ) );
	}

	public function test_un_pedido_pendiente_tambien_y_repetir_no_cambia_nada(): void {
		$order = $this->order( array( 'status' => 'pending' ) );

		[ $status ] = $this->mark_paid(
			array(
				'order_id'       => (string) $order->get_id(),
				'note'           => 'Pago confirmado desde el chat por Laura',
				'transaction_id' => 'M123-456',
			)
		);
		$this->assertSame( 200, $status );
		$this->assertSame( 'M123-456', wc_get_order( $order->get_id() )->get_transaction_id() );
		$notes = count( $this->notes( $order->get_id() ) );

		// Otro `request_id` (el hub manda uno nuevo en cada llamada): ya está pagado, no hay otra nota.
		[ $again, $body ] = $this->mark_paid(
			array(
				'order_id' => (string) $order->get_id(),
				'note'     => 'Pago confirmado desde el chat por Laura',
			)
		);
		$this->assertSame( 200, $again );
		$this->assertTrue( $body['data']['already'] );
		$this->assertSame( 'processing', $body['data']['status'] );
		$this->assertCount( $notes, $this->notes( $order->get_id() ) );
	}

	public function test_nunca_devuelve_un_pedido_pagado_ni_mueve_uno_cancelado(): void {
		$completed         = $this->order( array( 'status' => 'completed' ) );
		[ $status, $body ] = $this->mark_paid( array( 'order_id' => (string) $completed->get_id() ) );
		$this->assertSame( 200, $status );
		$this->assertTrue( $body['data']['already'] );
		$this->assertSame( 'completed', wc_get_order( $completed->get_id() )->get_status() );

		foreach ( array( 'cancelled', 'refunded', 'failed' ) as $state ) {
			$order              = $this->order( array( 'status' => $state ) );
			[ $code, $refused ] = $this->mark_paid( array( 'order_id' => (string) $order->get_id() ) );
			$this->assertSame( 409, $code, $state );
			$this->assertSame( 'not_payable', $refused['error']['code'], $state );
			$this->assertSame( $state, wc_get_order( $order->get_id() )->get_status(), $state );
		}
	}

	public function test_un_pedido_que_no_existe_o_un_id_invalido(): void {
		[ $missing, $body ] = $this->mark_paid( array( 'order_id' => '999999' ) );
		$this->assertSame( 404, $missing );
		$this->assertSame( 'not_found', $body['error']['code'] );

		[ $invalid ] = $this->mark_paid( array( 'order_id' => '12; DROP' ) );
		$this->assertSame( 422, $invalid );
	}
}
