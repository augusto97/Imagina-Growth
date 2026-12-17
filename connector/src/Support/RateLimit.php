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
	 * Toma un bloqueo atómico por unos segundos (también entre servidores).
	 *
	 * Sin caché de objetos va a `wp_options` con `INSERT IGNORE` y no con `add_option()`: `add_option()` consulta antes
	 * y después hace `INSERT … ON DUPLICATE KEY UPDATE`, así que dos procesos a la vez pueden creer los dos que lo
	 * tomaron (G10). Un bloqueo vencido se toma con un `UPDATE` condicionado, que también es atómico.
	 *
	 * @param string $key Clave (sin datos personales).
	 * @param int    $ttl Segundos que dura si nadie lo suelta.
	 * @return bool true si se tomó.
	 */
	public static function lock( string $key, int $ttl ): bool {
		$name  = self::lock_name( $key );
		$until = time() + max( 1, $ttl );
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $name, $until, self::GROUP, max( 1, $ttl ) );
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, (string) $until ) );
		if ( 1 === (int) $inserted ) {
			return true;
		}
		// Un bloqueo vencido (un proceso que se cayó) lo toma solo uno: el UPDATE que cambia la fila.
		$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", (string) $until, $name, time() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return 1 === (int) $taken;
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
		global $wpdb;
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Borra los bloqueos vencidos que quedaron en `wp_options` (tarea diaria).
	 */
	public static function purge(): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d LIMIT 5000", $wpdb->esc_like( 'igr_lk_' ) . '%', time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
