<?php
/**
 * Contadores y bloqueos locales baratos (sin HTTP): caché de objetos si el sitio la tiene, si no transients u opciones.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Límites del lado del sitio (0.67.0, auditoría G1, G2, G4 y G10). Las claves nunca llevan datos personales: un hash
 * corto de la IP (`ClientIp::key()`) o el ID de un usuario.
 */
final class RateLimit {

	private const GROUP = 'igr_rl';

	/**
	 * Cuenta un intento y dice si todavía cabe en el límite (ventana fija).
	 *
	 * @param string $key    Clave (sin datos personales).
	 * @param int    $limit  Intentos permitidos en la ventana (0 o menos: sin límite).
	 * @param int    $window Segundos de la ventana.
	 * @return bool true si el intento cabe.
	 */
	public static function hit( string $key, int $limit, int $window ): bool {
		if ( $limit <= 0 ) {
			return true;
		}
		$window = max( 1, $window );
		$bucket = 'igr_rl_' . substr( md5( $key ), 0, 20 ) . '_' . intdiv( time(), $window );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_add( $bucket, 0, self::GROUP, $window + 5 );
			$count = wp_cache_incr( $bucket, 1, self::GROUP );
			return false === $count || $count <= $limit;
		}
		$count = (int) get_transient( $bucket );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $bucket, $count + 1, $window + 5 );
		return true;
	}

	/**
	 * Toma un bloqueo atómico por unos segundos (también entre servidores: `add_option` es un INSERT único).
	 *
	 * @param string $key Clave (sin datos personales).
	 * @param int    $ttl Segundos que dura si nadie lo suelta.
	 * @return bool true si se tomó.
	 */
	public static function lock( string $key, int $ttl ): bool {
		$name = self::lock_name( $key );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $name, time() + $ttl, self::GROUP, $ttl );
		}
		if ( add_option( $name, (string) ( time() + $ttl ), '', false ) ) {
			return true;
		}
		// Un bloqueo vencido (un proceso que se cayó) se libera y se intenta una vez más.
		$until = (int) get_option( $name, 0 );
		if ( $until > 0 && $until < time() ) {
			delete_option( $name );
			return add_option( $name, (string) ( time() + $ttl ), '', false );
		}
		return false;
	}

	/**
	 * Suelta un bloqueo.
	 *
	 * @param string $key Clave.
	 */
	public static function unlock( string $key ): void {
		$name = self::lock_name( $key );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			wp_cache_delete( $name, self::GROUP );
			return;
		}
		delete_option( $name );
	}

	/**
	 * Borra los bloqueos vencidos que quedaron en `wp_options` (tarea diaria).
	 */
	public static function purge(): int {
		global $wpdb;
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 5000", $wpdb->esc_like( 'igr_lk_' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = 0;
		foreach ( (array) $rows as $row ) {
			if ( (int) $row['option_value'] < time() ) {
				delete_option( (string) $row['option_name'] );
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Nombre de la opción o la clave de caché de un bloqueo.
	 *
	 * @param string $key Clave.
	 */
	private static function lock_name( string $key ): string {
		return 'igr_lk_' . substr( hash( 'sha256', $key ), 0, 32 );
	}
}
