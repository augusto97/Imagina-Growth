<?php
/**
 * Avisos de cookies que el plugin reconoce y cómo se lee la respuesta (0.1.30, auditoría 0.84.0 S4 y S20).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Consent;

/**
 * Un aviso que no se reconocía se tomaba por «sin aviso»: el sitio quedaba en modo informado y se medía también a quien había
 * dicho que no. Aquí se reconocen por su archivo principal y se leen por su cookie con tres patrones (respondió, aceptó
 * analítica y aceptó marketing) que corren igual en el servidor y en el navegador: `Tracking\PageData` manda **solo** la fila del
 * aviso activo en `igrConfig.consentCookies`. Los casos reales están en `tests/fixtures/consent-banners.json` y los corren las
 * dos suites.
 *
 * Complianz y Cookiebot los leen `ConsentState` y el script. Real Cookie Banner guarda su respuesta con los números internos de
 * cada servicio: sin el plugin WP Consent API no se puede leer, así que no se mide a nadie y se le dice al dueño.
 */
final class Banners {

	/** Nunca coincide: para un patrón mal escrito (se trata como «todavía no responde»). */
	private const NEVER = '(?!)';

	/**
	 * Clave => archivos del plugin, nombre que ve el dueño y patrones. Con la lista de patrones vacía lo lee `ConsentState`; sin
	 * ella (null), no se puede leer.
	 */
	private const KNOWN = array(
		'cookieyes'          => array(
			'files' => array( 'cookie-law-info/cookie-law-info.php', 'webtoffee-gdpr-cookie-consent/cookie-law-info.php' ),
			'name'  => 'CookieYes',
			// El segundo caso es el de antes de la 3.0: crea las casillas al cargar, así que solo cuentan con el aviso respondido.
			'row'   => array(
				'cookieyes-consent=|viewed_cookie_policy=',
				'cookieyes-consent=[^;]*analytics:yes|^(?=.*viewed_cookie_policy=yes).*checkbox-(analytics|non-necessary)=yes',
				'cookieyes-consent=[^;]*advertisement:yes|^(?=.*viewed_cookie_policy=yes).*checkbox-advertisement=yes',
			),
		),
		'cookie_notice'      => array(
			'files' => array( 'cookie-notice/cookie-notice.php' ),
			'name'  => 'Cookie Notice',
			'row'   => array( 'cookie_notice_accepted=|hu-consent=', 'cookie_notice_accepted=true|hu-consent=[^;]*"3":true', 'cookie_notice_accepted=true|hu-consent=[^;]*"4":true' ),
		),
		'moove'              => array(
			'files' => array( 'gdpr-cookie-compliance/moove-gdpr.php' ),
			'name'  => 'GDPR Cookie Compliance',
			'row'   => array( 'moove_gdpr_popup=', 'moove_gdpr_popup=[^;]*"thirdparty":"?1', 'moove_gdpr_popup=[^;]*"advanced":"?1' ),
		),
		'borlabs'            => array(
			'files' => array( 'borlabs-cookie/borlabs-cookie.php' ),
			'name'  => 'Borlabs Cookie',
			'row'   => array( 'borlabs-cookie=', 'borlabs-cookie=[^;]*"statistics":\["', 'borlabs-cookie=[^;]*"marketing":\["' ),
		),
		'iubenda'            => array(
			'files' => array( 'iubenda-cookie-law-solution/iubenda_cookie_solution.php' ),
			'name'  => 'iubenda',
			// Por propósitos (4 medición, 5 marketing) o, sin ellos, un solo sí o no.
			'row'   => array( '_iub_cs-\d+=', '_iub_cs-\d+=(?:[^;]*"4":true|(?![^;]*"purposes")[^;]*"consent":true)', '_iub_cs-\d+=(?:[^;]*"5":true|(?![^;]*"purposes")[^;]*"consent":true)' ),
		),
		'wp_cookie_consent'  => array(
			'files' => array( 'gdpr-cookie-consent/gdpr-cookie-consent.php' ),
			'name'  => 'WP Cookie Consent',
			'row'   => array( 'wpl_viewed_cookie=|wpl_user_preference=', 'wpl_user_preference=[^;]*"analytics":"yes"', 'wpl_user_preference=[^;]*"marketing":"yes"' ),
		),
		'complianz'          => array(
			'files' => array( 'complianz-gdpr/complianz-gpdr.php', 'complianz-gdpr-premium/complianz-gpdr-premium.php' ),
			'name'  => 'Complianz',
			'row'   => array(),
		),
		'cookiebot'          => array(
			'files' => array( 'cookiebot/cookiebot.php' ),
			'name'  => 'Cookiebot',
			'row'   => array(),
		),
		'real_cookie_banner' => array(
			'files' => array( 'real-cookie-banner/index.php', 'real-cookie-banner-pro/index.php' ),
			'name'  => 'Real Cookie Banner',
			'row'   => null,
		),
	);

	/**
	 * Avisos activos en el sitio (sin consultas: la lista de plugins activos es autocargada).
	 *
	 * @return list<string> Claves de `KNOWN`.
	 */
	public static function active(): array {
		$plugins = array_map( 'strval', (array) get_option( 'active_plugins', array() ) );
		if ( is_multisite() ) {
			$plugins = array_merge( $plugins, array_map( 'strval', array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
		}
		$found = array();
		foreach ( self::KNOWN as $key => $banner ) {
			if ( array() !== array_intersect( $banner['files'], $plugins ) || self::loaded( $key ) ) {
				$found[] = $key;
			}
		}
		return $found;
	}

	/**
	 * ¿Está cargado aunque su carpeta tenga otro nombre?
	 *
	 * @param string $key Clave.
	 */
	private static function loaded( string $key ): bool {
		return match ( $key ) {
			'cookieyes'          => defined( 'CLI_VERSION' ) || defined( 'CKY_APP_VERSION' ) || class_exists( 'Cookie_Law_Info', false ),
			'complianz'          => defined( 'cmplz_plugin' ) || class_exists( 'COMPLIANZ', false ),
			'cookiebot'          => defined( 'CYBOT_COOKIEBOT_VERSION' ) || class_exists( 'Cybot\\Cookiebot\\Lib\\Cookiebot_WP', false ) || function_exists( 'cookiebot_active' ),
			'real_cookie_banner' => defined( 'RCB_VERSION' ) || class_exists( 'DevOwl\\RealCookieBanner\\Core', false ),
			default              => false,
		};
	}

	/**
	 * Cómo leer la respuesta de los avisos activos: `[nombre, respondió, aceptó analítica, aceptó marketing]`.
	 *
	 * @return list<array{0:string, 1:string, 2:string, 3:string}>
	 */
	public static function rows(): array {
		$rows = array();
		foreach ( self::active() as $key ) {
			$row = self::KNOWN[ $key ]['row'];
			if ( is_array( $row ) && array() !== $row ) {
				$rows[] = array_merge( array( self::source( $key ) ), $row );
			}
		}
		/**
		 * Permite enseñarle al plugin otro aviso de cookies: `[nombre, respondió, aceptó analítica, aceptó marketing]`. Los patrones
		 * se buscan en las cookies ya legibles (`nombre=valor; otro=valor`), en el servidor y en el navegador.
		 *
		 * @param list<array{0:string, 1:string, 2:string, 3:string}> $rows Avisos activos que se leen por su cookie.
		 */
		$rows = (array) apply_filters( 'igr_consent_cookies', $rows );
		$out  = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && array_is_list( $row ) && 4 === count( $row ) && 4 === count( array_filter( $row, static fn( mixed $part ): bool => is_string( $part ) && '' !== $part ) ) ) {
				$out[] = array( mb_substr( $row[0], 0, 40 ), self::pattern( $row[1] ), self::pattern( $row[2] ), self::pattern( $row[3] ) );
			}
		}
		return $out;
	}

	/**
	 * La respuesta del visitante según esas filas, o null si todavía no responde.
	 *
	 * @param list<array{0:string, 1:string, 2:string, 3:string}> $rows    Filas.
	 * @param array<string, mixed>                                  $cookies Cookies de la petición.
	 * @return array{analytics: bool, marketing: bool, source: string}|null
	 */
	public static function read( array $rows, array $cookies ): ?array {
		$text = '';
		foreach ( $cookies as $name => $value ) {
			if ( is_string( $value ) ) {
				$text .= $name . '=' . rawurldecode( wp_unslash( $value ) ) . '; ';
			}
		}
		$has = static fn( string $pattern ): bool => 1 === preg_match( self::delimited( $pattern ), $text );
		foreach ( $rows as [ $source, $seen, $analytics, $marketing ] ) {
			if ( $has( $seen ) ) {
				return array(
					'analytics' => $has( $analytics ),
					'marketing' => $has( $marketing ),
					'source'    => $source,
				);
			}
		}
		return null;
	}

	/**
	 * ¿Se puede leer la respuesta de este aviso?
	 *
	 * @param string $source Nombre en los eventos (`ConsentState::banner()`).
	 */
	public static function readable( string $source ): bool {
		$key = str_replace( '-', '_', $source );
		return ! isset( self::KNOWN[ $key ] ) || null !== self::KNOWN[ $key ]['row'];
	}

	/**
	 * Nombre que conoce el dueño.
	 *
	 * @param string $source Nombre en los eventos.
	 */
	public static function name( string $source ): string {
		return 'wp-consent-api' === $source ? 'WP Consent API' : ( self::KNOWN[ str_replace( '-', '_', $source ) ]['name'] ?? $source );
	}

	/**
	 * Nombre en los eventos (`context.consent.source`).
	 *
	 * @param string $key Clave.
	 */
	public static function source( string $key ): string {
		return str_replace( '_', '-', $key );
	}

	/**
	 * Un patrón que no compila rompería el script en el navegador.
	 *
	 * @param string $pattern Patrón.
	 */
	private static function pattern( string $pattern ): string {
		return false === @preg_match( self::delimited( $pattern ), '' ) ? self::NEVER : $pattern; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Es la forma de saber si compila.
	}

	/**
	 * El patrón listo para PHP.
	 *
	 * @param string $pattern Patrón.
	 */
	private static function delimited( string $pattern ): string {
		return '~' . str_replace( '~', '\~', $pattern ) . '~';
	}
}
