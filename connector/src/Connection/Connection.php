<?php
/**
 * Estado de la conexión con el hub.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Connection;

use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Support\Crypto;
use ImaginaGrowth\Connector\Support\Logger;

/**
 * Lee y guarda `igr_connection` (autoload = no, secreto cifrado) y el estado mínimo
 * autocargado `igr_state` (< 1 KB) que decide si se registran los recolectores
 * sin consultas extra en cada petición.
 */
final class Connection {

	public const OPTION       = 'igr_connection';
	public const STATE_OPTION = 'igr_state';
	public const ROTATION_TTL = DAY_IN_SECONDS;

	/**
	 * Caché por petición.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Estado mínimo autocargado.
	 *
	 * @return array{site_id?:string, db?:string, pv?:string, checked_at?:int, cp?:string}
	 */
	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Actualiza claves del estado mínimo.
	 *
	 * @param array<string, mixed> $changes Cambios (null borra la clave).
	 */
	public static function update_state( array $changes ): void {
		$state = self::state();
		foreach ( $changes as $k => $v ) {
			if ( null === $v ) {
				unset( $state[ $k ] );
			} else {
				$state[ $k ] = $v;
			}
		}
		update_option( self::STATE_OPTION, $state, true );
	}

	/**
	 * ¿Está conectado? (sin consultas: usa la opción autocargada).
	 */
	public static function is_connected(): bool {
		return '' !== self::site_id();
	}

	/**
	 * Dirección del sitio para compararla y mostrarla: sin esquema, `www.` ni barra final. Sale de la opción y no de
	 * `home_url()`, que los plugins de idiomas cambian en cada petición.
	 */
	public static function address(): string {
		$url = strtolower( trim( (string) get_option( 'home' ) ) );
		return untrailingslashit( (string) preg_replace( '#^(?:https?://)?(?:www\.)?#', '', $url ) );
	}

	/**
	 * ¿Es una copia de prueba de otro sitio? (0.1.30, docs/api-connector.md §4.3). Lo respondió el dueño en el hub para **esta**
	 * dirección. Se guarda con la dirección: si la copia se publica encima del sitio real, o al revés, la marca no viaja con la
	 * base de datos. Sin consultas: sale del estado autocargado.
	 *
	 * En una copia no se registra ni se envía nada y no se carga nada en el navegador; las claves siguen, para poder corregir la
	 * respuesta, y cada hora se pregunta si cambió (`SiteCollector::heartbeat`).
	 */
	public static function is_copy(): bool {
		$copy = self::state()['cp'] ?? '';
		return '' !== $copy && self::address() === $copy;
	}

	/**
	 * El hub dijo que esta dirección es una copia de prueba: se borra lo que alcanzó a registrarse y se deja de enviar.
	 */
	public static function mark_copy(): void {
		if ( self::is_copy() ) {
			return;
		}
		self::update_state( array( 'cp' => self::address() ) );
		Outbox::clear();
		Logger::info( 'Esta dirección es una copia de prueba del sitio conectado: aquí no se registra ni se envía nada.' );
	}

	/**
	 * Ya no es una copia (o nunca lo fue en esta dirección): se vuelve a registrar y a enviar sin esperar.
	 */
	public static function clear_copy(): void {
		if ( ! isset( self::state()['cp'] ) ) {
			return;
		}
		self::update_state( array( 'cp' => null ) );
		Flusher::forget_failures();
		Scheduler::ensure_recurring();
		Runner::continue_pending();
	}

	/**
	 * Entorno de WordPress si no es producción (`staging`, `development` o `local`): ayuda al hub a reconocer una copia.
	 */
	public static function environment(): string {
		/**
		 * Permite corregir el entorno que se le dice al hub.
		 *
		 * @param string $environment `wp_get_environment_type()`.
		 */
		$environment = (string) apply_filters( 'igr_environment', function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '' );
		return 'production' !== $environment && 1 === preg_match( '/^[a-z]{3,20}$/', $environment ) ? $environment : '';
	}

	/**
	 * ID del sitio (`st_…`) o cadena vacía.
	 */
	public static function site_id(): string {
		$state = self::state();
		return isset( $state['site_id'] ) && is_string( $state['site_id'] ) ? $state['site_id'] : '';
	}

	/**
	 * Datos completos de la conexión.
	 *
	 * @return array<string, mixed>
	 */
	public static function data(): array {
		if ( null === self::$cache ) {
			$data        = get_option( self::OPTION, array() );
			self::$cache = is_array( $data ) ? $data : array();
		}
		return self::$cache;
	}

	/**
	 * Secreto actual en claro.
	 */
	public static function secret(): string {
		$data = self::data();
		if ( empty( $data['secret'] ) || ! is_string( $data['secret'] ) ) {
			return '';
		}
		return (string) Crypto::decrypt( $data['secret'] );
	}

	/**
	 * Secretos válidos para verificar comandos: el actual y el anterior durante 24 h.
	 *
	 * @return list<string>
	 */
	public static function valid_secrets(): array {
		$secrets = array( self::secret() );
		$data    = self::data();
		if ( ! empty( $data['previous_secret'] ) && (int) ( $data['previous_secret_expires_at'] ?? 0 ) > time() ) {
			$secrets[] = (string) Crypto::decrypt( (string) $data['previous_secret'] );
		}
		return array_values( array_filter( $secrets ) );
	}

	/**
	 * Versiones de la firma que anunció el hub (`signature.versions` del canje y de `/v1/s/config`,
	 * docs/api-connector.md §2.3). Un hub que no dice nada (anterior a la firma v2) solo entiende v1.
	 *
	 * @return list<int>
	 */
	public static function hub_signature_versions(): array {
		$data     = self::data();
		$versions = $data['hub_signature'] ?? null;
		if ( ! is_array( $versions ) ) {
			return array( 1 );
		}
		$versions = array_values( array_intersect( array( 1, 2 ), array_map( 'intval', $versions ) ) );
		return array() === $versions ? array( 1 ) : $versions;
	}

	/**
	 * Versión con la que el plugin firma lo que manda al hub: v2 solo si el hub la anunció.
	 */
	public static function signature_version(): int {
		return in_array( 2, self::hub_signature_versions(), true ) ? 2 : 1;
	}

	/**
	 * ¿Se aceptan todavía comandos firmados con v1? Sí, salvo que el hub anuncie que ya no usa la v1.
	 */
	public static function accepts_v1(): bool {
		return in_array( 1, self::hub_signature_versions(), true );
	}

	/**
	 * Guarda lo que anunció el hub sobre la firma (`signature` de su respuesta; null si no dijo nada).
	 *
	 * @param mixed $signature Valor de `signature` en la respuesta del hub.
	 */
	public static function remember_hub_signature( mixed $signature ): void {
		$versions = self::signature_versions_from( $signature );
		$data     = self::data();
		if ( array() === $data || ( $data['hub_signature'] ?? null ) === $versions ) {
			return;
		}
		$data['hub_signature'] = $versions;
		update_option( self::OPTION, $data, false );
		self::$cache = $data;
	}

	/**
	 * Versiones conocidas (1 y 2) de `signature.versions`, o null si el hub no las dijo.
	 *
	 * @param mixed $signature Valor de `signature`.
	 * @return list<int>|null
	 */
	private static function signature_versions_from( mixed $signature ): ?array {
		if ( ! is_array( $signature ) || ! is_array( $signature['versions'] ?? null ) ) {
			return null;
		}
		$versions = array_values( array_intersect( array( 1, 2 ), array_map( 'intval', $signature['versions'] ) ) );
		return array() === $versions ? null : $versions;
	}

	/**
	 * Endpoint por nombre (`ingest_server`, `ingest_browser`, `api`).
	 *
	 * @param string $name Nombre.
	 */
	public static function endpoint( string $name ): string {
		$data = self::data();
		$url  = $data['endpoints'][ $name ] ?? '';
		return is_string( $url ) ? $url : '';
	}

	/**
	 * URL de la API del hub (para /v1/s/config, /v1/s/catalog/hashes y /v1/s/backfill).
	 *
	 * @param string $path Ruta relativa (`v1/s/config`).
	 */
	public static function api_url( string $path ): string {
		$ingest = self::endpoint( 'ingest_server' );
		// Los endpoints firmados /v1/s/* viven junto a la ingesta del servidor.
		if ( '' !== $ingest && str_starts_with( $path, 'v1/s/' ) ) {
			return rtrim( $ingest, '/' ) . '/' . substr( $path, strlen( 'v1/s/' ) );
		}
		$api = self::endpoint( 'api' );
		$api = '' !== $api ? $api : self::hub_url();
		return rtrim( $api, '/' ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * URL base del hub.
	 */
	public static function hub_url(): string {
		return rtrim( (string) ( defined( 'IGR_HUB_URL' ) ? IGR_HUB_URL : 'https://growth.imagina.cloud' ), '/' );
	}

	/**
	 * ¿Es una URL del hub? (auditoría G11). Por `https` (en `http` solo con un hub local o un WordPress de desarrollo)
	 * y en el dominio de `hub_url()`, un subdominio suyo o uno hermano (`in.growth.imagina.cloud` junto a
	 * `growth.imagina.cloud`). Así lo que manda el hub (endpoints del canje, enlace de descarga, origen del tracker) no
	 * puede llevar los lotes firmados ni a los visitantes a otro servidor.
	 *
	 * @param string $url URL.
	 */
	public static function is_hub_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		$hub   = wp_parse_url( self::hub_url() );
		if ( ! is_array( $parts ) || ! is_array( $hub ) || empty( $parts['host'] ) || empty( $hub['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && self::is_local_hub() ) ) {
			return false;
		}
		$host     = strtolower( (string) $parts['host'] );
		$hub_host = strtolower( (string) $hub['host'] );
		$labels   = explode( '.', $hub_host );
		$bases    = array( $hub_host );
		if ( count( $labels ) >= 3 ) {
			$bases[] = implode( '.', array_slice( $labels, 1 ) );
		}
		foreach ( $bases as $base ) {
			if ( $host === $base || str_ends_with( $host, '.' . $base ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Hub de desarrollo: un WordPress `local`/`development` o un hub en `localhost`, `*.test`, `*.local` o una IP
	 * privada (ahí se permite `http`).
	 */
	public static function is_local_hub(): bool {
		$host  = strtolower( (string) wp_parse_url( self::hub_url(), PHP_URL_HOST ) );
		$local = ( function_exists( 'wp_get_environment_type' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) )
			|| 'localhost' === $host
			|| 1 === preg_match( '/\.(test|local|localhost|internal)$/', $host )
			|| ( false !== filter_var( $host, FILTER_VALIDATE_IP ) && false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
		/**
		 * ¿Es un hub de desarrollo, donde se acepta `http`?
		 *
		 * @param bool $local Lo que detectó el plugin.
		 */
		return (bool) apply_filters( 'igr_local_hub', $local );
	}

	/**
	 * Guarda una conexión nueva (respuesta del canje).
	 *
	 * @param array<string, mixed> $response Respuesta de /api/connect/exchange.
	 */
	public static function store( array $response ): void {
		$data = array(
			'site_id'                    => (string) $response['site_id'],
			'public_key'                 => (string) ( $response['public_key'] ?? '' ),
			'secret'                     => Crypto::encrypt( (string) $response['secret'] ),
			'previous_secret'            => null,
			'previous_secret_expires_at' => null,
			'workspace'                  => is_array( $response['workspace'] ?? null ) ? $response['workspace'] : array(),
			'endpoints'                  => is_array( $response['endpoints'] ?? null ) ? $response['endpoints'] : array(),
			'hub_url'                    => self::hub_url(),
			'connected_at'               => time(),
			'hub_signature'              => self::signature_versions_from( $response['signature'] ?? null ),
		);
		update_option( self::OPTION, $data, false );
		self::$cache = $data;
		self::update_state(
			array(
				'site_id' => $data['site_id'],
				'cp'      => null,
			)
		);
		\ImaginaGrowth\Connector\Tracking\TrackerConfig::rebuild();
	}

	/**
	 * Pasa la ingesta al dominio principal del hub (el de la API), que atiende las mismas rutas `/v1/s` y `/v1/b`.
	 * Se usa cuando el host de ingesta que dio el hub no existe en el DNS (p. ej. falta el registro `in.<dominio>`).
	 *
	 * @return bool true si cambió algo.
	 */
	public static function use_hub_host_for_ingest(): bool {
		$data      = self::data();
		$base      = rtrim( self::endpoint( 'api' ), '/' );
		$base      = '' !== $base ? $base : self::hub_url();
		$want      = array(
			'ingest_server'  => $base . '/v1/s',
			'ingest_browser' => $base . '/v1/b',
		);
		$endpoints = is_array( $data['endpoints'] ?? null ) ? $data['endpoints'] : array();
		if ( ( $endpoints['ingest_server'] ?? '' ) === $want['ingest_server'] && ( $endpoints['ingest_browser'] ?? '' ) === $want['ingest_browser'] ) {
			return false;
		}
		$data['endpoints']          = array_merge( $endpoints, $want );
		$data['endpoints_repaired'] = time();
		update_option( self::OPTION, $data, false );
		self::$cache = $data;
		\ImaginaGrowth\Connector\Tracking\TrackerConfig::rebuild();
		return true;
	}

	/**
	 * Rota el secreto: el nuevo pasa a actual y el anterior vale 24 h.
	 *
	 * @param string $new_secret Secreto nuevo (`sk_…`).
	 */
	public static function rotate( string $new_secret ): void {
		$data                               = self::data();
		$data['previous_secret']            = $data['secret'] ?? null;
		$data['previous_secret_expires_at'] = time() + self::ROTATION_TTL;
		$data['secret']                     = Crypto::encrypt( $new_secret );
		$data['rotated_at']                 = time();
		update_option( self::OPTION, $data, false );
		self::$cache = $data;
	}

	/**
	 * Borra las claves.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
		delete_option( RemoteConfig::OPTION );
		self::$cache = null;
		self::update_state(
			array(
				'site_id' => null,
				'trk'     => null,
				'cp'      => null,
			)
		);
	}

	/**
	 * Limpia la caché por petición (pruebas).
	 */
	public static function flush_cache(): void {
		self::$cache = null;
	}
}
