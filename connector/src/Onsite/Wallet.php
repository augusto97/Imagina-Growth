<?php
/**
 * Saldo a favor en el checkout (connector/CLAUDE.md §10, api-connector.md §5.5).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Support\Http;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\Money;
use ImaginaGrowth\Connector\Support\RateLimit;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * «Usar saldo»: solo clientes con sesión. `igr-wallet.js` pide el saldo a `/me` y muestra
 * el botón si hay; el clic llama a `?wc-ajax=igr_wallet_redeem`, que hace la **única
 * llamada síncrona** al hub (firmada, 3 s) y aplica el cupón de un solo uso al carrito.
 * Si el hub no responde, el checkout sigue igual.
 *
 * Desde el 0.1.19 (hub 0.56.0) el mismo slot trae el canje de puntos (`pc`): con los datos
 * del mismo `/me`, «Tienes 1.250 puntos» y las recompensas alcanzables con «Canjear». El
 * navegador canjea con `/me/redeem` (el hub crea el cupón) y el plugin solo lo aplica con
 * `?wc-ajax=igr_points_apply` (`PointsCoupon`): no agrega otra llamada al hub.
 */
final class Wallet {

	public const ACTION   = 'igr_wallet_redeem';
	private const NONCE   = 'igr-wallet';
	public const TIMEOUT  = 3;
	private const SESSION = 'igr_wallet_coupon';

	/** Llamadas al hub por cliente y hora (G4). */
	public const CALLS_PER_HOUR = 10;

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		add_action( 'wc_ajax_' . self::ACTION, array( self::class, 'ajax' ) );
		if ( ! self::wanted() ) {
			return;
		}
		add_action( 'woocommerce_review_order_before_payment', array( self::class, 'render_classic' ) );
		add_filter( 'render_block_woocommerce/checkout', array( self::class, 'render_block' ), 10, 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 21 );
	}

	/**
	 * ¿Está encendido el saldo o el canje de puntos? (sin consultas: viene de `igr_state`).
	 */
	private static function wanted(): bool {
		return TrackerConfig::on( 'wallet' ) || TrackerConfig::on( 'pc' );
	}

	/**
	 * ¿Corresponde mostrarlo en esta petición?
	 */
	private static function eligible(): bool {
		return is_user_logged_in() && Connection::is_connected() && Slots::available() && self::wanted();
	}

	/**
	 * Slot (oculto hasta saber que hay saldo o recompensas que alcanzan; el checkout no se cachea). Cada parte va con su
	 * acción y su nonce: el saldo en `data-ajax`/`data-nonce` y `[data-igr-wallet]`; los puntos en
	 * `data-points-ajax`/`data-points-nonce` y `[data-igr-points]`, que llena `igr-wallet.js`.
	 */
	public static function html(): string {
		if ( ! self::eligible() ) {
			return '';
		}
		$attrs = '';
		$inner = '';
		if ( TrackerConfig::on( 'wallet' ) ) {
			$attrs .= ' data-ajax="' . esc_url( \WC_AJAX::get_endpoint( self::ACTION ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( self::NONCE ) ) . '"';
			$inner .= '<div data-igr-wallet hidden style="display:none">'
				. '<span data-igr-wallet-text>' . esc_html__( 'Tienes saldo a favor.', 'imagina-growth' ) . '</span> '
				. '<button type="button" class="button">' . esc_html__( 'Usar saldo', 'imagina-growth' ) . '</button>'
				. '<span data-igr-wallet-msg role="status" aria-live="polite" style="display:block"></span></div>';
		}
		if ( TrackerConfig::on( 'pc' ) ) {
			$attrs .= ' data-points-ajax="' . esc_url( \WC_AJAX::get_endpoint( PointsCoupon::ACTION ) ) . '" data-points-nonce="' . esc_attr( wp_create_nonce( PointsCoupon::NONCE ) ) . '"';
			$inner .= '<div data-igr-points hidden style="display:none"></div>';
		}
		return '<div class="igr-slot igr-wallet woocommerce-info" data-igr-slot="wallet"' . $attrs . ' hidden style="display:none">' . $inner . '</div>';
	}

	/**
	 * Checkout clásico: antes de los medios de pago (no se repinta con cada actualización).
	 */
	public static function render_classic(): void {
		echo self::html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escapado en html().
	}

	/**
	 * Checkout de bloques: antes del bloque (fuera del árbol de React).
	 *
	 * @param mixed $content HTML del bloque.
	 */
	public static function render_block( mixed $content ): string {
		return self::html() . (string) $content;
	}

	/**
	 * `igr-wallet.js` solo en el checkout y con sesión (saldo, canje de puntos o los dos).
	 */
	public static function enqueue(): void {
		if ( ! self::eligible() || ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) ) {
			return;
		}
		wp_enqueue_script(
			'igr-wallet',
			plugins_url( 'assets/igr-wallet.js', IGR_PLUGIN_FILE ),
			wp_script_is( 'igr-tracker', 'registered' ) ? array( 'igr-tracker' ) : array(),
			IGR_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * `?wc-ajax=igr_wallet_redeem`: pide el cupón al hub y lo aplica al carrito.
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
		$result = self::redeem( get_current_user_id() );
		wp_send_json( $result, $result['ok'] ? 200 : 422 );
	}

	/**
	 * Canje (también lo usan las pruebas).
	 *
	 * @param int $user_id Cliente.
	 * @return array{ok: bool, message: string, code?: string}
	 */
	public static function redeem( int $user_id ): array {
		$fail = array(
			'ok'      => false,
			'message' => __( 'No pudimos usar tu saldo ahora. Inténtalo más tarde.', 'imagina-growth' ),
		);
		if ( $user_id <= 0 || ! Connection::is_connected() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return $fail;
		}
		$cart = WC()->cart;
		$prev = null !== WC()->session ? (string) WC()->session->get( self::SESSION ) : '';
		if ( '' !== $prev && $cart->has_discount( $prev ) ) {
			return array(
				'ok'      => true,
				'message' => __( 'Tu saldo ya está aplicado.', 'imagina-growth' ),
				'code'    => $prev,
			);
		}
		// Solo lo que un cupón puede rebajar (0.1.25): los productos después de los demás cupones, sin el envío. Con los
		// impuestos si los precios los incluyen, igual que descuenta WooCommerce.
		$total = (float) $cart->get_cart_contents_total() + ( wc_prices_include_tax() ? (float) $cart->get_cart_contents_tax() : 0.0 );
		if ( $total <= 0 ) {
			return array(
				'ok'      => false,
				'message' => __( 'No hay nada por pagar en tu carrito.', 'imagina-growth' ),
			);
		}
		$body = array(
			'customer_ref' => 'wc:' . $user_id,
			'cart_total'   => Money::format( $total ),
			'currency'     => get_woocommerce_currency(),
			'cart_token'   => null !== WC()->session ? ( CartCollector::current_token() ?? CartCollector::token() ) : null,
		);
		// 0.67.0 (auditoría G4): un canje a la vez por cliente y como mucho 10 llamadas al hub por hora. Cada llamada
		// ocupa un proceso de PHP hasta 3 s: muchas a la vez de una misma cuenta tumbarían el sitio.
		$lock = 'wallet|' . $user_id;
		if ( ! RateLimit::lock( $lock, 30 ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Estamos aplicando tu saldo. Inténtalo de nuevo en unos segundos.', 'imagina-growth' ),
			);
		}
		try {
			if ( ! RateLimit::hit( 'wallet-calls|' . $user_id, self::CALLS_PER_HOUR, HOUR_IN_SECONDS ) ) {
				return array(
					'ok'      => false,
					'message' => __( 'Ya intentaste usar tu saldo varias veces. Inténtalo de nuevo en una hora.', 'imagina-growth' ),
				);
			}
			$response = Http::signed( 'POST', Connection::api_url( 'v1/s/wallet/redeem' ), Json::encode( array_filter( $body, static fn( $v ): bool => null !== $v ) ), Connection::site_id(), Connection::secret(), false, self::TIMEOUT );
		} finally {
			RateLimit::unlock( $lock );
		}
		if ( 409 === $response->status ) {
			// api-connector.md §5.5: sin saldo, otro canje en curso o el carrito en otra moneda.
			$why = (string) ( $response->json['error']['code'] ?? 'no_balance' );
			return array(
				'ok'      => false,
				'message' => 'busy' === $why
					? __( 'Estamos aplicando tu saldo. Inténtalo de nuevo en unos segundos.', 'imagina-growth' )
					: ( 'currency_mismatch' === $why
						? __( 'Tu saldo no se puede usar con la moneda de este carrito.', 'imagina-growth' )
						: __( 'No tienes saldo disponible por ahora.', 'imagina-growth' ) ),
			);
		}
		$code = (string) ( $response->json['coupon']['code'] ?? '' );
		if ( 200 !== $response->status || 1 !== preg_match( '/^[A-Za-z0-9_-]{4,50}$/', $code ) ) {
			Logger::warning( 'No se pudo canjear el saldo en el hub: ' . $response->describe() );
			return $fail;
		}
		$applied = $cart->has_discount( $code ) || $cart->apply_coupon( $code );
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
		if ( ! $applied ) {
			Logger::warning( 'WooCommerce no aplicó el cupón de saldo ' . $code );
			return $fail;
		}
		if ( null !== WC()->session ) {
			WC()->session->set( self::SESSION, $code );
		}
		$amount = (string) ( $response->json['coupon']['amount'] ?? '' );
		return array(
			'ok'      => true,
			'message' => '' !== $amount
				/* translators: %s: monto aplicado. */
				? sprintf( __( 'Aplicamos %s de tu saldo.', 'imagina-growth' ), html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES ) )
				: __( 'Aplicamos tu saldo.', 'imagina-growth' ),
			'code'    => $code,
		);
	}
}
