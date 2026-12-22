<?php
/**
 * Gravity Forms: `gform_after_submission`. (connector/CLAUDE.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors\Forms;

/**
 * Gravity Forms: `gform_after_submission`.
 */
final class GravityFormsAdapter implements FormAdapter {

	/**
	 * ¿El plugin está activo?
	 */
	public static function available(): bool {
		return class_exists( 'GFForms' );
	}

	/**
	 * Engancha el hook del plugin.
	 */
	public static function register(): void {
		add_action( 'gform_after_submission', array( self::class, 'handle' ), 20, 2 );
	}

	/**
	 * Convierte el envío del plugin en un FormSubmission.
	 *
	 * @param mixed $entry Entrada.
	 * @param mixed $form  Formulario.
	 */
	public static function handle( mixed $entry, mixed $form ): void {
		$entry = (array) $entry;
		// Gravity guarda la entrada que su antispam (Akismet, honeypot) marcó y dispara el hook igual (G8).
		if ( 'spam' === (string) ( $entry['status'] ?? '' ) ) {
			return;
		}
		$form = (array) $form;
		$out  = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			$f     = is_object( $field ) ? get_object_vars( $field ) : (array) $field;
			$id    = (string) ( $f['id'] ?? '' );
			$type  = (string) ( $f['type'] ?? 'text' );
			$label = (string) ( $f['label'] ?? '' );
			if ( 'name' === $type ) {
				$out[] = array(
					'name'  => 'first_name',
					'type'  => 'text',
					'value' => $entry[ $id . '.3' ] ?? '',
				);
				$out[] = array(
					'name'  => 'last_name',
					'type'  => 'text',
					'value' => $entry[ $id . '.6' ] ?? '',
				);
				continue;
			}
			$value = $entry[ $id ] ?? null;
			if ( null === $value || '' === $value ) {
				// Casillas y consentimiento guardan cada opción en «id.N».
				$parts = array();
				foreach ( $entry as $k => $v ) {
					if ( is_string( $k ) && str_starts_with( $k, $id . '.' ) && '' !== (string) $v ) {
						$parts[] = $v;
					}
				}
				$value = $parts;
			}
			if ( is_string( $value ) && 'multiselect' === $type ) {
				$list  = json_decode( $value, true );
				$value = is_array( $list ) ? $list : explode( ',', $value );
			} elseif ( is_string( $value ) && is_serialized( $value ) ) {
				// Un campo «Lista» guarda sus filas serializadas: Gravity las da en texto.
				$value = is_object( $field ) && method_exists( $field, 'get_value_export' ) ? (string) $field->get_value_export( $entry, $id, true ) : null;
			} elseif ( in_array( $type, array( 'product', 'option', 'shipping' ), true ) ) {
				// «opción|precio»: solo la opción.
				$value = array_map( static fn( mixed $v ): string => explode( '|', (string) $v )[0], (array) $value );
			}
			$out[] = array(
				'name'    => (string) ( $f['adminLabel'] ?? '' ),
				'label'   => $label,
				'type'    => $type,
				'value'   => $value,
				'options' => FieldMapper::options( $f['choices'] ?? null ),
			);
		}
		FormCollector::record( new FormSubmission( 'gravity', (string) ( $form['id'] ?? '' ), (string) ( $form['title'] ?? '' ), $out, isset( $entry['id'] ) ? (string) $entry['id'] : null ) );
	}
}
