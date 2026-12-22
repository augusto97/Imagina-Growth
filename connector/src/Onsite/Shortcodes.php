<?php
/**
 * Shortcodes de los slots (connector/CLAUDE.md §10).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

/**
 * `[igr_form id=""]`, `[igr_quiz id=""]`, `[igr_reco type=""]`, `[igr_reviews]`,
 * `[igr_loyalty]`, `[igr_program]` (0.30.0), `[igr_banner placement=""]`, desde el 0.1.19,
 * `[igr_preguntas id=""]` (HTML del servidor, no un slot: `ProductQa`) y, desde el 0.1.27, `[igr_avisame]`
 * e `[igr_puntos]` para una ficha que no usa los ganchos de WooCommerce.
 */
final class Shortcodes {

	public const TAGS = array(
		'igr_form'    => 'form',
		'igr_quiz'    => 'quiz',
		'igr_reco'    => 'reco',
		'igr_reviews' => 'reviews',
		'igr_loyalty' => 'loyalty',
		'igr_program' => 'program',
		'igr_banner'  => 'banner',
		'igr_avisame' => 'watch',
		'igr_puntos'  => 'product_points',
	);

	/**
	 * Registra los shortcodes.
	 */
	public static function register(): void {
		foreach ( self::TAGS as $tag => $method ) {
			add_shortcode(
				$tag,
				static function ( mixed $atts ) use ( $method ): string {
					return Slots::$method( is_array( $atts ) ? $atts : array() );
				}
			);
		}
		add_shortcode( 'igr_preguntas', array( ProductQa::class, 'shortcode' ) );
	}
}
