<?php
/**
 * El saldo junto a otros cupones y su devolución inmediata (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\PointsCoupon;
use ImaginaGrowth\Connector\Onsite\Wallet;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * El saldo es dinero del cliente: se suma a los cupones de Imagina Growth, avisa antes de apartarse si no cabe y vuelve
 * en el momento si algo falla.
 */
final class WalletStackTest extends WpTestCase {

	private int $user = 0;

	/** Lo que responde el hub al pedir el saldo y al devolverlo.
	 *
	 * @var array<string, array{status: int, body: string}>
	 */
	private array $hub = array();

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		update_option( RemoteConfig::OPTION, array( 'onsite' => array( 'wallet' => true ) ), false );
		RemoteConfig::reset();
		TrackerConfig::rebuild();
		Wallet::register();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		$this->user = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $this->user );
		WC()->cart->add_to_cart( $this->product( '100000' )->get_id(), 1 );
		WC()->cart->calculate_totals();
		$this->hub       = array(
			'redeem'  => array(
				'status' => 200,
				'body'   => '{"coupon":{"code":"SALDO-7K2Q9XAB","amount":"35000.00"},"balance":"35000.00"}',
			),
			'release' => array(
				'status' => 200,
				'body'   => '{"ok":true,"released":true}',
			),
		);
		$this->responder = fn( array $req ): array => $this->hub[ basename( $req['url'] ) ] ?? array(
			'status' => 404,
			'body'   => '{}',
		);
		$this->coupon( 'SALDO-7K2Q9XAB', '35000.00', false );
	}

	public function tear_down(): void {
		as_unschedule_all_actions( Scheduler::WALLET_RELEASE );
		WC()->cart->empty_cart();
		parent::tear_down();
	}

	/**
	 * Un cupón como los que crea el hub (`coupon.create`).
	 *
	 * @param string               $code       Código.
	 * @param string               $amount     Monto.
	 * @param bool                 $individual De uso individual.
	 * @param array<string, mixed> $more       Más argumentos.
	 */
	private function coupon( string $code, string $amount, bool $individual, array $more = array() ): void {
		( new CouponCreate() )->handle(
			array(
				'code'           => $code,
				'kind'           => 'fixed_cart',
				'amount'         => $amount,
				'expires_at'     => gmdate( 'Y-m-d', time() + DAY_IN_SECONDS ),
				'usage_limit'    => 1,
				'individual_use' => $individual,
			) + $more
		);
	}

	/**
	 * Un cupón que creó el dueño en WooCommerce, de uso individual.
	 */
	private function own_coupon(): void {
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'solo-este' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( '5000' );
		$coupon->set_individual_use( true );
		$coupon->save();
	}

	/**
	 * Rutas del hub llamadas, en orden.
	 *
	 * @return list<string>
	 */
	private function calls(): array {
		return array_values( array_map( static fn( array $r ): string => basename( $r['url'] ), $this->http ) );
	}

	public function test_el_saldo_se_suma_a_un_cupon_de_imagina_growth_en_los_dos_ordenes(): void {
		$this->coupon( 'BIENVENIDA10', '10000.00', true );
		$this->assertTrue( WC()->cart->apply_coupon( 'bienvenida10' ) );
		$result = Wallet::redeem( $this->user );
		$this->assertTrue( $result['ok'], $result['message'] );
		$this->assertEqualsCanonicalizing( array( 'bienvenida10', 'saldo-7k2q9xab' ), WC()->cart->get_applied_coupons() );
		WC()->cart->calculate_totals();
		$this->assertSame( 55000.0, (float) WC()->cart->get_total( 'edit' ) );

		// Primero el saldo y después el canje de puntos, que también es de uso individual.
		WC()->cart->remove_coupons();
		$this->assertTrue( WC()->cart->apply_coupon( 'SALDO-7K2Q9XAB' ) );
		$this->assertTrue( PointsCoupon::apply( 'BIENVENIDA10' )['ok'] );
		$this->assertEqualsCanonicalizing( array( 'bienvenida10', 'saldo-7k2q9xab' ), WC()->cart->get_applied_coupons() );
	}

	public function test_con_un_cupon_de_uso_individual_del_dueno_avisa_antes_y_no_aparta_nada(): void {
		$this->own_coupon();
		$this->assertTrue( WC()->cart->apply_coupon( 'solo-este' ) );
		$result = Wallet::redeem( $this->user );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'El cupón SOLO-ESTE no se puede juntar con otros. Quítalo si prefieres usar tu saldo.', $result['message'] );
		$this->assertSame( array(), $this->calls(), 'no se le pide nada al hub' );

		// Al revés, manda la regla del dueño: su cupón saca al saldo.
		WC()->cart->remove_coupons();
		$this->assertTrue( WC()->cart->apply_coupon( 'SALDO-7K2Q9XAB' ) );
		$this->assertTrue( WC()->cart->apply_coupon( 'solo-este' ) );
		$this->assertSame( array( 'solo-este' ), array_values( WC()->cart->get_applied_coupons() ) );
	}

	public function test_si_no_se_puede_aplicar_apaga_el_cupon_y_devuelve_el_saldo_en_el_momento(): void {
		// Otro plugin de la tienda lo rechaza.
		add_filter(
			'woocommerce_coupon_is_valid',
			static function (): bool {
				throw new \Exception( 'Los cupones no aplican hoy.' );
			}
		);
		$result = Wallet::redeem( $this->user );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( 'Los cupones no aplican hoy. No descontamos tu saldo.', $result['message'] );
		$this->assertSame( array( 'redeem', 'release' ), $this->calls() );
		$this->assertSame( array( 'code' => 'SALDO-7K2Q9XAB' ), json_decode( (string) end( $this->http )['body'], true ) );
		$this->assertSame( 0, wc_get_coupon_id_by_code( 'SALDO-7K2Q9XAB' ), 'el cupón ya no se puede usar' );
		$this->assertFalse( as_has_scheduled_action( Scheduler::WALLET_RELEASE ) );
	}

	public function test_si_el_hub_no_confirma_la_devolucion_se_reintenta(): void {
		add_filter( 'woocommerce_coupon_is_valid', '__return_false' );
		$this->hub['release'] = array(
			'status' => 503,
			'body'   => '',
		);
		Wallet::redeem( $this->user );
		$this->assertTrue( as_has_scheduled_action( Scheduler::WALLET_RELEASE, array( 'SALDO-7K2Q9XAB', '', '', 1 ) ) );

		$this->hub['release']['status'] = 200;
		Wallet::release_step( 'SALDO-7K2Q9XAB', '', '', 1 );
		$this->assertFalse( as_has_scheduled_action( Scheduler::WALLET_RELEASE, array( 'SALDO-7K2Q9XAB', '', '', 2 ) ) );
		// Un hub anterior no conoce la ruta: no se insiste (lo devuelve solo a las 24 horas).
		$this->hub['release']['status'] = 404;
		Wallet::release_step( 'SALDO-7K2Q9XAB', '', '', 1 );
		$this->assertFalse( as_has_scheduled_action( Scheduler::WALLET_RELEASE, array( 'SALDO-7K2Q9XAB', '', '', 2 ) ) );
	}

	public function test_no_apaga_el_saldo_que_ya_esta_en_un_pedido(): void {
		$coupon = new \WC_Coupon( 'SALDO-7K2Q9XAB' );
		$coupon->increase_usage_count( $this->user );
		$result = Wallet::redeem( $this->user );
		$this->assertFalse( $result['ok'] );
		$this->assertStringContainsString( 'apartado en un pedido', $result['message'] );
		$this->assertSame( array( 'redeem' ), $this->calls() );
		$this->assertGreaterThan( 0, wc_get_coupon_id_by_code( 'SALDO-7K2Q9XAB' ) );
	}

	public function test_si_el_hub_no_contesta_se_pide_que_suelte_lo_apartado_y_otro_clic_lo_cancela(): void {
		$ok                  = $this->hub['redeem'];
		$this->hub['redeem'] = array(
			'status' => 0,
			'body'   => '',
		);
		$this->assertFalse( Wallet::redeem( $this->user )['ok'] );
		$sent = json_decode( (string) end( $this->http )['body'], true );
		$args = array( '', 'wc:' . $this->user, $sent['cart_token'], 0 );
		$this->assertTrue( as_has_scheduled_action( Scheduler::WALLET_RELEASE, $args ) );

		$this->hub['redeem'] = $ok;
		$this->assertTrue( Wallet::redeem( $this->user )['ok'] );
		$this->assertFalse( as_has_scheduled_action( Scheduler::WALLET_RELEASE, $args ) );

		// Si no hubo otro clic, la tarea lo pide con el carrito y el hub apaga el cupón.
		Wallet::release_step( ...$args );
		$this->assertSame(
			array(
				'customer_ref' => 'wc:' . $this->user,
				'cart_token'   => $sent['cart_token'],
			),
			json_decode( (string) end( $this->http )['body'], true )
		);
	}
}
