<?php
/**
 * Elementor Pro Forms: `elementor_pro/forms/new_record`. (connector/CLAUDE.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors\Forms;

/**
 * Elementor Pro Forms: `elementor_pro/forms/new_record`.
 */
final class ElementorFormsAdapter implements FormAdapter {

	/**
	 * ¿El plugin está activo?
	 */
	public static function available(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/**
	 * Engancha el hook del plugin.
	 */
	public static function register(): void {
		add_action( 'elementor_pro/forms/new_record', array( self::class, 'handle' ), 20, 2 );
	}

	/**
	 * Convierte el envío del plugin en un FormSubmission.
	 *
	 * @param mixed $record  Registro (ElementorPro\Modules\Forms\Classes\Form_Record).
	 * @param mixed $handler Manejador.
	 */
	public static function handle( mixed $record, mixed $handler = null ): void {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}
		$options = self::options( method_exists( $record, 'get_form_settings' ) ? $record->get_form_settings( 'form_fields' ) : null );
		$out     = array();
		foreach ( (array) $record->get( 'fields' ) as $id => $field ) {
			$field = (array) $field;
			$name  = (string) ( $field['id'] ?? $id );
			$out[] = array(
				'name'    => $name,
				'label'   => (string) ( $field['title'] ?? '' ),
				'type'    => (string) ( $field['type'] ?? 'text' ),
				'value'   => $field['raw_value'] ?? ( $field['value'] ?? null ),
				'options' => $options[ $name ] ?? array(),
			);
		}
		$id   = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'id' ) : '';
		$name = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'form_name' ) : '';
		FormCollector::record( new FormSubmission( 'elementor', $id, $name, $out ) );
	}

	/**
	 * Las opciones de cada lista: Elementor las guarda por línea como «Texto|valor» y el envío solo trae el valor.
	 *
	 * @param mixed $fields Campos del diseño (`custom_id`, `field_options`).
	 * @return array<string, array<array-key, string>>
	 */
	private static function options( mixed $fields ): array {
		$out = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field ) {
			$field = (array) $field;
			if ( ! is_string( $field['field_options'] ?? null ) || ! str_contains( $field['field_options'], '|' ) ) {
				continue;
			}
			foreach ( (array) preg_split( '/\R/', $field['field_options'] ) as $line ) {
				$parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
				if ( isset( $parts[1] ) && '' !== $parts[0] ) {
					$out[ (string) ( $field['custom_id'] ?? '' ) ][ $parts[1] ] = $parts[0];
				}
			}
		}
		return $out;
	}
}
