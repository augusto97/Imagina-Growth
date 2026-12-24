<?php
/**
 * Widget de Elementor «Peticiones, quejas y reclamos».
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite\Elementor;

use ImaginaGrowth\Connector\Onsite\HelpSlots;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Métodos de la API de Elementor.

/**
 * El botón del formulario de peticiones, quejas y reclamos en Elementor (0.1.32).
 */
final class CaseFormWidget extends SlotWidget {

	public function get_name(): string {
		return 'igr_case_form';
	}

	public function get_title(): string {
		return __( 'Peticiones, quejas y reclamos', 'imagina-growth' );
	}

	public function get_icon(): string {
		return 'eicon-commenting-o';
	}

	protected function slot(): string {
		return 'case_form';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function fields(): array {
		return array(
			'style'   => array(
				__( 'Cómo se ve', 'imagina-growth' ),
				'select',
				array(
					'button' => __( 'Botón', 'imagina-growth' ),
					'link'   => __( 'Enlace', 'imagina-growth' ),
				),
			),
			'label'   => array( __( 'Texto (vacío: el nombre del formulario)', 'imagina-growth' ), 'text' ),
			'new_tab' => array(
				__( 'Abrir en otra pestaña', 'imagina-growth' ),
				'select',
				array(
					'0' => __( 'No', 'imagina-growth' ),
					'1' => __( 'Sí', 'imagina-growth' ),
				),
			),
		);
	}

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		echo HelpSlots::case_form( is_array( $settings ) ? $settings : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- case_form() escapa la dirección y el texto.
	}
}
