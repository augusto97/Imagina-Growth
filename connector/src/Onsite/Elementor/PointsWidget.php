<?php
/**
 * Widget de Elementor «Gana N puntos» (0.1.27).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite\Elementor;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Métodos de la API de Elementor.

/**
 * El mismo HTML de `[igr_puntos]` en una ficha hecha con Elementor.
 */
final class PointsWidget extends SlotWidget {

	public function get_name(): string {
		return 'igr_puntos';
	}

	public function get_title(): string {
		return __( 'Gana N puntos', 'imagina-growth' );
	}

	public function get_icon(): string {
		return 'eicon-star-o';
	}

	protected function slot(): string {
		return 'product_points';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function fields(): array {
		return array(
			'product_id' => array( __( 'Producto (ID, opcional)', 'imagina-growth' ), 'text' ),
		);
	}
}
