<?php
/**
 * Guías de envío de los pedidos (connector/CLAUDE.md §6, docs/eventos.md §4.2, plugin 0.1.17, hub 0.49.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Events\ShipmentEvents;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\Shipping;

/**
 * `shipment.updated` cuando un pedido recibe una guía o cambia su estado en un plugin de seguimiento. Los plugins guardan
 * la guía de formas distintas (guardando el pedido, o solo sus metas), así que escucha las dos y deja la revisión para
 * el final de la petición (`shutdown`): nunca hace HTTP y solo lee el pedido una vez. Cada guía con su estado se envía una
 * vez (meta `_igr_shipments_sent`) y solo de pedidos de los últimos `MAX_AGE_DAYS` días, así un pedido viejo que se
 * vuelve a guardar no avisa nada.
 */
final class ShipmentCollector {

	/** Las guías (con su estado) ya enviadas al hub. */
	public const SENT_META = '_igr_shipments_sent';

	/** Pedidos más viejos no avisan. */
	public const MAX_AGE_DAYS = 60;

	/** Cuántas huellas se recuerdan por pedido. */
	private const MAX_SENT = 20;

	/** Estados de pedido que nunca avisan un envío. */
	private const SKIP_STATUSES = array( 'checkout-draft', 'auto-draft', 'trash', 'cancelled', 'failed' );

	/**
	 * Pedidos por revisar al final de la petición.
	 *
	 * @var array<int, true>
	 */
	private static array $pending = array();

	/** Revisando: lo que se guarda ahora no vuelve a la cola. */
	private static bool $flushing = false;

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_after_order_object_save', array( self::class, 'on_order_saved' ), 30, 1 );
		add_action( 'added_post_meta', array( self::class, 'on_meta' ), 20, 3 );
		add_action( 'updated_post_meta', array( self::class, 'on_meta' ), 20, 3 );
	}

	/**
	 * Se guardó un pedido (también con HPOS).
	 *
	 * @param mixed $order Pedido.
	 */
	public static function on_order_saved( mixed $order ): void {
		if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
			self::queue( (int) $order->get_id() );
		}
	}

	/**
	 * Se guardó una meta de un pedido (almacenamiento de entradas): solo las de las guías.
	 *
	 * @param mixed $meta_id   ID de la meta.
	 * @param mixed $object_id ID del pedido.
	 * @param mixed $meta_key  Clave.
	 */
	public static function on_meta( mixed $meta_id, mixed $object_id, mixed $meta_key ): void {
		if ( is_string( $meta_key ) && in_array( $meta_key, self::watched(), true ) ) {
			self::queue( (int) $object_id );
		}
	}

	/**
	 * Revisa los pedidos de la petición (hook `shutdown`).
	 */
	public static function flush(): void {
		$ids           = array_keys( self::$pending );
		self::$pending = array();
		if ( array() === $ids ) {
			return;
		}
		self::$flushing = true;
		try {
			foreach ( $ids as $id ) {
				$order = wc_get_order( $id );
				if ( $order instanceof \WC_Order && 'shop_order' === $order->get_type() ) {
					self::check( $order );
				}
			}
		} finally {
			self::$flushing = false;
		}
	}

	/**
	 * Envía las guías nuevas o con otro estado de un pedido. Devuelve cuántos eventos registró.
	 *
	 * @param \WC_Order $order Pedido.
	 */
	public static function check( \WC_Order $order ): int {
		if ( Recorder::is_suppressed() || in_array( (string) $order->get_status(), self::SKIP_STATUSES, true ) ) {
			return 0;
		}
		$created = $order->get_date_created();
		if ( null !== $created && $created->getTimestamp() < time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) {
			return 0;
		}
		$trackings = Shipping::trackings( $order );
		$factory   = array() !== $trackings ? EventFactory::current() : null;
		if ( null === $factory ) {
			return 0;
		}
		$sent   = $order->get_meta( self::SENT_META, true );
		$sent   = is_array( $sent ) ? array_values( array_filter( $sent, 'is_string' ) ) : array();
		$events = new ShipmentEvents( $factory );
		$count  = 0;
		foreach ( $trackings as $item ) {
			$key = Shipping::fingerprint( array( $item ) );
			if ( in_array( $key, $sent, true ) ) {
				continue;
			}
			try {
				Recorder::record( $events->updated( $order, $item ) );
			} catch ( \Throwable $e ) {
				Logger::error( 'Error al registrar la guía del pedido: ' . $e->getMessage(), array( 'order' => $order->get_id() ) );
				continue;
			}
			$sent[] = $key;
			++$count;
		}
		if ( $count > 0 ) {
			$order->update_meta_data( self::SENT_META, array_slice( $sent, -self::MAX_SENT ) );
			$order->save_meta_data();
		}
		return $count;
	}

	/**
	 * Pone un pedido en la cola de la petición.
	 *
	 * @param int $id ID del pedido.
	 */
	private static function queue( int $id ): void {
		if ( $id <= 0 || self::$flushing ) {
			return;
		}
		// Agregar la misma función otra vez no la duplica en WordPress.
		add_action( 'shutdown', array( self::class, 'flush' ), 5 );
		self::$pending[ $id ] = true;
	}

	/**
	 * Metas que pueden traer una guía o su estado.
	 *
	 * @return list<string>
	 */
	private static function watched(): array {
		$keys = apply_filters( 'igr_tracking_meta_keys', Shipping::TRACKING_META );
		$keys = is_array( $keys ) ? array_values( array_filter( $keys, 'is_string' ) ) : array();
		return array_merge( $keys, array( 'shipment_status', '_tracking_provider', '_tracking_url', 'ywot_carrier_name' ) );
	}
}
