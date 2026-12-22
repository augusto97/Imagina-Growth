<?php
/**
 * Canje de puntos en el checkout: aplicar el cupón que ya creó el hub (0.1.19, hub 0.56.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Connection\Connection;

/**
 * `igr-wallet.js` canjea la recompensa con `POST /p/{clave}/me/redeem` desde el navegador: el hub descuenta los puntos y
 * crea el cupón de un solo uso en el sitio (`coupon.create`) dentro de esa misma llamada. Después llama a
 * `?wc-ajax=igr_points_apply` (nonce `igr-points`, solo con sesión), que **no llama al hub**: solo aplica al carrito de la
 * sesión un cupón creado por Imagina Growth (meta `igr_coupon`). Con un cupón del dueño o que no existe, nada.
 */
final class PointsCoupon {

	public const ACTION = 'igr_points_apply';
	public const NONCE  = 'igr-points';

	/**
	 * Registra la acción (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_action( 'wc_ajax_' . self::ACTION, array( self::class, 'ajax' ) );
	}

	/**
	 * `?wc-ajax=igr_points_apply` con `security` y `code`.
	 */
	public static function ajax(): void {
		if ( ! check_ajax_referer( self::NONCE, 'security', false ) || ! is_user_logged_in() ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => __( 'Recarga la página e inténtalo de nuevo.', 'imagina-growth' ),
				),
				403
			);
		}
		$code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verificado arriba con check_ajax_referer.
		$result = self::apply( $code );
		wp_send_json( $result, $result['ok'] ? 200 : 422 );
	}

	/**
	 * Aplica el cupón al carrito de la sesión (también lo usan las pruebas).
	 *
	 * @param string $code Código que devolvió `/me/redeem`.
	 * @return array{ok: bool, message: string, code?: string}
	 */
	public static function apply( string $code ): array {
		$fail = array(
			'ok'      => false,
			'message' => __( 'No pudimos aplicar el cupón a tu carrito.', 'imagina-growth' ),
		);
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,64}$/', $code ) || ! Connection::is_connected() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart || ! class_exists( \WC_Coupon::class ) ) {
			return $fail;
		}
		$cart = WC()->cart;
		if ( $cart->has_discount( $code ) ) {
			return array(
				'ok'      => true,
				'message' => __( 'Tu cupón ya está aplicado.', 'imagina-growth' ),
				'code'    => $code,
			);
		}
		$coupon = new \WC_Coupon( $code );
		if ( ! $coupon->get_id() || '1' !== (string) $coupon->get_meta( CouponCreate::META_FLAG ) ) {
			return $fail;
		}
		$applied = $cart->apply_coupon( $code );
		$why     = self::error_notice();
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
		if ( ! $applied ) {
			return '' !== $why ? array(
				'ok'      => false,
				'message' => $why,
			) : $fail;
		}
		return array(
			'ok'      => true,
			'message' => __( 'Listo: aplicamos tu cupón.', 'imagina-growth' ),
			'code'    => (string) $coupon->get_code(),
		);
	}

	/**
	 * El motivo que dio WooCommerce al no aplicar el cupón (el monto mínimo, por ejemplo), en texto plano.
	 * También lo usa el saldo (`Wallet`).
	 */
	public static function error_notice(): string {
		if ( ! function_exists( 'wc_get_notices' ) ) {
			return '';
		}
		$errors = wc_get_notices( 'error' );
		$first  = is_array( $errors ) ? reset( $errors ) : false;
		$text   = is_array( $first ) ? (string) ( $first['notice'] ?? '' ) : ( is_string( $first ) ? $first : '' );
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES ) );
	}
}
