<?php
/**
 * La IP del visitante para los límites locales, sin guardarla nunca en claro.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Igual que `App\Support\Net\ClientIp` del hub (0.67.0): una IPv4 cuenta tal cual y una IPv6 por su red /64, y la
 * clave es un HMAC corto (principio 9: nunca se guarda una IP completa).
 *
 * Solo se cree en una cabecera de proxy cuando la petición llega de quien la puede poner: `CF-Connecting-IP` si
 * `REMOTE_ADDR` es de Cloudflare, y `X-Forwarded-For` (de derecha a izquierda) si `REMOTE_ADDR` es una red privada
 * (el nginx o el balanceador del hosting delante de PHP). Un visitante que inventa esas cabeceras no cambia su clave.
 */
final class ClientIp {

	/**
	 * Rangos publicados de Cloudflare (https://www.cloudflare.com/ips/).
	 */
	private const CLOUDFLARE = array(
		'173.245.48.0/20',
		'103.21.244.0/22',
		'103.22.200.0/22',
		'103.31.4.0/22',
		'141.101.64.0/18',
		'108.162.192.0/18',
		'190.93.240.0/20',
		'188.114.96.0/20',
		'197.234.240.0/22',
		'198.41.128.0/17',
		'162.158.0.0/15',
		'104.16.0.0/13',
		'104.24.0.0/14',
		'172.64.0.0/13',
		'131.0.72.0/22',
		'2400:cb00::/32',
		'2606:4700::/32',
		'2803:f800::/32',
		'2405:b500::/32',
		'2405:8100::/32',
		'2a06:98c0::/29',
		'2c0f:f248::/32',
	);

	/**
	 * IP del visitante ('' si no se sabe).
	 *
	 * @param array<string, mixed>|null $server `$_SERVER` (las pruebas pasan el suyo).
	 */
	public static function ip( ?array $server = null ): string {
		$server = $server ?? $_SERVER;
		$remote = self::valid( $server['REMOTE_ADDR'] ?? '' );
		$ip     = $remote;
		if ( '' !== $remote && self::is_cloudflare( $remote ) ) {
			$ip = self::valid( $server['HTTP_CF_CONNECTING_IP'] ?? '' );
			$ip = '' !== $ip ? $ip : $remote;
		} elseif ( '' !== $remote && self::is_internal( $remote ) ) {
			$ip = self::forwarded( $server, $remote );
		}
		/**
		 * Permite corregir la IP del visitante si el sitio está detrás de un proxy que el plugin no reconoce.
		 *
		 * @param string $ip IP detectada ('' si no se sabe).
		 */
		$ip = function_exists( 'apply_filters' ) ? apply_filters( 'igr_client_ip', $ip ) : $ip;
		return self::valid( $ip );
	}

	/**
	 * La red que cuenta: la IPv4 completa o el prefijo /64 de una IPv6.
	 *
	 * @param string $ip IP.
	 */
	public static function network( string $ip ): string {
		$ip = self::valid( $ip );
		if ( '' === $ip ) {
			return 'unknown';
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return 'unknown';
		}
		if ( str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Clave corta para un límite: HMAC de la red, sin la IP en claro.
	 *
	 * @param string|null $ip IP (null: la del visitante actual).
	 */
	public static function key( ?string $ip = null ): string {
		$secret = function_exists( 'wp_salt' ) ? wp_salt( 'nonce' ) : 'igr-client-ip';
		return substr( hash_hmac( 'sha256', self::network( $ip ?? self::ip() ), 'igr-client-ip|' . $secret ), 0, 24 );
	}

	/**
	 * ¿Es una IP de Cloudflare?
	 *
	 * @param string $ip IP válida.
	 */
	public static function is_cloudflare( string $ip ): bool {
		foreach ( self::CLOUDFLARE as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * La primera IP pública de `X-Forwarded-For` contando desde la derecha (la que puso el proxy del hosting).
	 *
	 * @param array<string, mixed> $server `$_SERVER`.
	 * @param string               $remote IP del proxy.
	 */
	private static function forwarded( array $server, string $remote ): string {
		$hops = array_reverse( explode( ',', is_string( $server['HTTP_X_FORWARDED_FOR'] ?? null ) ? $server['HTTP_X_FORWARDED_FOR'] : '' ) );
		foreach ( $hops as $hop ) {
			$hop = self::valid( $hop );
			if ( '' === $hop ) {
				break;
			}
			if ( self::is_internal( $hop ) ) {
				continue;
			}
			if ( self::is_cloudflare( $hop ) ) {
				$cf = self::valid( $server['HTTP_CF_CONNECTING_IP'] ?? '' );
				return '' !== $cf ? $cf : $hop;
			}
			return $hop;
		}
		$real = self::valid( $server['HTTP_X_REAL_IP'] ?? '' );
		return '' !== $real && ! self::is_internal( $real ) ? $real : $remote;
	}

	/**
	 * ¿Red privada, de loopback o reservada (un proxy del propio hosting)?
	 *
	 * @param string $ip IP válida.
	 */
	private static function is_internal( string $ip ): bool {
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	/**
	 * ¿Está la IP en el rango?
	 *
	 * @param string $ip   IP válida.
	 * @param string $cidr Rango `red/bits`.
	 */
	private static function in_cidr( string $ip, string $cidr ): bool {
		[ $net, $bits ] = explode( '/', $cidr );
		$a              = inet_pton( $ip );
		$b              = inet_pton( $net );
		if ( false === $a || false === $b || strlen( $a ) !== strlen( $b ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( substr( $a, 0, $bytes ) !== substr( $b, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $a[ $bytes ] ) & $mask ) === ( ord( $b[ $bytes ] ) & $mask );
	}

	/**
	 * La IP si es válida, o ''.
	 *
	 * @param mixed $ip Valor.
	 */
	private static function valid( mixed $ip ): string {
		$ip = is_string( $ip ) ? trim( $ip ) : '';
		return '' !== $ip && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
