<?php
/**
 * Service worker de los avisos del navegador en el dominio de la tienda (0.1.20, hub 0.57.0, api-connector.md §7.2).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tracking;

use ImaginaGrowth\Connector\Connection\Connection;

/**
 * `GET /?igr_sw=1`: un service worker solo se puede registrar desde el mismo origen de la página, así que lo sirve el
 * plugin. Se atiende en `init` con prioridad 0, antes de cualquier salida del tema. El cuerpo es una línea
 * `self.IGR={h:"<base de ingesta>",k:"<clave pública del sitio>"};` seguida de `assets/igr-push-sw.js`: el mismo para
 * todos los visitantes (sin cookies ni sesión). `igr-push.js` lo registra con el scope `/igr-push/`, que no tiene
 * páginas: nunca controla la tienda ni choca con otro service worker del sitio. Se sirve siempre que el sitio esté
 * conectado, aunque el push esté apagado (los navegadores ya suscritos siguen mostrando los avisos y su baja). Sin
 * conexión o sin el archivo, la petición sigue como una página normal.
 */
final class PushWorker {

	public const QUERY = 'igr_sw';

	/**
	 * Cabeceras de la especificación (más `noindex`: no es una página).
	 *
	 * @var array<string, string>
	 */
	public const HEADERS = array(
		'Content-Type'           => 'application/javascript; charset=utf-8',
		'Cache-Control'          => 'public, max-age=3600',
		'X-Content-Type-Options' => 'nosniff',
		'X-Robots-Tag'           => 'noindex',
	);

	/**
	 * Registra el hook (solo conectado: `Plugin::register_collectors`).
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_serve' ), 0 );
	}

	/**
	 * Sirve el service worker y termina la petición.
	 */
	public static function maybe_serve(): void {
		if ( ! isset( $_GET[ self::QUERY ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Archivo público e idéntico para todos.
			return;
		}
		$res = self::response();
		if ( null === $res ) {
			return;
		}
		// La caché de página no lo guarda: algunas agregan un comentario HTML al final y lo romperían; el navegador
		// sí lo guarda una hora (cabeceras) y el archivo se lee del disco sin consultas.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constante estándar de los plugins de caché.
		}
		do_action( 'litespeed_control_set_nocache', 'imagina-growth service worker' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook de LiteSpeed Cache.
		status_header( 200 );
		if ( ! headers_sent() ) {
			foreach ( $res['headers'] as $name => $value ) {
				header( $name . ': ' . $value );
			}
		}
		echo $res['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JavaScript propio del plugin; la línea de configuración va con wp_json_encode.
		exit;
	}

	/**
	 * Cabeceras y cuerpo, o null si el sitio no está conectado o falta el archivo (sin efectos: se prueba aparte).
	 *
	 * @return array{headers: array<string, string>, body: string}|null
	 */
	public static function response(): ?array {
		if ( ! Connection::is_connected() ) {
			return null;
		}
		// La copia de `igr_state` (autocargada); recién conectado o actualizado, los datos de la conexión.
		$trk  = TrackerConfig::get();
		$data = null === $trk ? Connection::data() : array();
		$ep   = (string) ( null !== $trk ? ( $trk['ep'] ?? '' ) : ( $data['endpoints']['ingest_browser'] ?? '' ) );
		$key  = (string) ( null !== $trk ? ( $trk['key'] ?? '' ) : ( $data['public_key'] ?? '' ) );
		$base = TrackerConfig::origin( $ep );
		$file = IGR_PLUGIN_DIR . '/assets/igr-push-sw.js';
		if ( '' === $base || '' === $key || ! is_readable( $file ) ) {
			return null;
		}
		$script = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local del plugin.
		if ( false === $script || '' === $script ) {
			return null;
		}
		return array(
			'headers' => self::HEADERS,
			'body'    => self::config_line( $base, $key ) . "\n" . $script,
		);
	}

	/**
	 * La línea que va antes del service worker: base de ingesta y clave pública del sitio.
	 *
	 * @param string $base Origen de la ingesta del navegador (`https://in.growth.imagina.cloud`).
	 * @param string $key  Clave pública del sitio.
	 */
	public static function config_line( string $base, string $key ): string {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG;
		return 'self.IGR={h:' . wp_json_encode( $base, $flags ) . ',k:' . wp_json_encode( $key, $flags ) . '};';
	}
}
