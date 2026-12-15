<?php
/**
 * Avisos del navegador a compradores: encola `igr-push.js` (0.1.20, hub 0.57.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Con `ps` encendido (el push del hub en `onsite.push` y el interruptor «Avisos del navegador» de «En el sitio»), el
 * plugin encola `assets/igr-push.js` en las páginas públicas junto al tracker. El HTML no cambia: es el mismo
 * archivo para todos. En el navegador, `window.igrPush` deja que «Avísame» (igr-w-commerce.js) ofrezca «Avísame en
 * este navegador», y en el carrito y el pago aparece una tarjeta discreta que pide el permiso solo si la persona
 * toca «Sí, avísame». El service worker lo sirve `Tracking\PushWorker` en `/?igr_sw=1`. El plugin no llama al hub.
 */
final class BrowserPush {

	public const HANDLE = 'igr-push';

	/**
	 * Registra el encolado (solo con WooCommerce: `Plugin::register_collectors`).
	 */
	public static function register(): void {
		if ( TrackerConfig::on( 'ps' ) ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 21 );
		}
	}

	/**
	 * Junto al tracker (que respeta las exclusiones por rol): sin tracker no hay `aid`, consentimiento ni widgets.
	 */
	public static function enqueue(): void {
		if ( ! TrackerConfig::on( 'ps' ) || ! wp_script_is( 'igr-tracker', 'registered' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/igr-push.js', IGR_PLUGIN_FILE ),
			array( 'igr-tracker' ),
			IGR_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Llave pública VAPID que mandó el hub en `push` de `/v1/s/config` (solo para mostrar el estado en el admin; el
	 * navegador la recibe en `widgets.json`). Vacía si el hub no tiene el push encendido.
	 */
	public static function public_key(): string {
		$remote = get_option( RemoteConfig::OPTION, array() );
		$key    = is_array( $remote ) && is_array( $remote['push'] ?? null ) ? ( $remote['push']['public_key'] ?? '' ) : '';
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{20,200}$/', $key ) ? $key : '';
	}
}
