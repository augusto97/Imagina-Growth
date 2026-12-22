<?php
/**
 * Cupón solo para la primera compra (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Onsite\FirstPurchaseCoupon;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * El hub marca el cupón con `first_purchase_only`; la tienda lo rechaza cuando el correo de facturación ya tiene un pedido
 * pagado. Un cupón sin la marca vale para todos.
 */
final class FirstPurchaseCouponTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		FirstPurchaseCoupon::reset();
		FirstPurchaseCoupon::register(); // Lo registra `Plugin::boot` con el sitio conectado.
	}

	public function tear_down(): void {
		WC()->cart->remove_coupons();
		WC()->cart->empty_cart();
		WC()->customer->set_billing_email( '' );
		wc_clear_notices();
		parent::tear_down();
	}

	private function coupon( string $code, bool $first ): \WC_Coupon {
		$args = array(
			'code'   => $code,
			'kind'   => 'percent',
			'amount' => '10',
		);
		( new CouponCreate() )->handle( $first ? $args + array( 'first_purchase_only' => true ) : $args );
		return new \WC_Coupon( $code );
	}

	public function test_no_vale_para_un_correo_que_ya_compro(): void {
		$old = $this->order( array( 'email' => 'ana@example.com' ) );
		$old->set_status( 'completed' );
		$old->save();
		$this->order( array( 'email' => 'eva@example.com' ) ); // Sin pagar: todavía es su primera compra.
		$first = $this->coupon( 'BIENVENIDA-1AAA', true );
		$any   = $this->coupon( 'REGALO-2BBB', false );
		WC()->cart->add_to_cart( $this->product( '120000' )->get_id(), 1 );

		// Un invitado sin correo todavía lo puede aplicar en el carrito.
		$this->assertTrue( $first->is_valid() );

		WC()->customer->set_billing_email( 'eva@example.com' );
		$this->assertTrue( $first->is_valid() );

		WC()->customer->set_billing_email( 'Ana@example.com' );
		$this->assertFalse( $first->is_valid() );
		$this->assertStringContainsString( 'solo para la primera compra', $first->get_error_message() );
		$this->assertTrue( $any->is_valid() );
	}

	public function test_no_vale_para_una_cuenta_que_ya_compro(): void {
		$user = self::factory()->user->create( array( 'role' => 'customer' ) );
		$old  = $this->order(
			array(
				'email'    => 'otro@example.com',
				'customer' => $user,
			)
		);
		$old->set_status( 'processing' );
		$old->save();
		$first = $this->coupon( 'BIENVENIDA-3CCC', true );
		WC()->cart->add_to_cart( $this->product( '120000' )->get_id(), 1 );
		wp_set_current_user( $user );
		$this->assertFalse( $first->is_valid() );
		wp_set_current_user( 0 );
		$this->assertTrue( $first->is_valid() );
	}

	public function test_repetir_el_comando_devuelve_el_mismo_cupon(): void {
		$a = $this->coupon( 'BIENVENIDA-4DDD', true );
		$this->assertSame( $a->get_id(), $this->coupon( 'BIENVENIDA-4DDD', true )->get_id() );
		$this->assertSame( '1', (string) $a->get_meta( CouponCreate::META_FIRST ) );
	}
}
