<?php
/**
 * Filtro barato de bots y límites por visitante para los eventos que genera cualquiera desde el navegador.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use ImaginaGrowth\Connector\Support\ClientIp;
use ImaginaGrowth\Connector\Support\RateLimit;

/**
 * 0.67.0 (auditoría G1 y G2): un bot que pide `?add-to-cart=ID` sin cookies crea una sesión nueva en cada petición.
 * Antes de registrar un evento de carrito se descartan los user-agent de bots conocidos y se limita cuántas sesiones
 * nuevas con carrito registra una misma IP por minuto y cuántos eventos registra una sesión. Las sesiones nuevas son
 * las que cuentan por IP: muchas personas reales comparten la IP de su operador (CGNAT) y siguen comprando sin aviso,
 * porque el límite solo deja de registrar datos de analítica (nunca frena el carrito ni el pedido).
 */
final class VisitorGuard {

	/** Sesiones nuevas con carrito por IP y minuto. */
	public const CART_SESSIONS_PER_IP = 30;

	/** Eventos de carrito por sesión de WooCommerce. */
	public const EVENTS_PER_SESSION = 200;

	/** Capturas tempranas por IP y hora (G2). */
	public const CAPTURES_PER_IP = 20;

	private const SESSION_COUNT = 'igr_ev';

	/**
	 * Decisión de la petición actual (null: todavía no se tomó).
	 *
	 * @var bool|null
	 */
	private static ?bool $allowed = null;

	/**
	 * ¿Es un bot conocido? Un user-agent vacío también cuenta: ningún navegador lo manda.
	 *
	 * @param string $ua User-agent.
	 */
	public static function is_bot( string $ua ): bool {
		$ua = trim( $ua );
		if ( '' === $ua ) {
			return true;
		}
		// `(?<!cu)bot`: CUBOT es una marca de celulares, no un bot.
		return 1 === preg_match( '/(?<!cu)bot(?:\b|_)|crawl|spider|slurp|scrapy|headless|phantomjs|lighthouse|python|curl\/|wget|libwww|go-http-client|facebookexternalhit|^whatsapp\//i', $ua );
	}

	/**
	 * ¿Se registra un evento de carrito en esta petición? Bot → no. Sesión que ya registró demasiados → no. Primera
	 * vez de una sesión de invitado → cuenta contra el límite de su IP. La decisión se guarda para toda la petición.
	 */
	public static function allow_cart(): bool {
		if ( null !== self::$allowed ) {
			return self::$allowed && self::count_session();
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( self::is_bot( $ua ) ) {
			self::$allowed = false;
			return false;
		}
		$seen = function_exists( 'WC' ) && null !== WC()->session ? (int) WC()->session->get( self::SESSION_COUNT, 0 ) : 0;
		if ( 0 === $seen && ! is_user_logged_in() ) {
			/**
			 * Sesiones nuevas con carrito que se registran por IP y minuto (0: sin límite).
			 *
			 * @param int $limit Límite.
			 */
			$limit = (int) apply_filters( 'igr_cart_sessions_per_ip', self::CART_SESSIONS_PER_IP );
			if ( ! RateLimit::hit( 'cart|' . ClientIp::key(), $limit, MINUTE_IN_SECONDS ) ) {
				self::$allowed = false;
				return false;
			}
		}
		self::$allowed = true;
		return self::count_session();
	}

	/**
	 * ¿Cabe otra captura temprana de esta IP en la hora? (G2).
	 */
	public static function allow_capture(): bool {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( self::is_bot( $ua ) ) {
			return false;
		}
		/**
		 * Capturas tempranas que se registran por IP y hora (0: sin límite).
		 *
		 * @param int $limit Límite.
		 */
		$limit = (int) apply_filters( 'igr_captures_per_ip', self::CAPTURES_PER_IP );
		return RateLimit::hit( 'capture|' . ClientIp::key(), $limit, HOUR_IN_SECONDS );
	}

	/**
	 * Olvida la decisión de la petición (pruebas).
	 */
	public static function reset(): void {
		self::$allowed = null;
	}

	/**
	 * Suma un evento a la sesión y dice si todavía cabe.
	 */
	private static function count_session(): bool {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return true;
		}
		$seen = (int) WC()->session->get( self::SESSION_COUNT, 0 );
		if ( $seen >= self::EVENTS_PER_SESSION ) {
			return false;
		}
		WC()->session->set( self::SESSION_COUNT, $seen + 1 );
		return true;
	}
}
