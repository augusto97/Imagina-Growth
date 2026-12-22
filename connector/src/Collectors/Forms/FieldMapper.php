<?php
/**
 * Mapeo automático de campos de formularios (connector/CLAUDE.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors\Forms;

/**
 * Lleva los campos de cualquier plugin a los del contrato (`form.submitted`):
 * `email`, `phone`, `first_name`, `last_name`, `company`, `city`, `message`,
 * `service` y `budget`, más las casillas de consentimiento en `consents`.
 * Desde la 0.1.25 (contrato v17) también da `answers`: todas las respuestas que no
 * son datos de contacto, con la pregunta que vio la persona y el texto que eligió
 * (no el valor interno de la opción). Nunca envía contraseñas, tarjetas, archivos
 * ni números de documento.
 */
final class FieldMapper {

	/** Campos que no se envían nunca, por tipo o por nombre. */
	private const SECRET_TYPES = '/^(password|file|file-upload|fileupload|upload|signature|credit_?card|creditcard|stripe|square|paypal|payment|captcha|recaptcha|hcaptcha|turnstile|honeypot|hidden)/';
	private const SECRET_NAMES = '/(pass|contrase|\bclave\b|\bcard|tarjeta|\bcvv\b|\bcvc\b|\biban\b|\bclabe\b|cuenta banc|cedula|documento|identificacion|\bcc\b|\bdni\b|\bnit\b|\brut\b|\bruc\b|\brif\b|\bcurp\b|\brfc\b|\bcpf\b|\bssn\b|seguridad social|pasaporte|archivo|adjunto|\bfiles?\b|\bupload)/';

	/** Lo que ya va al perfil de la persona: no se repite en las respuestas. */
	private const CONTACT = array( 'email', 'phone', 'first_name', 'last_name' );

	/** Topes de las respuestas (el sobre completo no puede pasar de 32 KB). */
	private const MAX_ANSWERS = 40;
	private const MAX_ANSWER  = 2000;
	private const MAX_TOTAL   = 12000;

	/** Datos de un evento o webinar (automatización «Inscripción a evento»): también en un campo oculto. */
	private const EVENT_RULES = array(
		'event_date'    => '/(\bevent date\b|\bfecha (del?|de la)? ?(evento|webinar|taller|charla|conferencia|curso|clase)\b)/',
		'event_name'    => '/(\bevent name\b|\bnombre (del?|de la)? ?(evento|webinar|taller|charla|conferencia|curso|clase)\b)/',
		'event_url'     => '/(\bevent (url|link)\b|\benlace (del?|de la)? ?(evento|webinar|taller|charla|conferencia|curso|clase)\b)/',
		'recording_url' => '/\brecording (url|link)\b/',
	);

	private const RULES = array(
		'email'      => '/(e.?mail|correo)/',
		'phone'      => '/(phone|tel[eé]fono|telefono|\btel\b|celular|cel\b|m[oó]vil|movil|whats?app|wpp)/',
		'last_name'  => '/(last.?name|apellido|surname)/',
		'company'    => '/(company|empresa|compania|negocio|organizacion|razon.?social)/',
		'first_name' => '/(first.?name|nombres?\b|^name$|your.?name|full.?name|nombre)/',
		'city'       => '/(city|ciudad|municipio|localidad)/',
		'budget'     => '/(budget|presupuesto)/',
		'service'    => '/(servicio|service|inter[eé]s|producto|plan\b|tema|asunto|subject)/',
		'message'    => '/(message|mensaje|comentario|consulta|pregunta|detalle|your.?message)/',
	);

	/**
	 * @param list<array{name?: string, label?: string, type?: string, value?: mixed, options?: array<array-key, string>}> $fields Campos crudos.
	 * @return array{fields: array<string, string>, consents: array<string, bool>, answers: list<array{key: string, question: string, answer: string}>}
	 */
	public static function map( array $fields ): array {
		$out      = array();
		$consents = array();
		$answers  = array();
		foreach ( $fields as $field ) {
			$type  = strtolower( (string) ( $field['type'] ?? 'text' ) );
			$key   = self::normalize( trim( (string) ( $field['name'] ?? '' ) . ' ' . (string) ( $field['label'] ?? '' ) ) );
			$value = self::seen( $field['value'] ?? null, (array) ( $field['options'] ?? array() ) );
			$event = self::event_field( $key );
			if ( 'hidden' === $type && null !== $event ) {
				$text = self::event_value( $event, self::text( $value ) );
				if ( '' !== $text ) {
					$out[ $event ] ??= $text;
				}
				continue;
			}
			if ( 1 === preg_match( self::SECRET_TYPES, $type ) || 1 === preg_match( self::SECRET_NAMES, $key ) ) {
				continue;
			}
			// En las casillas, el texto de la opción marcada también cuenta («Novedades» → «Acepto ofertas por WhatsApp»).
			$probe = in_array( $type, array( 'checkbox', 'checkboxes', 'listcheckbox', 'radio' ), true ) ? trim( $key . ' ' . self::normalize( self::text( $value ) ) ) : $key;
			if ( self::is_consent( $type, $probe ) ) {
				$consents[ self::consent_key( $probe ) ] = self::truthy( $value );
				continue;
			}
			$text = self::text( $value );
			if ( '' === $text || self::is_card( $text ) ) {
				continue;
			}
			if ( null !== $event && ! isset( $out[ $event ] ) && '' !== self::event_value( $event, $text ) ) {
				$out[ $event ] = self::event_value( $event, $text );
				self::answer( $answers, $field, $text );
				continue;
			}
			$target = self::target( $type, $key, $text );
			if ( null === $target || isset( $out[ $target ] ) ) {
				// Lo que no cabe en los campos del contrato, o el segundo campo que se parece al mismo. «Confirma tu correo» no.
				if ( null === $target || $out[ $target ] !== $text ) {
					self::answer( $answers, $field, $text );
				}
				continue;
			}
			if ( 'first_name' === $target && ! isset( $out['last_name'] ) && 1 === preg_match( '/(full.?name|^name$|your.?name|nombre completo|^nombre$)/', $key ) && str_contains( $text, ' ' ) ) {
				// «Nombre» con nombre y apellido juntos.
				$parts             = preg_split( '/\s+/', $text, 2 );
				$out['first_name'] = (string) ( $parts[0] ?? $text );
				$out['last_name']  = (string) ( $parts[1] ?? '' );
				continue;
			}
			$out[ $target ] = mb_substr( $text, 0, 'message' === $target ? 5000 : 300 );
			if ( ! in_array( $target, self::CONTACT, true ) ) {
				self::answer( $answers, $field, $text );
			}
		}
		return array(
			'fields'   => array_filter( $out, static fn( string $v ): bool => '' !== $v ),
			'consents' => $consents,
			'answers'  => array_values( $answers ),
		);
	}

	/**
	 * Opciones de una lista como «valor → texto que ve la persona».
	 *
	 * @param mixed $rows Lista de `{label|text, value}` o mapa valor → texto.
	 * @return array<array-key, string>
	 */
	public static function options( mixed $rows ): array {
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $value => $row ) {
			$row   = is_object( $row ) ? get_object_vars( $row ) : $row;
			$label = is_array( $row ) ? ( $row['label'] ?? ( $row['text'] ?? '' ) ) : $row;
			$value = is_array( $row ) ? ( $row['value'] ?? $label ) : $value;
			if ( is_scalar( $label ) && is_scalar( $value ) && '' !== trim( (string) $label ) && '' !== (string) $value ) {
				$out[ (string) $value ] = (string) $label;
			}
		}
		return $out;
	}

	/**
	 * El texto que vio la persona en una lista, en vez del valor interno de la opción.
	 *
	 * @param mixed                    $value   Valor enviado (uno o varios).
	 * @param array<array-key, string> $options Valor → texto.
	 */
	private static function seen( mixed $value, array $options ): mixed {
		if ( array() === $options ) {
			return $value;
		}
		$one = static fn( mixed $v ): mixed => is_scalar( $v ) ? ( $options[ (string) $v ] ?? $v ) : $v;
		return is_array( $value ) ? array_map( $one, $value ) : $one( $value );
	}

	/**
	 * Suma una respuesta con su pregunta, dentro de los topes.
	 *
	 * @param array<string, array{key: string, question: string, answer: string}> $answers Respuestas hasta ahora.
	 * @param array<string, mixed>                                                $field   Campo crudo.
	 * @param string                                                              $text    Respuesta.
	 */
	private static function answer( array &$answers, array $field, string $text ): void {
		$left = self::MAX_TOTAL - array_sum( array_map( static fn( array $a ): int => strlen( $a['answer'] ), $answers ) );
		if ( count( $answers ) >= self::MAX_ANSWERS || $left <= 0 ) {
			return;
		}
		$name     = trim( (string) ( $field['name'] ?? '' ) );
		$label    = trim( html_entity_decode( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ), ENT_QUOTES, 'UTF-8' ) );
		$question = '' !== $label ? $label : ucfirst( trim( (string) preg_replace( '/[\s_-]+/', ' ', wp_strip_all_tags( $name ) ) ) );
		$base     = mb_substr( str_replace( ' ', '_', self::normalize( '' !== $name ? $name : $label ) ), 0, 70 );
		$base     = '' !== $base ? $base : 'campo';
		$key      = $base;
		for ( $i = 2; isset( $answers[ $key ] ); $i++ ) {
			$key = $base . '_' . $i;
		}
		$answers[ $key ] = array(
			'key'      => $key,
			'question' => mb_substr( '' !== $question ? $question : __( 'Pregunta', 'imagina-growth' ), 0, 200 ),
			'answer'   => mb_strcut( mb_substr( $text, 0, self::MAX_ANSWER ), 0, $left ),
		);
	}

	/**
	 * ¿El campo trae un dato del evento al que se inscribe?
	 *
	 * @param string $key Nombre + etiqueta normalizados.
	 */
	private static function event_field( string $key ): ?string {
		foreach ( self::EVENT_RULES as $target => $rule ) {
			if ( 1 === preg_match( $rule, $key ) ) {
				return $target;
			}
		}
		return null;
	}

	/**
	 * El dato del evento, o vacío si no sirve: la fecha tiene que ser una fecha con año (`d/m/Y` o ISO) para que la
	 * automatización pueda recordarla.
	 *
	 * @param string $target Campo.
	 * @param string $text   Valor.
	 */
	private static function event_value( string $target, string $text ): string {
		if ( 'event_date' !== $target ) {
			return mb_substr( $text, 0, 300 );
		}
		if ( 1 === preg_match( '#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})(.*)$#', $text, $m ) ) {
			$text = $m[3] . '-' . $m[2] . '-' . $m[1] . $m[4];
		}
		$date = 1 === preg_match( '/^\d{4}-\d{1,2}-\d{1,2}/', $text ) ? date_create( $text ) : false;
		return false !== $date ? $date->format( 1 === preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', $text ) ? 'c' : 'Y-m-d H:i' ) : '';
	}

	/**
	 * ¿Alguien escribió el número de una tarjeta en un campo cualquiera? (de 13 a 19 cifras seguidas que cumplen Luhn).
	 *
	 * @param string $text Texto.
	 */
	private static function is_card( string $text ): bool {
		if ( ! preg_match_all( '/(?<!\d)\d(?:[ -]?\d){12,18}(?!\d)/', $text, $found ) ) {
			return false;
		}
		foreach ( $found[0] as $number ) {
			$sum = 0;
			foreach ( array_reverse( str_split( (string) preg_replace( '/\D/', '', $number ) ) ) as $i => $digit ) {
				$n    = (int) $digit * ( 1 === $i % 2 ? 2 : 1 );
				$sum += $n > 9 ? $n - 9 : $n;
			}
			if ( 0 === $sum % 10 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Campo destino según el tipo y el nombre.
	 *
	 * @param string $type Tipo.
	 * @param string $key  Nombre + etiqueta normalizados.
	 * @param string $text Valor.
	 */
	private static function target( string $type, string $key, string $text ): ?string {
		if ( 'email' === $type || ( 1 === preg_match( self::RULES['email'], $key ) && is_email( $text ) ) ) {
			return is_email( $text ) ? 'email' : null;
		}
		if ( in_array( $type, array( 'tel', 'phone', 'phone_number', 'phone-number' ), true ) || 1 === preg_match( self::RULES['phone'], $key ) ) {
			return 1 === preg_match( '/\d{6,}/', (string) preg_replace( '/\D/', '', $text ) ) ? 'phone' : null;
		}
		foreach ( array( 'last_name', 'company', 'first_name', 'city', 'budget', 'service', 'message' ) as $target ) {
			if ( 1 === preg_match( self::RULES[ $target ], $key ) ) {
				return $target;
			}
		}
		return 'textarea' === $type ? 'message' : null;
	}

	/**
	 * ¿Es una casilla de consentimiento?
	 *
	 * @param string $type Tipo.
	 * @param string $key  Nombre + etiqueta normalizados.
	 */
	private static function is_consent( string $type, string $key ): bool {
		if ( in_array( $type, array( 'acceptance', 'gdpr-checkbox', 'gdpr', 'gdpr_agreement', 'gdpr-agreement', 'terms-n-condition', 'terms_and_condition', 'consent' ), true ) ) {
			return true;
		}
		return in_array( $type, array( 'checkbox', 'checkboxes', 'listcheckbox', 'radio' ), true )
			&& 1 === preg_match( '/(acept|consent|autoriz|privacidad|politica|newsletter|boletin|marketing|ofertas|promocion|novedades|whats?app.*(ofert|novedad|mensaje)|terminos|tratamiento)/', $key );
	}

	/**
	 * Clave en `consents{}`: por canal si se nombra; si no, la de privacidad o marketing genérico.
	 *
	 * @param string $key Nombre + etiqueta normalizados.
	 */
	private static function consent_key( string $key ): string {
		if ( 1 === preg_match( '/(whats?app|wpp)/', $key ) ) {
			return 'whatsapp_marketing';
		}
		if ( 1 === preg_match( '/\bsms\b/', $key ) ) {
			return 'sms_marketing';
		}
		if ( 1 === preg_match( '/(correo|e.?mail|newsletter|boletin)/', $key ) ) {
			return 'email_marketing';
		}
		if ( 1 === preg_match( '/(ofertas|marketing|promocion|novedades|publicidad)/', $key ) ) {
			return 'marketing';
		}
		// «Acepto la política de privacidad» autoriza el tratamiento, no el marketing.
		return 'privacy_policy';
	}

	/**
	 * Texto de un valor (los arreglos se unen con comas).
	 *
	 * @param mixed $value Valor.
	 */
	public static function text( mixed $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();
			array_walk_recursive(
				$value,
				static function ( mixed $v ) use ( &$parts ): void {
					if ( is_scalar( $v ) && '' !== trim( (string) $v ) ) {
						$parts[] = trim( (string) $v );
					}
				}
			);
			$value = implode( ', ', $parts );
		}
		return is_scalar( $value ) ? trim( sanitize_textarea_field( (string) $value ) ) : '';
	}

	/**
	 * ¿Marcada?
	 *
	 * @param mixed $value Valor.
	 */
	private static function truthy( mixed $value ): bool {
		if ( is_array( $value ) ) {
			return array() !== array_filter( $value, static fn( $v ): bool => '' !== (string) $v && '0' !== (string) $v );
		}
		return ! in_array( strtolower( trim( (string) $value ) ), array( '', '0', 'false', 'no', 'off' ), true );
	}

	/**
	 * Minúsculas sin tildes, con espacios en vez de símbolos.
	 *
	 * @param string $text Texto.
	 */
	private static function normalize( string $text ): string {
		$text = strtolower( remove_accents( $text ) );
		return trim( (string) preg_replace( '/[^a-z0-9]+/', ' ', $text ) );
	}
}
