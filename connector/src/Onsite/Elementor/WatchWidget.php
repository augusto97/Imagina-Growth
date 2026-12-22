<?php
/**
 * Widget de Elementor «Avísame cuando vuelva» (0.1.27).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite\Elementor;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Métodos de la API de Elementor.

/**
 * El mismo HTML de `[igr_avisame]` en una ficha hecha con Elementor.
 */
final class WatchWidget extends SlotWidget {

	public function get_name(): string {
		return 'igr_avisame';
	}

	public function get_title(): string {
		return __( 'Avísame cuando vuelva', 'imagina-growth' );
	}

	public function get_icon(): string {
		return 'eicon-email-field';
	}

	protected function slot(): string {
		return 'watch';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function fields(): array {
		return array(
			'product_id' => array( __( 'Producto (ID, opcional)', 'imagina-growth' ), 'text' ),
			'price_drop' => array(
				__( 'Cuando hay stock', 'imagina-growth' ),
				'select',
				array(
					''  => __( 'No mostrar nada', 'imagina-growth' ),
					'1' => __( '«Avísame si baja de precio»', 'imagina-growth' ),
				),
			),
		);
	}
}
