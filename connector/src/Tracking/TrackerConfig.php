<?php
/**
 * Configuración pública del tracker.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tracking;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Settings;

/**
 * Copia en `igr_state['trk']` (autocargada, < 1 KB) lo que el tracker necesita en
 * cada página: así las páginas cacheables no hacen ninguna consulta extra
 * (connector/CLAUDE.md §13). Se reconstruye al conectar, al leer /v1/s/config y
 * al guardar los ajustes.
 */
final class TrackerConfig {

	/**
	 * Reconstruye la copia.
	 */
	public static function rebuild(): void {
		if ( ! Connection::is_connected() ) {
			Connection::update_state( array( 'trk' => null ) );
			return;
		}
		$data     = Connection::data();
		$settings = Settings::all();
		$remote   = get_option( RemoteConfig::OPTION, array() );
		$remote   = is_array( $remote ) ? $remote : array();
		$browser  = (string) ( $data['endpoints']['ingest_browser'] ?? '' );
		$key      = (string) ( $data['public_key'] ?? '' );
		$origin   = self::origin( $browser );
		$pixels   = array();
		if ( 'full' === ( $remote['measurement']['mode'] ?? '' ) && is_array( $remote['measurement']['pixels'] ?? null ) ) {
			foreach ( array( 'meta', 'tiktok', 'google' ) as $platform ) {
				$id = $remote['measurement']['pixels'][ $platform ] ?? '';
				if ( is_string( $id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{4,40}$/', $id ) ) {
					$pixels[ $platform ] = $id;
				}
			}
		}
		$roles  = $settings['excluded_roles'] ?? null;
		$mode   = (string) ( $remote['consent']['mode'] ?? 'auto' );
		$onsite = is_array( $remote['onsite'] ?? null ) ? $remote['onsite'] : array();
		$free   = is_array( $remote['loyalty']['free_shipping_tiers'] ?? null ) ? $remote['loyalty']['free_shipping_tiers'] : array();
		$help   = is_array( $remote['help'] ?? null ) ? $remote['help'] : array();
		Connection::update_state(
			array(
				'trk' => array(
					'on'    => (bool) $settings['tracker'] && '' !== $browser && '' !== $key,
					'site'  => Connection::site_id(),
					'key'   => $key,
					'ep'    => $browser,
					'wu'    => '' !== $origin && '' !== $key ? $origin . '/p/' . $key . '/widgets.json' : '',
					'px'    => $pixels,
					'wa'    => array(
						'enabled' => (bool) $settings['wa_ref'] && array() !== $settings['wa_numbers'],
						'format'  => (string) $settings['wa_format'],
						'numbers' => array_values( (array) $settings['wa_numbers'] ),
						// El widget de WhatsApp del hub usa la referencia aunque no haya números locales.
						'widgets' => (bool) $settings['wa_ref'],
					),
					'cd'    => (string) $settings['cookie_domain'],
					'cur'   => (string) ( $remote['workspace']['currency'] ?? '' ),
					'co'    => (string) ( $remote['workspace']['country'] ?? '' ),
					'ban'   => (bool) $settings['banner'],
					'cm'    => in_array( $mode, array( 'strict', 'informed' ), true ) ? $mode : 'auto',
					'forms' => (bool) $settings['forms'],
					'roles' => null === $roles ? null : array_values( (array) $roles ),
					'ons'   => self::onsite( $settings, $onsite, $help ),
					// 0.1.27 (hub 0.78.0): niveles que dan envío gratis en el pago (`Onsite\VipShipping`). No llega al navegador.
					'fst'   => array_values( array_filter( $free, 'is_string' ) ),
				),
			)
		);
	}

	/**
	 * Elementos en el sitio activos (connector/CLAUDE.md §10): el ajuste local y, para lo
	 * que depende de un módulo del hub, `onsite` de `/v1/s/config` (`loyalty`, `wallet`,
	 * `product_watch`, `reco_product`, `reco_cart`, desde la 0.1.19 `points_checkout`,
	 * `affiliate_codes` y `product_qa`, y desde la 0.1.20 `push`). Sin esa señal del hub, puntos,
	 * recompensas, saldo, recomendaciones automáticas, canje en el checkout, códigos de afiliado,
	 * preguntas y avisos del navegador quedan apagados para no reservar espacio que nadie va a llenar.
	 *
	 * @param array<string, mixed> $settings Ajustes locales.
	 * @param array<string, mixed> $onsite   Módulos activos según el hub.
	 * @param array<string, mixed> $help     `help` del hub: la página de ayuda y el formulario de casos (0.1.32).
	 * @return array<string, bool>
	 */
	public static function onsite( array $settings, array $onsite, array $help = array() ): array {
		$loyalty = ! empty( $onsite['loyalty'] );
		$watch   = $onsite['product_watch'] ?? true;
		return array(
			'bis'    => (bool) $settings['bis'] && (bool) $watch,
			'pd'     => (bool) $settings['price_drop'] && (bool) $watch,
			'points' => (bool) $settings['points'] && $loyalty,
			'rw'     => (bool) $settings['rewards'] && $loyalty,
			'wallet' => (bool) $settings['wallet'] && ! empty( $onsite['wallet'] ),
			'top'    => (bool) $settings['top_banner'],
			// 0.1.12 (W8): recomendaciones solas en la ficha («Llévalos juntos») y en el carrito.
			'rp'     => (bool) ( $settings['reco_product'] ?? true ) && ! empty( $onsite['reco_product'] ),
			'rc'     => (bool) ( $settings['reco_cart'] ?? true ) && ! empty( $onsite['reco_cart'] ),
			// 0.1.19 (hub 0.56.0): canje de puntos en el checkout, código único por visita de un afiliado (igr-aff.js) y
			// la pestaña «Preguntas frecuentes» de la ficha.
			'pc'     => (bool) ( $settings['points_checkout'] ?? true ) && ! empty( $onsite['points_checkout'] ),
			'aff'    => (bool) ( $settings['affiliate_codes'] ?? true ) && ! empty( $onsite['affiliate_codes'] ),
			'qa'     => (bool) ( $settings['product_qa'] ?? true ) && ! empty( $onsite['product_qa'] ),
			// 0.1.27: los avisos de producto en el hub, sin la casilla local (para `[igr_avisame]`).
			'pw'     => (bool) $watch,
			// 0.1.20 (hub 0.57.0): avisos del navegador (igr-push.js: tarjeta en el carrito y «Avísame en este navegador»).
			'ps'     => (bool) ( $settings['push'] ?? true ) && ! empty( $onsite['push'] ),
			// 0.1.32 (hub 0.91.0): la página de ayuda, el formulario de peticiones, quejas y reclamos, y «Tengo un problema con este
			// pedido» en Mi cuenta, que se enciende aquí y necesita el formulario.
			'hp'     => is_array( $help['page'] ?? null ),
			'cf'     => is_array( $help['form'] ?? null ),
			'oh'     => ! empty( $settings['order_help'] ) && is_array( $help['form'] ?? null ),
		);
	}

	/**
	 * ¿Los avisos de producto están activos en el hub? Un estado guardado por un plugin anterior no lo dice: se supone que
	 * sí, como hacía `bis`.
	 */
	public static function watches(): bool {
		$trk = self::get();
		return null !== $trk && (bool) ( $trk['ons']['pw'] ?? true );
	}

	/**
	 * ¿Está activo un elemento en el sitio? (sin consultas: viene de `igr_state`).
	 *
	 * @param string $key bis, pd, points, rw, wallet, top, rp, rc, pc, aff, qa, ps o pw.
	 */
	public static function on( string $key ): bool {
		$trk = self::get();
		return null !== $trk && ! empty( $trk['on'] ) && '' !== ( $trk['wu'] ?? '' ) && ! empty( $trk['ons'][ $key ] );
	}

	/**
	 * ¿Está encendido un elemento que el servidor pinta sin el tracker? (0.1.19: `qa`, las preguntas de la ficha son
	 * HTML que no necesita JavaScript; 0.1.32: `hp`, `cf` y `oh`). Basta con el sitio conectado y la copia de `igr_state` (sin consultas).
	 *
	 * @param string $key Bandera de `ons`.
	 */
	public static function flag( string $key ): bool {
		$trk = self::get();
		return null !== $trk && ! empty( $trk['ons'][ $key ] );
	}

	/**
	 * Copia guardada, o null si el tracker está apagado, el sitio desconectado o es una copia de prueba (0.1.30): ahí un popup o el
	 * chat crearían contactos y cupones de verdad.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function get(): ?array {
		$state = Connection::state();
		$trk   = $state['trk'] ?? null;
		return is_array( $trk ) && ! empty( $trk['site'] ) && ! Connection::is_copy() ? $trk : null;
	}

	/**
	 * Origen (`https://in.growth.imagina.cloud`) de una URL.
	 *
	 * @param string $url URL.
	 */
	public static function origin( string $url ): string {
		$parts = wp_parse_url( $url );
		// Solo el origen del hub, por https (G11): de ahí se cargan los widgets y el service worker de los avisos.
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! Connection::is_hub_url( $url ) ) {
			return '';
		}
		return ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
	}
}
