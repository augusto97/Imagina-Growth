<?php
/**
 * Widget de Elementor «Ayuda del negocio».
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite\Elementor;

use ImaginaGrowth\Connector\Onsite\HelpSlots;

// phpcs:disable Squiz.Commenting.FunctionComment.Missing -- Métodos de la API de Elementor.

/**
 * El buscador de la página de ayuda (o un botón, o un enlace) en Elementor (0.1.32).
 */
final class HelpWidget extends SlotWidget {

	public function get_name(): string {
		return 'igr_help';
	}

	public function get_title(): string {
		return __( 'Ayuda del negocio', 'imagina-growth' );
	}

	public function get_icon(): string {
		return 'eicon-help-o';
	}

	protected function slot(): string {
		return 'help';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function fields(): array {
		$yes_no = array(
			'1' => __( 'Sí', 'imagina-growth' ),
			'0' => __( 'No', 'imagina-growth' ),
		);
		return array(
			'style'   => array(
				__( 'Cómo se ve', 'imagina-growth' ),
				'select',
				array(
					'search' => __( 'Buscador', 'imagina-growth' ),
					'button' => __( 'Botón', 'imagina-growth' ),
					'link'   => __( 'Enlace', 'imagina-growth' ),
				),
			),
			'label'   => array( __( 'Texto (vacío: el título de tu página de ayuda)', 'imagina-growth' ), 'text' ),
			'topics'  => array( __( 'Mostrar los temas debajo del buscador', 'imagina-growth' ), 'select', $yes_no ),
			'new_tab' => array( __( 'Abrir en otra pestaña', 'imagina-growth' ), 'select', array_reverse( $yes_no, true ) ),
		);
	}

	protected function render(): void {
		$settings = $this->get_settings_for_display();
		echo HelpSlots::help( is_array( $settings ) ? $settings : array() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- help() escapa cada dirección y cada texto.
	}
}
