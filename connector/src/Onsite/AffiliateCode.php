<?php
/**
 * Código de un solo uso por clic para afiliados: encola `igr-aff.js` (0.1.19, hub 0.56.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Con `aff` encendido (al menos un afiliado activo con códigos únicos en el hub y el interruptor de «En el sitio»), el
 * plugin encola `assets/igr-aff.js` en todas las páginas públicas junto al tracker. El HTML no cambia (es el mismo
 * archivo para todos y en caché): el navegador lee `?ref=`, pide el código al hub, deja la cookie `igr_cpn` y
 * `PendingCoupon` lo aplica en el carrito. Sin `?ref=` no hace nada. El plugin no llama al hub.
 */
final class AffiliateCode {

	public const HANDLE = 'igr-aff';

	/**
	 * Registra el encolado (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		if ( TrackerConfig::on( 'aff' ) ) {
			add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 21 );
		}
	}

	/**
	 * Junto al tracker (que respeta las exclusiones por rol): sin tracker no hay `aid` ni consentimiento que leer.
	 */
	public static function enqueue(): void {
		if ( ! TrackerConfig::on( 'aff' ) || ! wp_script_is( 'igr-tracker', 'registered' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/igr-aff.js', IGR_PLUGIN_FILE ),
			array( 'igr-tracker' ),
			IGR_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}
}
