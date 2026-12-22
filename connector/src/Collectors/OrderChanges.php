<?php
/**
 * Pedidos que cambiaron en la tienda sin cambiar de estado (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use Automattic\WooCommerce\Utilities\OrderUtil;
use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Backfill\Scope;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\OrderEvents;
use ImaginaGrowth\Connector\Events\OrderPayload;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Support\Logger;

/**
 * Compara cada pedido con lo último que el hub recibió de él y manda la foto (`order.updated`) solo si cambió algo que
 * importa. Todo pasa en una tarea: guardar un pedido o pagar en el checkout no hace nada de más.
 *
 * - Cada 5 minutos, los pedidos movidos desde la pasada anterior.
 * - De noche, por tandas, los de los últimos 30 días: lo que se perdió, y los que están en la papelera sin haberlo avisado.
 *
 * Lo recibido queda en `{prefijo}igr_orders`: el número del pedido, una huella y su fecha, sin datos de la persona. En una
 * meta del pedido no puede ir: guardarla mueve la fecha del pedido, y con ella la cancelación automática de WooCommerce.
 */
final class OrderChanges {

	/** Hasta dónde se revisaron los movidos: hora UNIX y último pedido de esa hora. */
	public const OPTION = 'igr_orders_seen';

	/** Último pedido de la revisión de la noche en curso (no existe si no hay ninguna). */
	public const NIGHT_OPTION = 'igr_orders_night';

	/** Contrato que entiende `order.updated`. */
	private const SCHEMA = 19;

	/** Huella de un pedido que ya se avisó como borrado. */
	private const DELETED = 'trash';

	/** Lo recién guardado espera a que salgan los eventos de la propia compra. */
	private const SETTLE = 2 * MINUTE_IN_SECONDS;

	private const NIGHT_DAYS = 30;
	private const KEEP_DAYS  = 45;
	private const LIMIT      = 200;
	private const BUDGET     = 15;

	/**
	 * Nombre de la tabla.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'igr_orders';
	}

	/**
	 * SQL de creación (dbDelta).
	 */
	public static function schema(): string {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
  order_id bigint(20) unsigned NOT NULL,
  hash varchar(32) NOT NULL,
  modified datetime NOT NULL,
  seen_at datetime NOT NULL,
  PRIMARY KEY  (order_id),
  KEY seen_at (seen_at)
) {$charset};";
	}

	/**
	 * ¿Existe ya la tabla (esquema 3)?
	 */
	public static function ready(): bool {
		return (int) ( Connection::state()['db'] ?? 1 ) >= 3;
	}

	/**
	 * Lo que el hub acaba de aceptar: la última foto de cada pedido, o que se borró.
	 *
	 * @param list<array{event:string, payload:string}> $rows Filas enviadas del outbox.
	 */
	public static function delivered( array $rows ): void {
		if ( ! self::ready() ) {
			return;
		}
		$seen = array();
		$old  = time() - self::KEEP_DAYS * DAY_IN_SECONDS;
		foreach ( $rows as $row ) {
			if ( ! str_starts_with( $row['event'], 'order.' ) ) {
				continue;
			}
			$envelope = json_decode( $row['payload'], true );
			$props    = is_array( $envelope ) && is_array( $envelope['properties'] ?? null ) ? $envelope['properties'] : array();
			$order    = is_array( $props['order'] ?? null ) ? $props['order'] : null;
			$id       = (int) ( $order['order_id'] ?? $props['order_id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			if ( 'order.status_changed' === $row['event'] && 'trash' === ( $props['to'] ?? '' ) ) {
				$seen[ $id ] = array( self::DELETED, time() );
			} elseif ( null !== $order && (int) strtotime( (string) ( $order['created_at'] ?? '' ) ) >= $old ) {
				// Los más viejos no entran en la revisión de la noche: no hace falta guardarlos.
				$seen[ $id ] = array( self::fingerprint( $order ), (int) strtotime( (string) ( $order['modified_at'] ?? '' ) ) );
			}
		}
		self::remember( $seen );
	}

	/**
	 * Empieza la revisión de la noche (con la del catálogo) y olvida los pedidos que ya no entran en ella.
	 */
	public static function start_night(): void {
		if ( ! self::ready() ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE seen_at < %s', Dates::mysql_utc( time() - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		update_option( self::NIGHT_OPTION, 0, false );
	}

	/**
	 * Una pasada (cada 5 minutos).
	 */
	public static function run(): void {
		$factory = EventFactory::current();
		// Un hub anterior no conoce `order.updated`: se espera a que lo anuncie.
		if ( ! Connection::is_connected() || null === $factory || $factory->schema < self::SCHEMA || ! self::ready() ) {
			return;
		}
		$events = new OrderEvents( $factory );
		$stop   = time() + self::BUDGET;
		self::edited( $events, $stop );
		$cursor = get_option( self::NIGHT_OPTION, false );
		// Mientras se importa la historia, los pedidos ya van en camino.
		if ( false !== $cursor && time() < $stop && ! in_array( Runner::state()['status'] ?? '', array( 'queued', 'running' ), true ) ) {
			self::night( $events, (int) $cursor, $stop );
		}
	}

	/**
	 * Los pedidos que alguien movió desde la pasada anterior.
	 *
	 * @param OrderEvents $events Constructor de eventos.
	 * @param int         $stop   Hora UNIX para parar.
	 */
	private static function edited( OrderEvents $events, int $stop ): void {
		$until  = time() - self::SETTLE;
		$stored = get_option( self::OPTION, array() );
		$since  = is_array( $stored ) ? (int) ( $stored['at'] ?? 0 ) : 0;
		$last   = is_array( $stored ) ? (int) ( $stored['id'] ?? 0 ) : 0;
		// La primera vez, solo la última hora: lo anterior lo encuentra la revisión de la noche.
		$since = 0 === $since ? $until - HOUR_IN_SECONDS : max( $since, $until - WEEK_IN_SECONDS );
		if ( $since > $until ) {
			return;
		}
		$from = Dates::mysql_utc( $since );
		$rows = self::candidates(
			'(o.{modified} > %s OR (o.{modified} = %s AND o.{id} > %d)) AND o.{modified} <= %s AND (s.order_id IS NULL OR s.modified <> o.{modified}) ORDER BY o.{modified}, o.{id}',
			array( $from, $from, $last, Dates::mysql_utc( $until ) ),
			Scope::statuses()
		);
		$next = array(
			'at' => $until,
			'id' => PHP_INT_MAX,
		);
		foreach ( $rows as $i => $row ) {
			self::check( $events, (int) $row['id'], $row, 'edited' );
			if ( time() >= $stop || self::LIMIT - 1 === $i ) {
				$next = array(
					'at' => (int) strtotime( $row['modified'] . ' UTC' ),
					'id' => (int) $row['id'],
				);
				break;
			}
		}
		update_option( self::OPTION, $next, false );
	}

	/**
	 * Una tanda de la revisión de la noche.
	 *
	 * @param OrderEvents $events Constructor de eventos.
	 * @param int         $cursor Último pedido revisado.
	 * @param int         $stop   Hora UNIX para parar.
	 */
	private static function night( OrderEvents $events, int $cursor, int $stop ): void {
		// Con pedidos como entradas, versiones viejas de WooCommerce no mueven la fecha al cambiar solo un producto: se
		// comparan todos. Con las tablas de pedidos basta la fecha.
		$moved = self::hpos() ? 's.modified <> o.{modified}' : '1 = 1';
		// Los de antes de conectar la tienda, solo si se importaron.
		$from  = Runner::state()['from'] ?? null;
		$since = max( time() - self::NIGHT_DAYS * DAY_IN_SECONDS, is_string( $from ) ? Scope::from_timestamp( $from ) : (int) ( Connection::data()['connected_at'] ?? 0 ) );
		$rows  = self::candidates(
			"o.{id} > %d AND o.{created} >= %s AND o.{modified} <= %s AND (s.order_id IS NULL OR (o.{status} = 'trash' AND s.hash <> %s) OR (o.{status} <> 'trash' AND {$moved})) ORDER BY o.{id}",
			array( $cursor, Dates::mysql_utc( $since ), Dates::mysql_utc( time() - self::SETTLE ), self::DELETED ),
			array_merge( Scope::statuses(), array( 'trash' ) )
		);
		foreach ( $rows as $i => $row ) {
			self::check( $events, (int) $row['id'], $row, 'review' );
			if ( time() >= $stop || self::LIMIT - 1 === $i ) {
				update_option( self::NIGHT_OPTION, (int) $row['id'], false );
				return;
			}
		}
		delete_option( self::NIGHT_OPTION );
	}

	/**
	 * Compara un pedido con lo que recibió el hub y registra lo que haga falta. El `event_id` sale de la huella y la fecha:
	 * mientras un cambio espera en la cola, volver a encontrarlo no lo repite.
	 *
	 * @param OrderEvents                                          $events Constructor de eventos.
	 * @param int                                                  $id     Pedido.
	 * @param array{status:string, modified:string, hash:?string} $row    Fila de `candidates()`.
	 * @param string                                               $reason `edited` o `review`.
	 */
	private static function check( OrderEvents $events, int $id, array $row, string $reason ): void {
		try {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$modified = (int) strtotime( $row['modified'] . ' UTC' );
			if ( 'trash' === $row['status'] ) {
				Recorder::record( $events->deleted( $order, (string) $order->get_meta( '_wp_trash_meta_status', true ), $modified ) );
				return;
			}
			// WooCommerce ya le quitó los datos de la persona: su foto no trae nada que sirva.
			if ( 'yes' === $order->get_meta( '_anonymized', true ) ) {
				self::remember( array( $id => array( (string) $row['hash'], $modified ) ) );
				return;
			}
			$payload = OrderPayload::from( $order );
			$hash    = self::fingerprint( $payload );
			if ( $hash === $row['hash'] ) {
				self::remember( array( $id => array( $hash, $modified ) ) );
				return;
			}
			Recorder::record( $events->updated( $order, $reason, $payload, $hash . ':' . $modified ) );
		} catch ( \Throwable $e ) {
			Logger::error( 'Error al revisar un pedido: ' . $e->getMessage(), array( 'order' => $id ) );
		}
	}

	/**
	 * Huella de lo que le importa al hub: estado, total, productos, cupones, envío, pago y datos de la persona. El costo, las
	 * categorías y las fechas no cuentan: cambian sin que nadie toque el pedido.
	 *
	 * @param array<string, mixed> $order Objeto `order` del contrato.
	 */
	public static function fingerprint( array $order ): string {
		$order = (array) json_decode( Json::encode( $order ), true );
		$items = array();
		foreach ( (array) ( $order['items'] ?? array() ) as $item ) {
			$items[] = array_intersect_key( (array) $item, array_flip( array( 'product_id', 'variation_id', 'name', 'qty', 'unit_price', 'line_total' ) ) );
		}
		$parts = array_intersect_key( $order, array_flip( array( 'status', 'currency', 'totals', 'coupons', 'billing', 'shipping', 'customer_ref' ) ) );
		ksort( $parts );
		return md5( (string) wp_json_encode( array( $parts, $items, $order['payment_method']['id'] ?? null, $order['shipping_method']['id'] ?? null ) ) );
	}

	/**
	 * Guarda lo último que se sabe de cada pedido.
	 *
	 * @param array<int, array{0:string, 1:int}> $seen Pedido => huella y fecha de modificación (hora UNIX).
	 */
	private static function remember( array $seen ): void {
		if ( array() === $seen ) {
			return;
		}
		global $wpdb;
		$values = array();
		foreach ( $seen as $id => [ $hash, $modified ] ) {
			array_push( $values, $id, $hash, Dates::mysql_utc( $modified ), Dates::mysql_utc() );
		}
		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'INSERT INTO ' . self::table() . ' (order_id, hash, modified, seen_at) VALUES ' . implode( ', ', array_fill( 0, count( $seen ), '(%d, %s, %s, %s)' ) ) . ' ON DUPLICATE KEY UPDATE hash = VALUES(hash), modified = VALUES(modified), seen_at = VALUES(seen_at)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				$values
			)
		);
	}

	/**
	 * Pedidos que cumplen la condición, con lo que se sabe de ellos: una consulta de lectura, sin cargarlos.
	 *
	 * @param string       $where    Condición y orden, con `{id}`, `{status}`, `{modified}` y `{created}` como columnas.
	 * @param list<mixed>  $values   Valores de la condición.
	 * @param list<string> $statuses Estados, con `wc-`.
	 * @return list<array{id:string, status:string, modified:string, hash:?string}>
	 */
	private static function candidates( string $where, array $values, array $statuses ): array {
		global $wpdb;
		$hpos  = self::hpos();
		$cols  = $hpos
			? array( 'id', 'status', 'date_updated_gmt', 'date_created_gmt', 'type' )
			: array( 'ID', 'post_status', 'post_modified_gmt', 'post_date_gmt', 'post_type' );
		$table = $hpos ? OrderUtil::get_table_for_orders() : $wpdb->posts;
		$where = str_replace( array( '{id}', '{status}', '{modified}', '{created}' ), $cols, $where );
		$in    = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT o.{$cols[0]} AS id, o.{$cols[1]} AS status, o.{$cols[2]} AS modified, s.hash FROM {$table} o LEFT JOIN " . self::table() . " s ON s.order_id = o.{$cols[0]} WHERE o.{$cols[4]} = 'shop_order' AND o.{$cols[1]} IN ({$in}) AND {$where} LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $statuses, $values, array( self::LIMIT ) )
			),
			ARRAY_A
		);
	}

	/**
	 * ¿Los pedidos viven en sus propias tablas (HPOS)? Si no, son entradas de WordPress.
	 */
	public static function hpos(): bool {
		return class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
