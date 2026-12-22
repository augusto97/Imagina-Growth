<?php
/**
 * Envío gratis del nivel VIP en el carrito y el pago (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\Handlers\CustomerSetTier;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\VipShipping;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Se da de verdad a quien tiene el nivel, se quita cuando lo pierde y nunca llama al hub.
 */
final class VipShippingTest extends WpTestCase {

	private int $user = 0;

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		$this->tiers( array( 'tr_ORO' ) );
		VipShipping::register();

		$zone = new \WC_Shipping_Zone();
		$zone->set_zone_name( 'Colombia' );
		$zone->add_location( 'CO', 'country' );
		$zone->save();
		foreach ( array(
			array( 'local_pickup', 'Recoger en el local', '0' ),
			array( 'flat_rate', 'Express', '30000' ),
			array( 'flat_rate', 'Normal', '12000' ),
		) as $method ) {
			$id = $zone->add_shipping_method( $method[0] );
			update_option(
				'woocommerce_' . $method[0] . '_' . $id . '_settings',
				array(
					'title'      => $method[1],
					'tax_status' => 'none',
					'cost'       => $method[2],
				)
			);
		}
		\WC_Cache_Helper::get_transient_version( 'shipping', true );
		update_option( 'woocommerce_default_country', 'CO:CO-DC' );

		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->customer = null;
		$this->user    = self::factory()->user->create( array( 'role' => 'customer' ) );
		wp_set_current_user( $this->user );
		WC()->initialize_cart();
		WC()->customer->set_shipping_location( 'CO', 'CO-DC', '110111', 'Bogotá' );
		WC()->customer->set_billing_location( 'CO', 'CO-DC', '110111', 'Bogotá' );
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $this->product( '90000' )->get_id(), 1 );
	}

	public function tear_down(): void {
		WC()->cart->empty_cart();
		parent::tear_down();
	}

	/**
	 * Los niveles con envío gratis que manda el hub en `/v1/s/config`.
	 *
	 * @param list<string> $ids Niveles.
	 */
	private function tiers( array $ids ): void {
		update_option( RemoteConfig::OPTION, array( 'loyalty' => array( 'free_shipping_tiers' => $ids ) ), false );
		RemoteConfig::reset();
		TrackerConfig::rebuild();
	}

	/**
	 * Tarifas del carrito: nombre => costo, en el orden en que se ven.
	 *
	 * @return array<string, float>
	 */
	private function rates(): array {
		WC()->cart->calculate_totals();
		$packages = WC()->shipping()->get_packages();
		$out      = array();
		foreach ( $packages[0]['rates'] as $rate ) {
			$out[ $rate->get_label() ] = (float) $rate->get_cost();
		}
		return $out;
	}

	public function test_la_entrega_mas_economica_sale_gratis_a_quien_tiene_el_nivel(): void {
		$normal = array(
			'Recoger en el local' => 0.0,
			'Express'             => 30000.0,
			'Normal'              => 12000.0,
		);
		$this->assertSame( $normal, $this->rates(), 'sin nivel, las tarifas de la tienda' );

		$set = new CustomerSetTier();
		$set->handle(
			array(
				'customer_ref' => 'wc:' . $this->user,
				'tier_key'     => 'tr_PLATA',
				'tier_name'    => 'Plata',
			)
		);
		$this->assertSame( $normal, $this->rates(), 'un nivel sin envío gratis no cambia nada' );

		$set->handle(
			array(
				'customer_ref' => 'wc:' . $this->user,
				'tier_key'     => 'tr_ORO',
				'tier_name'    => 'Oro',
			)
		);
		$this->assertSame(
			array(
				'Normal (gratis por tu nivel Oro)' => 0.0,
				'Recoger en el local'              => 0.0,
				'Express'                          => 30000.0,
			),
			$this->rates()
		);
		// Es la misma tarifa de la tienda (con su método e ID): al elegirla, el total no lleva envío.
		$rate = current( WC()->shipping()->get_packages()[0]['rates'] );
		$this->assertSame( 'flat_rate', $rate->get_method_id() );
		WC()->session->set( 'chosen_shipping_methods', array( $rate->get_id() ) );
		WC()->cart->calculate_totals();
		$this->assertSame( 0.0, (float) WC()->cart->get_shipping_total() );
		$this->assertSame( 90000.0, (float) WC()->cart->get_total( 'edit' ) );

		// Sin nivel de nuevo: vuelve a pagar el envío, aunque las tarifas ya estuvieran calculadas.
		$set->handle( array( 'customer_ref' => 'wc:' . $this->user ) );
		$this->assertSame( $normal, $this->rates() );
		$this->assertSame( array(), $this->http, 'nunca llama al hub' );
	}

	public function test_si_el_nivel_ya_no_da_envio_gratis_o_la_entrega_ya_es_gratis_no_cambia_nada(): void {
		update_user_meta( $this->user, CustomerSetTier::META, 'tr_ORO' );
		update_user_meta( $this->user, CustomerSetTier::META_NAME, 'Oro' );
		$this->assertArrayHasKey( 'Normal (gratis por tu nivel Oro)', $this->rates() );
		$this->tiers( array() );
		$this->assertArrayHasKey( 'Normal', $this->rates() );

		// Con una entrega gratis de la tienda, se deja como está.
		$free = new \WC_Shipping_Rate( 'free_shipping:9', 'Envío gratis desde $80.000', '0', array(), 'free_shipping' );
		$paid = new \WC_Shipping_Rate( 'flat_rate:3', 'Express', '30000', array(), 'flat_rate' );
		$in   = array(
			'flat_rate:3'     => $paid,
			'free_shipping:9' => $free,
		);
		$this->assertSame( $in, VipShipping::rates( $in, array( 'igr_vip_shipping' => 'Oro' ) ) );
		// Los impuestos del envío también quedan en cero.
		$taxed = VipShipping::rates( array( 'flat_rate:3' => new \WC_Shipping_Rate( 'flat_rate:3', 'Express', '30000', array( 1 => '5700' ), 'flat_rate' ) ), array( 'igr_vip_shipping' => 'Oro' ) );
		$this->assertSame( 0.0, (float) array_sum( $taxed['flat_rate:3']->get_taxes() ) );
	}
}
