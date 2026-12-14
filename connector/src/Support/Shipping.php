<?php
/**
 * ¿El pedido ya salió de la tienda? Regla común de los comandos que cambian un pedido (docs/api-connector.md §6,
 * plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Un pedido está despachado si su estado es `completed` o uno de los estados de envío de los plugins más usados
 * (filtro `igr_shipped_statuses`), o si ya tiene una guía en las metas de los plugins de seguimiento conocidos
 * (filtro `igr_tracking_meta_keys`). Solo lee el pedido con la API de `WC_Order` (compatible con HPOS).
 */
final class Shipping {

	/** Estados que cuentan como despachado (sin el prefijo `wc-`). */
	public const STATUSES = array( 'completed', 'shipped', 'delivered', 'in-transit', 'partial-shipped' );

	/** Metas donde los plugins de seguimiento guardan la guía. */
	public const TRACKING_META = array(
		'_wc_shipment_tracking_items', // WooCommerce Shipment Tracking.
		'_aftership_tracking_items',   // AfterShip (nuevo).
		'_aftership_tracking_number',  // AfterShip (anterior).
		'ywot_tracking_code',          // YITH Order Tracking.
		'_tracking_number',            // Genérica (varios plugins de transportadoras).
	);

	/**
	 * ¿Ya se despachó?
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function dispatched( \WC_Order $order ): bool {
		return in_array( (string) $order->get_status(), self::statuses(), true ) || null !== self::tracking_key( $order );
	}

	/**
	 * Estados que cuentan como despachado, sin el prefijo `wc-`.
	 *
	 * @return list<string>
	 */
	public static function statuses(): array {
		/**
		 * Estados de pedido que cuentan como despachado (sin el prefijo `wc-`).
		 *
		 * @param list<string> $statuses Estados.
		 */
		$statuses = apply_filters( 'igr_shipped_statuses', self::STATUSES );
		return self::clean( $statuses, true );
	}

	/**
	 * La meta con la guía, si el pedido tiene una que no está vacía.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function tracking_key( \WC_Order $order ): ?string {
		/**
		 * Metas del pedido donde un plugin de seguimiento guarda la guía.
		 *
		 * @param list<string> $keys Metas.
		 */
		$keys = self::clean( apply_filters( 'igr_tracking_meta_keys', self::TRACKING_META ), false );
		foreach ( $keys as $key ) {
			if ( self::filled( $order->get_meta( $key, true ) ) ) {
				return $key;
			}
		}
		return null;
	}

	/**
	 * ¿El valor de la meta tiene algo? Un arreglo vacío o un texto en blanco no cuentan.
	 *
	 * @param mixed $value Valor.
	 */
	private static function filled( mixed $value ): bool {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::filled( $item ) ) {
					return true;
				}
			}
			return false;
		}
		if ( is_object( $value ) ) {
			return self::filled( get_object_vars( $value ) );
		}
		return is_scalar( $value ) && '' !== trim( (string) $value ) && '0' !== trim( (string) $value );
	}

	/**
	 * Lista de textos limpia.
	 *
	 * @param mixed $values    Valores del filtro.
	 * @param bool  $statuses  Quitar el prefijo `wc-` (estados).
	 * @return list<string>
	 */
	private static function clean( mixed $values, bool $statuses ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( ! is_string( $value ) || '' === trim( $value ) ) {
				continue;
			}
			$value = trim( $value );
			$out[] = $statuses && str_starts_with( $value, 'wc-' ) ? substr( $value, 3 ) : $value;
		}
		return array_values( array_unique( $out ) );
	}
}
