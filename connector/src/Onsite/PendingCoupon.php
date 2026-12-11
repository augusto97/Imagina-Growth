<?php
/**
 * «Aplicar a mi carrito» del popup cuando el carrito todavía está vacío (0.1.10, hub 0.30.0, W4).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Connection\Connection;

/**
 * El popup aplica el cupón con la Store API si el carrito ya tiene productos; si no, deja la cookie `igr_cpn` con el
 * código (`tracker/widgets/lib/popup.ts`). Este módulo la lee **solo** al agregar un producto (`woocommerce_add_to_cart`,
 * también desde la Store API y el AJAX) y al abrir el carrito o el checkout, que nunca se cachean: las páginas
 * cacheables no cambian. Solo aplica cupones creados por Imagina Growth (meta `igr_coupon`), los valida antes con
 * `WC_Discounts` (sin avisos de error en la tienda) y borra la cookie al aplicarlo o si ya no sirve. Si el cupón pide
 * un monto mínimo que el carrito aún no alcanza, la deja para el siguiente producto. No llama al hub.
 */
final class PendingCoupon {

	public const COOKIE = 'igr_cpn';

	/**
	 * Registra los hooks (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_action( 'woocommerce_add_to_cart', array( self::class, 'apply' ), 20, 0 );
		add_action( 'template_redirect', array( self::class, 'on_page' ), 20, 0 );
	}

	/**
	 * En el carrito y el checkout (páginas que no se cachean).
	 */
	public static function on_page(): void {
		if ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) ) {
			self::apply();
		}
	}

	/**
	 * Aplica el cupón pendiente si hay carrito. Devuelve qué pasó (para las pruebas): `none` sin cookie válida,
	 * `waiting` sin productos o sin el monto mínimo, `applied` aplicado (o ya estaba) y `invalid` si no sirve.
	 */
	public static function apply(): string {
		$code = self::code();
		if ( null === $code ) {
			return 'none';
		}
		if ( ! Connection::is_connected() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart || ! class_exists( \WC_Discounts::class ) ) {
			return 'none';
		}
		$cart = WC()->cart;
		if ( $cart->is_empty() ) {
			return 'waiting';
		}
		if ( $cart->has_discount( $code ) ) {
			self::forget();
			return 'applied';
		}
		$coupon = new \WC_Coupon( $code );
		if ( ! $coupon->get_id() || '1' !== (string) $coupon->get_meta( CouponCreate::META_FLAG ) ) {
			self::forget();
			return 'invalid';
		}
		$valid = ( new \WC_Discounts( $cart ) )->is_coupon_valid( $coupon );
		if ( is_wp_error( $valid ) ) {
			$minimum = (float) $coupon->get_minimum_amount();
			if ( $minimum > 0 && (float) $cart->get_displayed_subtotal() < $minimum ) {
				return 'waiting';
			}
			self::forget();
			return 'invalid';
		}
		$applied = $cart->apply_coupon( $code );
		self::forget();
		return $applied ? 'applied' : 'invalid';
	}

	/**
	 * El código de la cookie, si tiene la forma de un código (`^[A-Za-z0-9_-]{3,40}$`).
	 */
	private static function code(): ?string {
		$raw  = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::COOKIE ] ) ) : '';
		$code = rawurldecode( $raw );
		return 1 === preg_match( '/^[A-Za-z0-9_-]{3,40}$/', $code ) ? $code : null;
	}

	/**
	 * Borra la cookie (misma ruta que la del navegador) y la olvida en esta petición.
	 */
	private static function forget(): void {
		unset( $_COOKIE[ self::COOKIE ] );
		if ( ! headers_sent() ) {
			setcookie(
				self::COOKIE,
				'',
				array(
					'expires'  => time() - HOUR_IN_SECONDS,
					'path'     => '/',
					'secure'   => is_ssl(),
					'samesite' => 'Lax',
				)
			);
		}
	}
}
