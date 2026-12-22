<?php
/**
 * Fluent Forms: `fluentform/submission_inserted` (v5+) o `fluentform_submission_inserted`. (connector/CLAUDE.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors\Forms;

/**
 * Fluent Forms: `fluentform/submission_inserted` (v5+) o `fluentform_submission_inserted`.
 */
final class FluentFormsAdapter implements FormAdapter {

	/**
	 * ¿El plugin está activo?
	 */
	public static function available(): bool {
		return defined( 'FLUENTFORM' ) || defined( 'FLUENTFORM_VERSION' );
	}

	/**
	 * Engancha el hook del plugin.
	 */
	public static function register(): void {
		// Desde la v5 se disparan los dos hooks: solo se usa uno para no duplicar.
		$new = defined( 'FLUENTFORM_VERSION' ) && version_compare( (string) FLUENTFORM_VERSION, '5.0', '>=' );
		add_action( $new ? 'fluentform/submission_inserted' : 'fluentform_submission_inserted', array( self::class, 'handle' ), 20, 3 );
	}

	/**
	 * Convierte el envío del plugin en un FormSubmission.
	 *
	 * @param mixed $insert_id Entrada.
	 * @param mixed $data      Datos (por nombre de campo).
	 * @param mixed $form      Formulario.
	 */
	public static function handle( mixed $insert_id, mixed $data, mixed $form ): void {
		if ( self::is_spam( (int) $insert_id ) ) {
			return;
		}
		$form   = is_object( $form ) ? get_object_vars( $form ) : (array) $form;
		$design = json_decode( is_string( $form['form_fields'] ?? null ) ? $form['form_fields'] : '', true );
		$known  = self::fields( is_array( $design ) ? (array) ( $design['fields'] ?? array() ) : array() );
		$out    = array();
		foreach ( (array) $data as $name => $value ) {
			if ( ! is_string( $name ) || str_starts_with( $name, '_' ) || str_starts_with( $name, '__' ) ) {
				continue;
			}
			if ( is_array( $value ) && ( isset( $value['first_name'] ) || isset( $value['last_name'] ) ) ) {
				$out[] = array(
					'name'  => 'first_name',
					'type'  => 'text',
					'value' => $value['first_name'] ?? '',
				);
				$out[] = array(
					'name'  => 'last_name',
					'type'  => 'text',
					'value' => $value['last_name'] ?? '',
				);
				continue;
			}
			$out[] = array(
				'name'  => $name,
				'type'  => 1 === preg_match( '/^(gdpr|terms)/', $name ) ? 'gdpr' : 'text',
				'value' => $value,
			);
			if ( isset( $known[ $name ] ) ) {
				$out[ count( $out ) - 1 ] = array_merge( $out[ count( $out ) - 1 ], $known[ $name ] );
			}
		}
		FormCollector::record( new FormSubmission( 'fluentforms', (string) ( $form['id'] ?? '' ), (string) ( $form['title'] ?? '' ), $out, (string) $insert_id ) );
	}

	/**
	 * Tipo, pregunta y opciones de cada campo del diseño del formulario (también los que están dentro de columnas).
	 *
	 * @param array<array-key, mixed> $rows Campos del diseño.
	 * @return array<string, array{label: string, type: string, options: array<array-key, string>}>
	 */
	private static function fields( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			foreach ( (array) ( $row['columns'] ?? array() ) as $column ) {
				$out += self::fields( is_array( $column ) ? (array) ( $column['fields'] ?? array() ) : array() );
			}
			$name = $row['attributes']['name'] ?? null;
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			$element      = (string) ( $row['element'] ?? 'text' );
			$settings     = (array) ( $row['settings'] ?? array() );
			$options      = FieldMapper::options( $settings['advanced_options'] ?? null );
			$label        = (string) ( $settings['label'] ?? '' );
			$out[ $name ] = array(
				'label'   => '' !== trim( $label ) ? $label : (string) ( $settings['admin_field_label'] ?? '' ),
				'type'    => 'input_image' === $element ? 'file' : (string) preg_replace( '/^input_/', '', $element ),
				'options' => array() !== $options ? $options : FieldMapper::options( $row['options'] ?? null ),
			);
		}
		return $out;
	}

	/**
	 * ¿La entrada quedó marcada como spam? Fluent Forms puede guardar con `status = spam` lo que detectó su antispam
	 * (G8); se revisa la fila por si el hook se dispara también en ese caso.
	 *
	 * @param int $insert_id Entrada.
	 */
	private static function is_spam( int $insert_id ): bool {
		global $wpdb;
		if ( $insert_id <= 0 ) {
			return false;
		}
		$table  = $wpdb->prefix . 'fluentform_submissions';
		$quiet  = $wpdb->suppress_errors( true );
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $insert_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $quiet );
		return 'spam' === $status;
	}
}
