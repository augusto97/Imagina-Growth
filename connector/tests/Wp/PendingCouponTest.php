<?php
/**
 * «Aplicar a mi carrito» con el carrito vacío (0.1.10, hub 0.30.0, W4): la cookie `igr_cpn` del popup.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Onsite\PendingCoupon;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * El cupón queda pendiente hasta que haya productos; solo los de Imagina Growth; la cookie se olvida al aplicarlo o si
 * ya no sirve.
 */
final class PendingCouponTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		WC()->cart->remove_coupons();
		unset( $_COOKIE[ PendingCoupon::COOKIE ] );
	}

	public function tear_down(): void {
		WC()->cart->remove_coupons();
		WC()->cart->empty_cart();
		unset( $_COOKIE[ PendingCoupon::COOKIE ] );
		wc_clear_notices();
		parent::tear_down();
	}

	/**
	 * Un cupón como el que crea el hub para el popup (`coupon.create`).
	 *
	 * @param string      $code    Código.
	 * @param string|null $minimum Monto mínimo.
	 */
	private function hub_coupon( string $code, ?string $minimum = null ): void {
		( new CouponCreate() )->handle(
			array(
				'code'           => $code,
				'kind'           => 'percent',
				'amount'         => '10',
				'expires_at'     => gmdate( 'Y-m-d', time() + 7 * DAY_IN_SECONDS ),
				'usage_limit'    => 1,
				'minimum_amount' => $minimum,
				'source'         => 'widget',
			)
		);
	}

	public function test_espera_productos_y_lo_aplica_al_agregar_el_primero(): void {
		$this->hub_coupon( 'BIENVENIDA-7K2Q9X' );
		$_COOKIE[ PendingCoupon::COOKIE ] = 'BIENVENIDA-7K2Q9X';

		$this->assertSame( 'waiting', PendingCoupon::apply() );
		$this->assertSame( 'BIENVENIDA-7K2Q9X', $_COOKIE[ PendingCoupon::COOKIE ] );

		// `woocommerce_add_to_cart` lo aplica (registrado por el plugin con WooCommerce).
		PendingCoupon::register();
		WC()->cart->add_to_cart( $this->product( '120000' )->get_id(), 1 );

		$this->assertTrue( WC()->cart->has_discount( 'BIENVENIDA-7K2Q9X' ) );
		$this->assertArrayNotHasKey( PendingCoupon::COOKIE, $_COOKIE );
		$this->assertSame( 'none', PendingCoupon::apply() );
	}

	public function test_no_aplica_cupones_que_no_son_de_imagina_growth_ni_codigos_raros(): void {
		$owner = new \WC_Coupon();
		$owner->set_code( 'DUENO10' );
		$owner->set_amount( '10' );
		$owner->set_discount_type( 'percent' );
		$owner->save();
		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );

		$_COOKIE[ PendingCoupon::COOKIE ] = 'DUENO10';
		$this->assertSame( 'invalid', PendingCoupon::apply() );
		$this->assertFalse( WC()->cart->has_discount( 'dueno10' ) );
		$this->assertArrayNotHasKey( PendingCoupon::COOKIE, $_COOKIE );

		$_COOKIE[ PendingCoupon::COOKIE ] = '<script>';
		$this->assertSame( 'none', PendingCoupon::apply() );
		$_COOKIE[ PendingCoupon::COOKIE ] = 'NO-EXISTE-123';
		$this->assertSame( 'invalid', PendingCoupon::apply() );
		$this->assertSame( array(), WC()->cart->get_applied_coupons() );
	}

	public function test_con_monto_minimo_espera_a_que_el_carrito_lo_alcance(): void {
		$this->hub_coupon( 'BIENVENIDA-MIN100', '100000' );
		$_COOKIE[ PendingCoupon::COOKIE ] = 'BIENVENIDA-MIN100';
		$product                          = $this->product( '60000' );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertSame( 'waiting', PendingCoupon::apply() );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
		$this->assertSame( 'BIENVENIDA-MIN100', $_COOKIE[ PendingCoupon::COOKIE ] );

		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->assertSame( 'applied', PendingCoupon::apply() );
		$this->assertTrue( WC()->cart->has_discount( 'BIENVENIDA-MIN100' ) );
	}

	public function test_un_cupon_vencido_se_olvida_sin_avisos_de_error(): void {
		$this->hub_coupon( 'BIENVENIDA-VIEJO1' );
		$coupon = new \WC_Coupon( 'BIENVENIDA-VIEJO1' );
		$coupon->set_date_expires( time() - DAY_IN_SECONDS );
		$coupon->save();
		WC()->cart->add_to_cart( $this->product()->get_id(), 1 );
		$_COOKIE[ PendingCoupon::COOKIE ] = 'BIENVENIDA-VIEJO1';

		$this->assertSame( 'invalid', PendingCoupon::apply() );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
		$this->assertArrayNotHasKey( PendingCoupon::COOKIE, $_COOKIE );
	}
}
