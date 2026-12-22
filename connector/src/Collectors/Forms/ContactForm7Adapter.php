<?php
/**
 * Contact Form 7: `wpcf7_mail_sent`. (connector/CLAUDE.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors\Forms;

/**
 * Contact Form 7: `wpcf7_mail_sent`.
 */
final class ContactForm7Adapter implements FormAdapter {

	/**
	 * ¿El plugin está activo?
	 */
	public static function available(): bool {
		return class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * Engancha el hook del plugin.
	 */
	public static function register(): void {
		add_action( 'wpcf7_submit', array( self::class, 'handle' ), 20, 2 );
	}

	/**
	 * Convierte el envío del plugin en un FormSubmission.
	 *
	 * Se registra aunque falle el correo de aviso (`mail_failed`): el lead ya existe.
	 *
	 * @param mixed $form   Formulario.
	 * @param mixed $result Resultado (`status`: mail_sent, mail_failed, spam, validation_failed…).
	 */
	public static function handle( mixed $form, mixed $result = null ): void {
		$status = is_array( $result ) ? (string) ( $result['status'] ?? '' ) : 'mail_sent';
		if ( ! $form instanceof \WPCF7_ContactForm || ! class_exists( 'WPCF7_Submission' ) || ! in_array( $status, array( 'mail_sent', 'mail_failed' ), true ) ) {
			return;
		}
		$submission = \WPCF7_Submission::get_instance();
		$posted     = $submission ? (array) $submission->get_posted_data() : array();
		$fields     = array();
		$template   = (string) $form->prop( 'form' );
		foreach ( $form->scan_form_tags() as $tag ) {
			// El «quiz» es la pregunta contra robots, no una respuesta.
			if ( '' === (string) $tag->name || 'quiz' === (string) $tag->basetype ) {
				continue;
			}
			$fields[] = array(
				'name'  => (string) $tag->name,
				'label' => self::label( $template, (string) $tag->name ),
				'type'  => (string) $tag->basetype,
				'value' => self::chosen( $tag, $posted[ $tag->name ] ?? null ),
			);
		}
		FormCollector::record( new FormSubmission( 'cf7', (string) $form->id(), (string) $form->title(), $fields ) );
	}

	/**
	 * La pregunta de un campo: Contact Form 7 no la guarda, así que se lee de la `<label>` que lo envuelve en la plantilla.
	 *
	 * @param string $template Plantilla del formulario.
	 * @param string $name     Nombre del campo.
	 */
	private static function label( string $template, string $name ): string {
		if ( 1 !== preg_match( '/<label\b[^>]*>((?:(?!<\/label>).)*?)\[[a-z0-9_]+\*?\s+' . preg_quote( $name, '/' ) . '[\s\]]/is', $template, $m ) ) {
			return '';
		}
		return trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) preg_replace( '/\[[^\]]*\]/', ' ', $m[1] ) ) ) );
	}

	/**
	 * Una lista con «Texto|valor» guarda el valor (por ejemplo, el correo de un área): se manda el texto que eligió la persona,
	 * que es lo que trae el envío.
	 *
	 * @param mixed $tag   Campo (`WPCF7_FormTag`).
	 * @param mixed $value Valor que guardó Contact Form 7.
	 */
	private static function chosen( mixed $tag, mixed $value ): mixed {
		$pipes = $tag->pipes ?? null;
		if ( ! $pipes instanceof \WPCF7_Pipes || $pipes->collect_befores() === $pipes->collect_afters() ) {
			return $value;
		}
		$sent = map_deep( wp_unslash( $_POST[ $tag->name ] ?? array() ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Contact Form 7 ya validó el envío.
		$seen = array_values( array_intersect( $pipes->collect_befores(), (array) $sent ) );
		return array() !== $seen ? $seen : $value;
	}
}
