<?php
/**
 * Lo mínimo de Elementor para probar los widgets sin instalarlo (0.1.27).
 *
 * @package ImaginaGrowth\Connector
 */

// phpcs:disable -- Dobles de las clases de Elementor.

namespace Elementor;

if ( ! class_exists( Widget_Base::class ) ) {
	abstract class Widget_Base {
		public array $settings = array();
		public array $controls = array();
		public function get_settings_for_display() {
			return $this->settings;
		}
		public function start_controls_section( $id, $args = array() ) {}
		public function end_controls_section() {}
		public function add_control( $id, $args = array() ) {
			$this->controls[ $id ] = $args;
		}
		public function html( array $settings = array() ): string {
			$this->settings = $settings;
			$this->register_controls();
			ob_start();
			$this->render();
			return (string) ob_get_clean();
		}
	}
	final class Controls_Manager {
		public const TEXT   = 'text';
		public const NUMBER = 'number';
		public const SELECT = 'select';
	}
}
