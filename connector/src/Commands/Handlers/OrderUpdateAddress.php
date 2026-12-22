<?php
/**
 * `order.update_address` (docs/api-connector.md §6, hub 0.48.0, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\OrderGuard;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Los mensajes van en la respuesta JSON del comando, no en HTML.

/**
 * El cliente corrigió en el chat la dirección de entrega y la confirmó. Cambia la dirección de **envío** de un pedido
 * `pending`, `on-hold` o `processing` sin despachar, con una nota privada con la dirección anterior. El costo del envío
 * no se recalcula (lo dice la nota). Lo que no viene se conserva, salvo `address_2` y `postcode`, que eran de la
 * dirección anterior; sin nombre de envío toma el de facturación. La misma dirección responde `changed: false` sin nota.
 */
final class OrderUpdateAddress implements Command {

	/** Campos de la dirección: largo máximo y si es obligatorio. */
	private const FIELDS = array(
		'address_1'  => array( 200, true ),
		'address_2'  => array( 200, false ),
		'city'       => array( 100, true ),
		'state'      => array( 100, false ),
		'postcode'   => array( 20, false ),
		'country'    => array( 2, false ),
		'first_name' => array( 100, false ),
		'last_name'  => array( 100, false ),
		'phone'      => array( 30, false ),
	);

	/** Campos que se vacían si no vienen (eran de la dirección anterior). */
	private const RESET = array( 'address_2', 'postcode' );

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$a     = new Args( $args );
		$given = self::address( $args['address'] ?? null );
		$note  = $a->string( 'note', false, 500 );
		$order = OrderGuard::order( $a );
		OrderGuard::assert_editable( $order );

		$before = self::current( $order );
		$after  = $before;
		foreach ( array_keys( self::FIELDS ) as $field ) {
			if ( array_key_exists( $field, $given ) ) {
				$after[ $field ] = $given[ $field ];
			} elseif ( in_array( $field, self::RESET, true ) ) {
				$after[ $field ] = '';
			}
		}
		$country        = '' !== $after['country'] ? $after['country'] : (string) $order->get_billing_country();
		$after['state'] = self::state_code( $country, $after['state'] );
		if ( $after === $before ) {
			return self::result( $order, $before, false );
		}
		// Sin país ni nombre de envío, los de facturación (la persona que compró).
		$after['country'] = $country;
		foreach ( array( 'first_name', 'last_name' ) as $field ) {
			if ( '' === $after[ $field ] ) {
				$after[ $field ] = (string) $order->{'get_billing_' . $field}();
			}
		}
		foreach ( $after as $field => $value ) {
			$order->{'set_shipping_' . $field}( $value );
		}
		$order->save();

		$text = sprintf(
			"Dirección de envío cambiada desde el chat de Imagina Growth (el cliente la confirmó).\nAntes: %1\$s\nAhora: %2\$s\nEl costo del envío no se recalculó.",
			'' !== self::line( $before ) ? self::line( $before ) : '(sin dirección de envío)',
			self::line( $after )
		);
		if ( null !== $note && '' !== $note ) {
			$text .= "\n" . sanitize_textarea_field( $note );
		}
		$order->add_order_note( $text, 0, false );
		return self::result( $order, $after, true );
	}

	/**
	 * Valida y sanea `address`.
	 *
	 * @param mixed $raw Valor del hub.
	 * @return array<string, string> Solo los campos que vinieron.
	 */
	private static function address( mixed $raw ): array {
		if ( ! is_array( $raw ) || array() === $raw || array_is_list( $raw ) ) {
			throw Args::invalid( 'address', 'debe ser un objeto con address_1 y city' );
		}
		$out = array();
		foreach ( self::FIELDS as $field => [ $max, $required ] ) {
			$value = $raw[ $field ] ?? null;
			if ( null === $value ) {
				if ( $required ) {
					throw Args::invalid( 'address.' . $field, 'es obligatorio' );
				}
				continue;
			}
			if ( ! is_string( $value ) && ! is_int( $value ) ) {
				throw Args::invalid( 'address.' . $field, 'debe ser texto' );
			}
			$value = sanitize_text_field( (string) $value );
			if ( mb_strlen( $value ) > $max || ( $required && '' === $value ) ) {
				throw Args::invalid( 'address.' . $field, sprintf( 'debe tener entre %d y %d caracteres', $required ? 1 : 0, $max ) );
			}
			if ( 'country' === $field && '' !== $value ) {
				$value = strtoupper( $value );
				$known = function_exists( 'WC' ) && WC()->countries instanceof \WC_Countries ? WC()->countries->get_countries() : array();
				if ( 1 !== preg_match( '/^[A-Z]{2}$/', $value ) || ( array() !== $known && ! isset( $known[ $value ] ) ) ) {
					throw Args::invalid( 'address.country', 'debe ser un código de país de 2 letras' );
				}
			}
			if ( 'phone' === $field && '' !== $value && 1 !== preg_match( '/^[0-9+()\-\s.]{5,30}$/', $value ) ) {
				throw Args::invalid( 'address.phone', 'tiene un formato inválido' );
			}
			$out[ $field ] = $value;
		}
		return $out;
	}

	/**
	 * La dirección de envío actual.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return array<string, string>
	 */
	private static function current( \WC_Order $order ): array {
		$out = array();
		foreach ( array_keys( self::FIELDS ) as $field ) {
			$out[ $field ] = (string) $order->{'get_shipping_' . $field}();
		}
		return $out;
	}

	/**
	 * El departamento o estado como lo guarda WooCommerce: el código («CO-CAL») si el país tiene lista y vino el nombre
	 * («Caldas», sin importar tildes ni mayúsculas); si no, el texto tal cual. La usa también `ShippingCart`.
	 *
	 * @param string $country País.
	 * @param string $state   Código o nombre.
	 */
	public static function state_code( string $country, string $state ): string {
		if ( '' === $state || '' === $country || ! function_exists( 'WC' ) || ! WC()->countries instanceof \WC_Countries ) {
			return $state;
		}
		$states = WC()->countries->get_states( $country );
		if ( ! is_array( $states ) || array() === $states || isset( $states[ $state ] ) ) {
			return $state;
		}
		$wanted = self::fold( $state );
		foreach ( $states as $code => $name ) {
			if ( self::fold( (string) $code ) === $wanted || self::fold( html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' ) ) === $wanted ) {
				return (string) $code;
			}
		}
		return $state;
	}

	/**
	 * Texto para comparar: sin tildes, en minúsculas y sin espacios de más.
	 *
	 * @param string $text Texto.
	 */
	private static function fold( string $text ): string {
		return strtolower( trim( (string) preg_replace( '/\s+/', ' ', remove_accents( $text ) ) ) );
	}

	/**
	 * La dirección en una línea legible («Carrera 23 # 65-10, Apto 301, Manizales, Caldas»).
	 *
	 * @param array<string, string> $address Dirección.
	 */
	private static function line( array $address ): string {
		$state = $address['state'];
		if ( '' !== $state && '' !== $address['country'] && function_exists( 'WC' ) && WC()->countries instanceof \WC_Countries ) {
			$states = WC()->countries->get_states( $address['country'] );
			$state  = is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( (string) $states[ $state ], ENT_QUOTES, 'UTF-8' ) : $state;
		}
		$country = '';
		if ( '' !== $address['country'] && function_exists( 'WC' ) && WC()->countries instanceof \WC_Countries && WC()->countries->get_base_country() !== $address['country'] ) {
			$country = html_entity_decode( (string) ( WC()->countries->get_countries()[ $address['country'] ] ?? $address['country'] ), ENT_QUOTES, 'UTF-8' );
		}
		$parts = array( $address['address_1'], $address['address_2'], $address['city'], $state, $address['postcode'], $country );
		return implode( ', ', array_values( array_filter( array_map( 'trim', $parts ), static fn( string $p ): bool => '' !== $p ) ) );
	}

	/**
	 * La respuesta del comando.
	 *
	 * @param \WC_Order             $order   Pedido.
	 * @param array<string, string> $address Dirección de envío.
	 * @param bool                  $changed Se cambió ahora.
	 * @return array<string, mixed>
	 */
	private static function result( \WC_Order $order, array $address, bool $changed ): array {
		return array(
			'order_id' => (string) $order->get_id(),
			'number'   => (string) $order->get_order_number(),
			'address'  => self::line( $address ),
			'changed'  => $changed,
		);
	}
}
