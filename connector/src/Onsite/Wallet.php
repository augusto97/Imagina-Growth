<?php
/**
 * Saldo a favor en el checkout (connector/CLAUDE.md §10, api-connector.md §5.5).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Commands\Handlers\CouponCreate;
use ImaginaGrowth\Connector\Commands\Handlers\CouponDisable;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Scheduler;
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
 *
 * Desde el 0.1.27 (hub 0.78.0) el saldo se suma a los cupones de Imagina Growth, aunque sean de uso individual: es dinero
 * del cliente. Los de uso individual del dueño se respetan y se avisa antes de apartar el saldo. Si el cupón de saldo no
 * se puede aplicar, se apaga aquí y el hub lo devuelve en el momento (`POST /v1/s/wallet/release`), no a las 24 horas.
 */
final class Wallet {

	public const ACTION   = 'igr_wallet_redeem';
	private const NONCE   = 'igr-wallet';
	public const TIMEOUT  = 3;
	private const SESSION = 'igr_wallet_coupon';

	/** Llamadas al hub por cliente y hora (G4). */
	public const CALLS_PER_HOUR = 10;

	/** Si el hub no contestó, cuánto se espera antes de pedir que suelte lo que haya apartado: un segundo clic lo usa. */
	private const RELEASE_AFTER = 5 * MINUTE_IN_SECONDS;

	/** Reintentos del aviso de devolución (segundos). Después, el hub lo devuelve solo a las 24 horas. */
	private const RELEASE_RETRIES = array( MINUTE_IN_SECONDS, 5 * MINUTE_IN_SECONDS, 30 * MINUTE_IN_SECONDS, 2 * HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS );

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		add_action( 'wc_ajax_' . self::ACTION, array( self::class, 'ajax' ) );
		// Aunque se apague el saldo: un cupón ya aplicado o una devolución pendiente siguen su curso.
		add_filter( 'woocommerce_apply_with_individual_use_coupon', array( self::class, 'join' ), 10, 3 );
		add_filter( 'woocommerce_apply_individual_use_coupon', array( self::class, 'keep' ), 10, 3 );
		add_action( Scheduler::WALLET_RELEASE, array( self::class, 'release_step' ), 10, 4 );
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
	 * El saldo entra aunque ya esté aplicado un cupón de uso individual de Imagina Growth.
	 *
	 * @param mixed $allowed  ¿Ya lo permite otro plugin?
	 * @param mixed $coupon   Cupón que se agrega.
	 * @param mixed $existing Cupón de uso individual que ya estaba.
	 */
	public static function join( mixed $allowed, mixed $coupon, mixed $existing ): mixed {
		return self::is_wallet( $coupon ) && self::is_ours( $existing ) ? true : $allowed;
	}

	/**
	 * Un cupón de uso individual de Imagina Growth no saca el saldo que ya estaba aplicado.
	 *
	 * @param mixed $keep    Cupones que se quedan.
	 * @param mixed $coupon  Cupón de uso individual que se agrega.
	 * @param mixed $applied Códigos aplicados.
	 */
	public static function keep( mixed $keep, mixed $coupon, mixed $applied ): mixed {
		if ( ! is_array( $keep ) || ! is_array( $applied ) || ! self::is_ours( $coupon ) ) {
			return $keep;
		}
		foreach ( $applied as $code ) {
			if ( ! in_array( $code, $keep, true ) && self::is_wallet( new \WC_Coupon( $code ) ) ) {
				$keep[] = $code;
			}
		}
		return $keep;
	}

	/**
	 * ¿Lo creó Imagina Growth?
	 *
	 * @param mixed $coupon Cupón.
	 */
	private static function is_ours( mixed $coupon ): bool {
		return $coupon instanceof \WC_Coupon && '1' === (string) $coupon->get_meta( CouponCreate::META_FLAG );
	}

	/**
	 * ¿Es un cupón de saldo? El hub los crea con el código `SALDO-…`.
	 *
	 * @param mixed $coupon Cupón.
	 */
	private static function is_wallet( mixed $coupon ): bool {
		return self::is_ours( $coupon ) && str_starts_with( strtolower( (string) $coupon->get_code() ), 'saldo-' );
	}

	/**
	 * El cupón ya aplicado que no deja entrar el saldo (de uso individual y del dueño de la tienda), o vacío.
	 *
	 * @param \WC_Cart $cart Carrito.
	 */
	private static function blocked_by( \WC_Cart $cart ): string {
		$probe = new \WC_Coupon();
		$probe->set_code( 'saldo-' );
		$probe->update_meta_data( CouponCreate::META_FLAG, '1' );
		foreach ( $cart->get_applied_coupons() as $code ) {
			$coupon = new \WC_Coupon( $code );
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- El mismo filtro con el que WooCommerce decide (WC_Cart::apply_coupon).
			if ( $coupon->get_individual_use() && false === apply_filters( 'woocommerce_apply_with_individual_use_coupon', false, $probe, $coupon, $cart->get_applied_coupons() ) ) {
				return (string) $code;
			}
		}
		return '';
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
		// 0.1.27: se avisa antes de pedirlo, así no se aparta un saldo que no se va a poder usar.
		$blocked = self::blocked_by( $cart );
		if ( '' !== $blocked ) {
			return array(
				'ok'      => false,
				/* translators: %s: código del cupón aplicado. */
				'message' => sprintf( __( 'El cupón %s no se puede juntar con otros. Quítalo si prefieres usar tu saldo.', 'imagina-growth' ), strtoupper( $blocked ) ),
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
			return self::ask_and_apply( $cart, array_filter( $body, static fn( $v ): bool => null !== $v ), $fail );
		} finally {
			RateLimit::unlock( $lock );
		}
	}

	/**
	 * Pide el cupón al hub y lo aplica (con el turno del cliente tomado).
	 *
	 * @param \WC_Cart                           $cart Carrito.
	 * @param array<string, string>              $body Cuerpo de `/v1/s/wallet/redeem`.
	 * @param array{ok: bool, message: string}   $fail Respuesta cuando el hub no contesta.
	 * @return array{ok: bool, message: string, code?: string}
	 */
	private static function ask_and_apply( \WC_Cart $cart, array $body, array $fail ): array {
		$response = Http::signed( 'POST', Connection::api_url( 'v1/s/wallet/redeem' ), Json::encode( $body ), Connection::site_id(), Connection::secret(), false, self::TIMEOUT );
		$pending  = array( '', $body['customer_ref'], (string) ( $body['cart_token'] ?? '' ), 0 );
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
			// Pudo apartar el saldo y que la respuesta no llegara: otro clic lo usa; si no hay, se pide que lo suelte.
			if ( '' !== $pending[2] && ( $response->status < 400 || $response->status >= 500 ) ) {
				Scheduler::single( Scheduler::WALLET_RELEASE, $pending, self::RELEASE_AFTER );
			}
			return $fail;
		}
		Scheduler::cancel( Scheduler::WALLET_RELEASE, $pending );
		$applied = $cart->has_discount( $code ) || $cart->apply_coupon( $code );
		$why     = $applied ? '' : PointsCoupon::error_notice();
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
		if ( ! $applied ) {
			Logger::warning( 'WooCommerce no aplicó el cupón de saldo ' . $code );
			return array(
				'ok'      => false,
				'message' => self::give_back( $code, $why, $pending ),
			);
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

	/**
	 * El cupón de saldo no entró al carrito: se apaga en la tienda y el hub devuelve el saldo ya. Devuelve el mensaje
	 * para el cliente.
	 *
	 * @param string                             $code    Código del cupón.
	 * @param string                             $why     Motivo que dio WooCommerce.
	 * @param array{string, string, string, int} $by_cart Argumentos de `release_step` con el carrito.
	 */
	private static function give_back( string $code, string $why, array $by_cart ): string {
		$coupon = new \WC_Coupon( $code );
		$off    = false;
		if ( $coupon->get_id() > 0 ) {
			$store = $coupon->get_data_store();
			$held  = is_callable( array( $store, 'get_tentative_usage_count' ) ) ? (int) $store->get_tentative_usage_count( $coupon->get_id() ) : 0;
			if ( $coupon->get_usage_count() > 0 || $held > 0 ) {
				// Un pedido suyo ya lo tiene: apagarlo le quitaría el descuento a ese pedido.
				return __( 'Tu saldo está apartado en un pedido que aún no pagas. Paga o cancela ese pedido para volver a usarlo.', 'imagina-growth' );
			}
			try {
				( new CouponDisable() )->handle( array( 'code' => $code ) );
				$off = 'publish' !== get_post_status( $coupon->get_id() );
			} catch ( CommandError $e ) {
				Logger::warning( 'No se pudo apagar el cupón de saldo ' . $code . ': ' . $e->getMessage() );
			}
		}
		// Solo se da por apagado si aquí se vio apagado: si siguiera vivo, el cliente tendría el cupón y el saldo. Si no, el
		// hub lo busca por el carrito y lo apaga él antes de devolverlo.
		if ( $off ) {
			self::release_step( $code );
		} elseif ( '' !== $by_cart[2] ) {
			self::release_step( ...$by_cart );
		}
		/* translators: %s: motivo por el que WooCommerce no aplicó el cupón. */
		return trim( sprintf( __( '%s No descontamos tu saldo.', 'imagina-growth' ), '' !== $why ? $why : __( 'No pudimos aplicar tu saldo a este carrito.', 'imagina-growth' ) ) );
	}

	/**
	 * Avisa al hub que suelte un saldo que no se usó (`POST /v1/s/wallet/release`) y lo reintenta si no responde. Con
	 * `$code` el cupón ya está apagado aquí; sin él, el hub busca el del carrito y lo apaga.
	 *
	 * @param mixed $code         Código del cupón, o vacío.
	 * @param mixed $customer_ref `wc:<id>` (sin código).
	 * @param mixed $cart_token   Carrito (sin código).
	 * @param mixed $attempt      Intentos hechos.
	 */
	public static function release_step( mixed $code, mixed $customer_ref = '', mixed $cart_token = '', mixed $attempt = 0 ): void {
		if ( ! Connection::is_connected() ) {
			return;
		}
		$args     = array( (string) $code, (string) $customer_ref, (string) $cart_token, (int) $attempt );
		$body     = '' !== $args[0] ? array( 'code' => $args[0] ) : array(
			'customer_ref' => $args[1],
			'cart_token'   => $args[2],
		);
		$response = Http::signed( 'POST', Connection::api_url( 'v1/s/wallet/release' ), Json::encode( $body ), Connection::site_id(), Connection::secret(), false, self::TIMEOUT );
		$busy     = 409 === $response->status && 'busy' === ( $response->json['error']['code'] ?? '' );
		$retry    = $busy || in_array( $response->status, array( 401, 429 ), true ) || $response->status < 200 || $response->status >= 500;
		if ( ! $retry ) {
			return; // Devuelto, usado por un pedido o un hub anterior que no conoce la ruta (lo devuelve a las 24 horas).
		}
		$delay = self::RELEASE_RETRIES[ $args[3] ] ?? null;
		if ( null === $delay ) {
			Logger::warning( 'El hub no confirmó la devolución de un saldo: ' . $response->describe() );
			return;
		}
		++$args[3];
		Scheduler::single( Scheduler::WALLET_RELEASE, $args, $delay );
	}
}
