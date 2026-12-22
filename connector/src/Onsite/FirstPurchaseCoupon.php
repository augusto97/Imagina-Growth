<?php
/**
 * Cupones solo para la primera compra (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;

/**
 * El hub no le da el cupón de «primera compra» a quien ya compró, pero puede no reconocerlo (dejó otro correo u otro
 * WhatsApp). WooCommerce no tiene esa restricción, así que se comprueba al usar un cupón que el hub creó con
 * `first_purchase_only`: con la cuenta de la sesión y el correo de facturación del checkout. Sin esos datos (el carrito de
 * un invitado) todavía vale. Los demás cupones no consultan nada.
 */
final class FirstPurchaseCoupon {

	/**
	 * Lo ya consultado en esta petición: el carrito valida sus cupones varias veces.
	 *
	 * @var array<string, bool>
	 */
	private static array $seen = array();

	/**
	 * Registra el filtro (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'valid' ), 10, 3 );
	}

	/**
	 * `woocommerce_coupon_is_valid`: una excepción aquí es el motivo que ve el comprador (`WC_Discounts::is_coupon_valid`).
	 *
	 * @param mixed $valid     Válido hasta ahora.
	 * @param mixed $coupon    Cupón.
	 * @param mixed $discounts Descuentos del carrito o de un pedido.
	 * @return mixed
	 * @throws \Exception Si la persona ya compró.
	 */
	public static function valid( $valid, $coupon, $discounts = null ) {
		if ( ! $valid || ! $coupon instanceof \WC_Coupon || '1' !== (string) $coupon->get_meta( CouponCreate::META_FIRST ) ) {
			return $valid;
		}
		$object = $discounts instanceof \WC_Discounts ? $discounts->get_object() : null;
		if ( $object instanceof \WC_Order ) {
			$bought = self::bought( (int) $object->get_customer_id(), (string) $object->get_billing_email(), $object->get_id() );
		} else {
			$customer = function_exists( 'WC' ) ? WC()->customer : null;
			$bought   = self::bought( get_current_user_id(), $customer instanceof \WC_Customer ? (string) $customer->get_billing_email() : '' );
		}
		if ( $bought ) {
			throw new \Exception( esc_html__( 'Este cupón es solo para la primera compra.', 'imagina-growth' ), 100 );
		}
		return $valid;
	}

	/**
	 * ¿Esa cuenta o ese correo tienen otro pedido pagado?
	 *
	 * @param int    $user_id Cuenta (0: invitado).
	 * @param string $email   Correo de facturación.
	 * @param int    $except  Pedido que se está editando.
	 */
	private static function bought( int $user_id, string $email, int $except = 0 ): bool {
		$email = is_email( $email ) ? strtolower( $email ) : '';
		$key   = $user_id . '|' . $email . '|' . $except;
		if ( ! isset( self::$seen[ $key ] ) ) {
			self::$seen[ $key ] = false;
			foreach ( array_filter(
				array(
					'customer_id'   => $user_id,
					'billing_email' => $email,
				)
			) as $field => $value ) {
				$orders = wc_get_orders(
					array(
						$field    => $value,
						'type'    => 'shop_order',
						'status'  => wc_get_is_paid_statuses(),
						'exclude' => array_filter( array( $except ) ),
						'limit'   => 1,
						'return'  => 'ids',
					)
				);
				if ( array() !== $orders ) {
					self::$seen[ $key ] = true;
					break;
				}
			}
		}
		return self::$seen[ $key ];
	}

	/**
	 * Olvida lo consultado (pruebas).
	 */
	public static function reset(): void {
		self::$seen = array();
	}
}
