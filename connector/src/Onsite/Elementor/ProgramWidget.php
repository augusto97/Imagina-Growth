<?php
/**
 * Widget de Elementor «Programa de recompensas» (0.30.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite\Elementor;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Métodos de la API de Elementor.

/**
 * Slot `program` en Elementor: la página del programa de puntos.
 */
final class ProgramWidget extends SlotWidget {

	public function get_name(): string {
		return 'igr_program';
	}

	public function get_title(): string {
		return __( 'Programa de recompensas', 'imagina-growth' );
	}

	public function get_icon(): string {
		return 'eicon-price-list';
	}

	protected function slot(): string {
		return 'program';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function fields(): array {
		return array();
	}
}
