<?php
/**
 * ¿El pedido ya salió de la tienda? Regla común de los comandos que cambian un pedido (docs/api-connector.md §6,
 * plugin 0.1.16) y las guías del pedido leídas de los plugins de seguimiento (plugin 0.1.17, hub 0.49.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Support;

/**
 * Un pedido está despachado si su estado es `completed` o uno de los estados de envío de los plugins más usados
 * (filtro `igr_shipped_statuses`), o si ya tiene una guía en las metas de los plugins de seguimiento conocidos
 * (filtro `igr_tracking_meta_keys`). Solo lee el pedido con la API de `WC_Order` (compatible con HPOS).
 *
 * `trackings()` (0.1.17) devuelve las guías del pedido en una sola forma, sin importar el plugin que las guardó:
 * WooCommerce Shipment Tracking y Advanced Shipment Tracking (`_wc_shipment_tracking_items`, con el enlace y el nombre de
 * la transportadora que calcula el propio plugin si está activo), AfterShip, YITH Order Tracking y las metas genéricas
 * `_tracking_number`, `_tracking_provider` y `_tracking_url`. El estado sale de TrackShip (`shipment_status`) si está; si
 * no, una guía nueva es `shipped`. Filtro `igr_shipment_trackings` para otros plugins.
 */
final class Shipping {

	/** Estados que cuentan como despachado (sin el prefijo `wc-`). */
	public const STATUSES = array( 'completed', 'shipped', 'delivered', 'in-transit', 'partial-shipped' );

	/** Estados de un envío que entiende el hub (docs/eventos.md, `shipment.updated`). */
	public const SHIPMENT_STATUSES = array( 'shipped', 'in_transit', 'out_for_delivery', 'delivered', 'exception', 'returned' );

	/** Guías por pedido que se envían como mucho. */
	public const MAX_TRACKINGS = 5;

	/**
	 * Estados de TrackShip (`shipment_status`) → los del hub. Lo que no está aquí cuenta como `shipped`. [verificar]
	 */
	private const TRACKSHIP = array(
		'in_transit'           => 'in_transit',
		'out_for_delivery'     => 'out_for_delivery',
		'delivered'            => 'delivered',
		'available_for_pickup' => 'exception',
		'failure'              => 'exception',
		'exception'            => 'exception',
		'on_hold'              => 'exception',
		'return_to_sender'     => 'returned',
		'returned'             => 'returned',
	);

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
	 * Las guías del pedido en una sola forma (0.1.17), sin repetir el número y hasta `MAX_TRACKINGS`.
	 *
	 * @param \WC_Order $order Pedido.
	 * @return list<array{number: string, carrier: string, url: string, source: string, status: string, detail: string}>
	 */
	public static function trackings( \WC_Order $order ): array {
		$out    = array();
		$states = $order->get_meta( 'shipment_status', true );
		$states = is_array( $states ) ? $states : array();
		// WooCommerce Shipment Tracking y Advanced Shipment Tracking.
		$items = $order->get_meta( '_wc_shipment_tracking_items', true );
		foreach ( is_array( $items ) ? array_values( $items ) : array() as $i => $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$formatted = self::formatted( $order, $item );
			$carrier   = (string) ( $formatted['formatted_tracking_provider'] ?? '' );
			if ( '' === $carrier ) {
				$carrier = (string) ( ! empty( $item['custom_tracking_provider'] ) ? $item['custom_tracking_provider'] : ( $item['tracking_provider'] ?? '' ) );
			}
			$url   = (string) ( $formatted['formatted_tracking_link'] ?? '' );
			$url   = '' !== $url ? $url : (string) ( $item['custom_tracking_link'] ?? '' );
			$state = $states[ $i ] ?? null;
			$out[] = self::item( $item['tracking_number'] ?? '', $carrier, $url, 'wc_shipment_tracking', is_array( $state ) ? (string) ( $state['status'] ?? '' ) : '' );
		}
		// AfterShip (la lista nueva y las metas de antes).
		$items = $order->get_meta( '_aftership_tracking_items', true );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) ) {
				$out[] = self::item( $item['tracking_number'] ?? '', (string) ( $item['slug'] ?? '' ), (string) ( $item['tracking_link'] ?? '' ), 'aftership' );
			}
		}
		$out[] = self::item( $order->get_meta( '_aftership_tracking_number', true ), (string) $order->get_meta( '_aftership_tracking_provider_name', true ), '', 'aftership' );
		// YITH Order Tracking.
		$carrier = (string) $order->get_meta( 'ywot_carrier_name', true );
		$out[]   = self::item( $order->get_meta( 'ywot_tracking_code', true ), '' !== $carrier ? $carrier : (string) $order->get_meta( 'ywot_carrier_id', true ), (string) $order->get_meta( 'ywot_tracking_url', true ), 'yith' );
		// Genéricas (plugins de transportadoras).
		$url   = (string) $order->get_meta( '_tracking_url', true );
		$out[] = self::item( $order->get_meta( '_tracking_number', true ), (string) $order->get_meta( '_tracking_provider', true ), '' !== $url ? $url : (string) $order->get_meta( '_tracking_link', true ), 'generic' );

		/**
		 * Guías del pedido de otros plugins (0.1.17). Cada una: `number` (obligatorio), `carrier`, `url`, `status`
		 * (`shipped`, `in_transit`, `out_for_delivery`, `delivered`, `exception` o `returned`) y `detail`.
		 *
		 * @param list<array<string, string>> $trackings Guías ya leídas.
		 * @param \WC_Order                  $order     Pedido.
		 */
		$extra = apply_filters( 'igr_shipment_trackings', array(), $order );
		foreach ( is_array( $extra ) ? $extra : array() as $item ) {
			if ( is_array( $item ) ) {
				$out[] = self::item( $item['number'] ?? '', (string) ( $item['carrier'] ?? '' ), (string) ( $item['url'] ?? '' ), 'filter', (string) ( $item['status'] ?? '' ), (string) ( $item['detail'] ?? '' ) );
			}
		}

		$seen = array();
		$list = array();
		foreach ( $out as $item ) {
			if ( null === $item ) {
				continue;
			}
			$key = strtoupper( (string) preg_replace( '/\s+/', '', $item['number'] ) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$list[]       = $item;
			if ( count( $list ) >= self::MAX_TRACKINGS ) {
				break;
			}
		}
		return $list;
	}

	/**
	 * Huella de las guías y sus estados: cambia cuando llega una guía nueva o cambia un estado.
	 *
	 * @param list<array<string, string>> $trackings Guías.
	 */
	public static function fingerprint( array $trackings ): string {
		$parts = array();
		foreach ( $trackings as $item ) {
			$parts[] = strtoupper( $item['number'] ) . '|' . $item['status'] . '|' . $item['detail'];
		}
		sort( $parts );
		return substr( hash( 'sha256', implode( "\n", $parts ) ), 0, 32 );
	}

	/**
	 * Una guía limpia, o null si no tiene número.
	 *
	 * @param mixed  $number  Número de guía.
	 * @param string $carrier Transportadora.
	 * @param string $url     Enlace de seguimiento.
	 * @param string $source  Plugin de donde salió.
	 * @param string $status  Estado (de TrackShip o del filtro).
	 * @param string $detail  Detalle del estado.
	 * @return array{number: string, carrier: string, url: string, source: string, status: string, detail: string}|null
	 */
	private static function item( mixed $number, string $carrier, string $url, string $source, string $status = '', string $detail = '' ): ?array {
		$number = is_scalar( $number ) ? trim( wp_strip_all_tags( (string) $number ) ) : '';
		if ( '' === $number || '0' === $number ) {
			return null;
		}
		$url               = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
		[ $status, $from ] = self::status( $status );
		return array(
			'number'  => mb_substr( $number, 0, 100 ),
			'carrier' => mb_substr( trim( wp_strip_all_tags( $carrier ) ), 0, 100 ),
			'url'     => strlen( $url ) <= 2048 ? $url : '',
			'source'  => $source,
			'status'  => $status,
			'detail'  => mb_substr( trim( wp_strip_all_tags( '' !== $detail ? $detail : $from ) ), 0, 200 ),
		);
	}

	/**
	 * Estado del hub y el estado original de TrackShip cuando no coincide (va en el detalle, p. ej. `available_for_pickup`).
	 *
	 * @param string $status Estado leído.
	 * @return array{0: string, 1: string}
	 */
	private static function status( string $status ): array {
		$status = strtolower( trim( $status ) );
		if ( in_array( $status, self::SHIPMENT_STATUSES, true ) ) {
			return array( $status, '' );
		}
		$mapped = self::TRACKSHIP[ $status ] ?? 'shipped';
		return array( $mapped, isset( self::TRACKSHIP[ $status ] ) && $mapped !== $status ? $status : '' );
	}

	/**
	 * El enlace y el nombre de la transportadora que calcula WooCommerce Shipment Tracking o Advanced Shipment Tracking,
	 * si el plugin está activo; si no, nada.
	 *
	 * @param \WC_Order            $order Pedido.
	 * @param array<string, mixed> $item  Guía.
	 * @return array<string, mixed>
	 */
	private static function formatted( \WC_Order $order, array $item ): array {
		foreach ( array( 'WC_Shipment_Tracking_Actions', 'WC_Advanced_Shipment_Tracking_Actions' ) as $class ) {
			if ( ! class_exists( $class ) || ! is_callable( array( $class, 'get_instance' ) ) ) {
				continue;
			}
			try {
				$actions = call_user_func( array( $class, 'get_instance' ) );
				if ( is_object( $actions ) && method_exists( $actions, 'get_formatted_tracking_item' ) ) {
					$formatted = $actions->get_formatted_tracking_item( $order->get_id(), $item );
					return is_array( $formatted ) ? $formatted : array();
				}
			} catch ( \Throwable ) {
				return array();
			}
		}
		return array();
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
