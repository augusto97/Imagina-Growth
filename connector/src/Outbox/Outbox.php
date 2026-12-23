<?php
/**
 * Repositorio del outbox local: `{prefix}igr_outbox`.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Outbox;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Json;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\RateLimit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Tabla propia del plugin; las consultas son preparadas.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Los valores de IN (...) se pasan como arreglo; el sniff no cuenta arreglos.

/**
 * Nada se pierde: cada evento se guarda con un solo INSERT preparado y sale después por lotes.
 */
final class Outbox {

	public const STATUS_PENDING = 'pending';
	public const STATUS_SENDING = 'sending';
	public const STATUS_SENT    = 'sent';
	public const STATUS_DEAD    = 'dead';

	/** Segundos que una fila puede quedar en `sending` antes de recuperarse. */
	public const LEASE_SECONDS = 300;

	/** Carril de los pedidos, suscripciones, envíos, clientes y formularios en vivo: salen antes (0.67.0, G1). */
	public const LANE_PRIORITY = 0;

	/** Carril del resto (catálogo, sitio, reseñas, importación histórica). */
	public const LANE_NORMAL = 1;

	/** Carril de lo que genera cualquiera desde el navegador (carrito, checkout, cupón aplicado): se puede descartar. */
	public const LANE_BROWSER = 2;

	/** Tope de eventos del navegador pendientes (`IGR_OUTBOX_MAX_PENDING` o el filtro `igr_outbox_max_pending`). */
	public const MAX_PENDING_BROWSER = 100000;

	/** Opción autocargada con el estado del tope (aparte de `igr_state` para no pisar la conexión). */
	public const GUARD_OPTION = 'igr_outbox_guard';

	/** Eventos prioritarios que un lote adelanta cuando hay cola. */
	private const PRIORITY_BATCH = 100;

	/** Eventos del mismo carrito que viajan con un pedido adelantado (si son más, no se adelanta). */
	private const RELATED_MAX = 1000;

	/** Días que un evento del navegador puede esperar antes de que la purga lo borre (el hub ya no lo aprovecha). */
	private const BROWSER_MAX_AGE_DAYS = 14;

	/** Días que espera el resto (0.1.30): con el sitio sin conexión tanto tiempo, la tabla no puede crecer para siempre. */
	private const MAX_AGE_DAYS = 45;

	/** Filas que borra cada consulta de la purga. */
	private const PURGE_BATCH = 10000;

	/** Minutos entre dos escrituras del tope si no cambió nada: la opción carga en todas las páginas (0.1.30). */
	private const GUARD_WRITE_MINUTES = 30;

	/** Minutos sin revisar el tope para que lo cuente una visita: el envío no está corriendo. */
	private const GUARD_STALE_MINUTES = 45;

	private const PRIORITY_PREFIXES = array( 'order.', 'subscription.', 'shipment.', 'customer.', 'form.' );
	private const BROWSER_PREFIXES  = array( 'cart.', 'checkout.', 'coupon.applied' );

	/**
	 * Nombre de la tabla.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'igr_outbox';
	}

	/**
	 * SQL de creación (dbDelta).
	 */
	public static function schema(): string {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  event_id char(36) NOT NULL,
  event varchar(64) NOT NULL,
  payload longtext NOT NULL,
  status enum('pending','sending','sent','dead') NOT NULL DEFAULT 'pending',
  attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  next_attempt_at datetime NOT NULL,
  created_at datetime NOT NULL,
  sent_at datetime NULL DEFAULT NULL,
  last_error varchar(255) NULL DEFAULT NULL,
  lane tinyint(3) unsigned NOT NULL DEFAULT 1,
  grp varchar(64) NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY event_id (event_id),
  KEY status_next (status,next_attempt_at),
  KEY status_lane (status,lane,id),
  KEY grp (grp)
) {$charset};";
	}

	/**
	 * ¿Ya tiene la tabla los carriles (esquema 2)? Mientras no, todo sale en orden de llegada como antes.
	 */
	public static function has_lanes(): bool {
		return (int) ( Connection::state()['db'] ?? 1 ) >= 2;
	}

	/**
	 * Carril de un evento: los de pedidos en vivo primero; la importación histórica nunca adelanta.
	 *
	 * @param array<string, mixed> $envelope Sobre.
	 */
	public static function lane( array $envelope ): int {
		$event = (string) ( $envelope['event'] ?? '' );
		if ( 'import' === ( is_array( $envelope['source'] ?? null ) ? ( $envelope['source']['type'] ?? '' ) : '' ) ) {
			return self::LANE_NORMAL;
		}
		if ( 'order.updated' === $event && 'review' === ( ( (array) ( $envelope['properties'] ?? array() ) )['reason'] ?? '' ) ) {
			return self::LANE_NORMAL; // Los de la revisión de la noche son muchos y no corren prisa (0.1.27).
		}
		foreach ( self::BROWSER_PREFIXES as $prefix ) {
			if ( str_starts_with( $event, $prefix ) ) {
				return self::LANE_BROWSER;
			}
		}
		foreach ( self::PRIORITY_PREFIXES as $prefix ) {
			if ( str_starts_with( $event, $prefix ) ) {
				return self::LANE_PRIORITY;
			}
		}
		return self::LANE_NORMAL;
	}

	/**
	 * Grupo de un evento: el `cart_token` del carrito o el del pedido. Un pedido que se adelanta lleva consigo los
	 * eventos pendientes de su carrito, para que el hub vea el carrito antes que el pedido que lo cierra.
	 *
	 * @param array<string, mixed> $envelope Sobre.
	 */
	public static function group( array $envelope ): ?string {
		$props = is_array( $envelope['properties'] ?? null ) ? $envelope['properties'] : array();
		$token = $props['cart_token'] ?? ( is_array( $props['order'] ?? null ) ? ( $props['order']['cart_token'] ?? null ) : null );
		return is_string( $token ) && 1 === preg_match( '/^[a-f0-9]{16,64}$/', $token ) ? $token : null;
	}

	/**
	 * Tope de eventos del navegador pendientes.
	 */
	public static function max_pending(): int {
		$max = defined( 'IGR_OUTBOX_MAX_PENDING' ) ? (int) IGR_OUTBOX_MAX_PENDING : self::MAX_PENDING_BROWSER;
		/**
		 * Tope de eventos del navegador (carrito, checkout, cupón aplicado) pendientes de enviar. Al pasarlo, los nuevos
		 * se descartan hasta que la cola baje del 90 %. Los pedidos, clientes y formularios nunca se descartan.
		 *
		 * @param int $max Tope.
		 */
		return max( 100, (int) apply_filters( 'igr_outbox_max_pending', $max ) );
	}

	/**
	 * ¿Está la cola de eventos del navegador por encima del tope? Lo cuenta el envío de cada minuto (`Flusher`) y se lee
	 * de una opción autocargada (sin consultas). Si las tareas programadas no corren, una petición lo cuenta como mucho
	 * cada 45 minutos.
	 */
	public static function overflowing(): bool {
		$guard = get_option( self::GUARD_OPTION, array() );
		$guard = is_array( $guard ) ? $guard : array();
		if ( time() - (int) ( $guard['checked'] ?? 0 ) >= self::GUARD_STALE_MINUTES * MINUTE_IN_SECONDS && RateLimit::lock( 'outbox-guard', MINUTE_IN_SECONDS ) ) {
			$guard = self::refresh_guard();
		}
		return ! empty( $guard['since'] );
	}

	/**
	 * Cuenta los eventos del navegador pendientes y prende o apaga el tope (con 10 % de margen para no oscilar). La opción
	 * se escribe solo si el tope cambió o cada media hora (0.1.30): es autocargada, y escribirla cada minuto vaciaba la caché
	 * de opciones de las tiendas con caché de objetos.
	 *
	 * @return array{checked:int, pending:int, since:int|null}
	 */
	public static function refresh_guard(): array {
		global $wpdb;
		$table   = self::table();
		$pending = self::has_lanes()
			? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND lane = %d", self::STATUS_PENDING, self::LANE_BROWSER ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			: (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND (event LIKE %s OR event LIKE %s OR event = %s)", self::STATUS_PENDING, 'cart.%', 'checkout.%', 'coupon.applied' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$old     = get_option( self::GUARD_OPTION, array() );
		$old     = is_array( $old ) ? $old : array();
		$before  = ! empty( $old['since'] ) ? (int) $old['since'] : null;
		$since   = $before;
		$max     = self::max_pending();
		if ( null === $since && $pending >= $max ) {
			$since = time();
			Logger::warning( 'Hay demasiados datos de carritos por enviar: los nuevos se descartan hasta que baje la cola (los pedidos siguen entrando).', array( 'pending' => $pending ) );
		} elseif ( null !== $since && $pending < (int) floor( $max * 0.9 ) ) {
			$since = null;
		}
		$guard = array(
			'checked' => time(),
			'pending' => $pending,
			'since'   => $since,
		);
		if ( $before !== $since || time() - (int) ( $old['checked'] ?? 0 ) >= self::GUARD_WRITE_MINUTES * MINUTE_IN_SECONDS ) {
			update_option( self::GUARD_OPTION, $guard, true );
		}
		return $guard;
	}

	/**
	 * Guarda un evento (sobre completo). Un `event_id` repetido se ignora (idempotencia local).
	 *
	 * @param array<string, mixed> $envelope Sobre del evento.
	 * @param int                  $delay    Segundos antes de que el envío lo pueda tomar.
	 * @return bool true si se insertó.
	 */
	public static function insert( array $envelope, int $delay = 0 ): bool {
		global $wpdb;
		$lane = self::lane( $envelope );
		if ( self::LANE_BROWSER === $lane && self::overflowing() ) {
			return false; // Tope de la cola (G1): un pedido nunca llega aquí.
		}
		$now  = Dates::mysql_utc();
		$next = $delay > 0 ? Dates::mysql_utc( time() + $delay ) : $now;
		if ( self::has_lanes() ) {
			$sql = $wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (event_id, event, payload, status, attempts, next_attempt_at, created_at, lane, grp) VALUES (%s, %s, %s, %s, 0, %s, %s, %d, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(string) $envelope['event_id'],
				(string) $envelope['event'],
				Json::encode( $envelope ),
				self::STATUS_PENDING,
				$next,
				$now,
				$lane,
				self::group( $envelope )
			);
		} else {
			$sql = $wpdb->prepare(
				'INSERT IGNORE INTO ' . self::table() . ' (event_id, event, payload, status, attempts, next_attempt_at, created_at) VALUES (%s, %s, %s, %s, 0, %s, %s)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(string) $envelope['event_id'],
				(string) $envelope['event'],
				Json::encode( $envelope ),
				self::STATUS_PENDING,
				$next,
				$now
			);
		}
		$result = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return 1 === $result;
	}

	/**
	 * Reemplaza el sobre de un evento que todavía no salió (debounce): un solo UPDATE.
	 *
	 * @param string               $event_id ID del evento.
	 * @param array<string, mixed> $envelope Sobre nuevo (mismo `event_id`).
	 * @param int                  $delay    Segundos de espera desde ahora.
	 * @return bool true si se reemplazó (false si ya se envió o se está enviando).
	 */
	public static function replace_pending( string $event_id, array $envelope, int $delay = 0 ): bool {
		global $wpdb;
		$table  = self::table();
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET payload = %s, next_attempt_at = %s WHERE event_id = %s AND status = %s AND attempts = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				Json::encode( $envelope ),
				Dates::mysql_utc( time() + max( 0, $delay ) ),
				$event_id,
				self::STATUS_PENDING
			)
		);
		return 1 === $result;
	}

	/**
	 * Toma eventos pendientes y los marca `sending` con un plazo (lease).
	 *
	 * @param int $limit     Máximo de eventos.
	 * @param int $max_bytes Máximo de bytes sin comprimir.
	 * @return list<array{id:int, event_id:string, event:string, payload:string, attempts:int}>
	 */
	public static function claim( int $limit, int $max_bytes ): array {
		global $wpdb;
		$table = self::table();
		$now   = Dates::mysql_utc();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_id, event, payload, attempts FROM {$table} WHERE status = %s AND next_attempt_at <= %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_PENDING,
				$now,
				$limit
			),
			ARRAY_A
		);
		if ( empty( $rows ) ) {
			return array();
		}
		if ( count( $rows ) >= $limit && self::has_lanes() ) {
			$rows = self::with_priority( $rows, $limit, $now );
		}
		$picked = array();
		$bytes  = 0;
		foreach ( $rows as $row ) {
			$size = strlen( (string) $row['payload'] );
			if ( array() !== $picked && $bytes + $size > $max_bytes ) {
				break;
			}
			$bytes   += $size;
			$picked[] = array(
				'id'       => (int) $row['id'],
				'event_id' => (string) $row['event_id'],
				'event'    => (string) $row['event'],
				'payload'  => (string) $row['payload'],
				'attempts' => (int) $row['attempts'],
			);
		}
		// El lote sale en orden de llegada: lo adelantado va después de lo más viejo que alcanzó a entrar.
		usort( $picked, static fn ( array $a, array $b ): int => $a['id'] <=> $b['id'] );
		$ids          = array_column( $picked, 'id' );
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, next_attempt_at = %s WHERE status = %s AND id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( self::STATUS_SENDING, Dates::mysql_utc( time() + self::LEASE_SECONDS ), self::STATUS_PENDING ), $ids )
			)
		);
		return $picked;
	}

	/**
	 * Con cola: los pedidos en vivo (y los eventos pendientes de su carrito) pasan delante de lo que esperaba (G1).
	 * Devuelve primero lo adelantado y después lo más viejo, sin pasar de `$limit`.
	 *
	 * @param list<array<string, mixed>> $fifo  Filas en orden de llegada (ya hay `$limit`).
	 * @param int                        $limit Máximo de eventos.
	 * @param string                     $now   Ahora (UTC, MySQL).
	 * @return list<array<string, mixed>>
	 */
	private static function with_priority( array $fifo, int $limit, string $now ): array {
		global $wpdb;
		$table = self::table();
		$last  = (int) $fifo[ count( $fifo ) - 1 ]['id'];
		$prio  = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, event_id, event, payload, attempts, grp FROM {$table} WHERE status = %s AND lane = %d AND id > %d AND next_attempt_at <= %s ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_PENDING,
				self::LANE_PRIORITY,
				$last,
				$now,
				min( self::PRIORITY_BATCH, max( 1, intdiv( $limit, 2 ) ) )
			),
			ARRAY_A
		);
		if ( array() === $prio ) {
			return $fifo;
		}
		$front  = array();
		$groups = array();
		foreach ( $prio as $row ) {
			$front[ (int) $row['id'] ] = $row;
			if ( is_string( $row['grp'] ?? null ) && '' !== $row['grp'] ) {
				$groups[ $row['grp'] ] = true;
			}
		}
		if ( array() !== $groups ) {
			$groups       = array_keys( $groups );
			$placeholders = implode( ',', array_fill( 0, count( $groups ), '%s' ) );
			$related      = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, event_id, event, payload, attempts, grp FROM {$table} WHERE grp IN ({$placeholders}) AND status = %s AND next_attempt_at <= %s AND id < %d ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( $groups, array( self::STATUS_PENDING, $now, (int) max( array_keys( $front ) ), self::RELATED_MAX ) )
				),
				ARRAY_A
			);
			if ( count( $related ) >= self::RELATED_MAX ) {
				return $fifo; // Un carrito enorme: mejor en orden que un pedido antes que su carrito.
			}
			foreach ( $related as $row ) {
				$front[ (int) $row['id'] ] = $row;
			}
		}
		ksort( $front );
		// Cortar por el final deja cada pedido con todo su carrito (lo de su carrito siempre tiene un id menor).
		$front = array_slice( $front, 0, $limit, true );
		$room  = $limit - count( $front );
		$kept  = array();
		foreach ( $fifo as $row ) {
			if ( isset( $front[ (int) $row['id'] ] ) ) {
				continue;
			}
			if ( count( $kept ) >= $room ) {
				break;
			}
			$kept[] = $row;
		}
		// Lo que quedó fuera del inicio de la cola y es de un carrito adelantado ya viene en `$front`.
		return array_merge( array_values( $front ), $kept );
	}

	/**
	 * Marca enviados.
	 *
	 * @param list<int> $ids IDs.
	 */
	public static function mark_sent( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, sent_at = %s, last_error = NULL WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( self::STATUS_SENT, Dates::mysql_utc() ), $ids )
			)
		);
	}

	/**
	 * Marca un evento como muerto con su motivo (rechazo del hub o intentos agotados).
	 *
	 * @param list<int> $ids    IDs.
	 * @param string    $reason Motivo.
	 */
	public static function mark_dead( array $ids, string $reason ): void {
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, last_error = %s WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( self::STATUS_DEAD, mb_substr( $reason, 0, 255 ) ), $ids )
			)
		);
	}

	/**
	 * Devuelve filas a pendientes con espera exponencial; las que agotan intentos pasan a `dead`.
	 *
	 * @param list<array{id:int, attempts:int}> $rows  Filas tomadas.
	 * @param string                            $error Motivo.
	 */
	public static function mark_retry( array $rows, string $error ): void {
		global $wpdb;
		$table    = self::table();
		$by_count = array();
		foreach ( $rows as $row ) {
			$by_count[ $row['attempts'] + 1 ][] = $row['id'];
		}
		foreach ( $by_count as $attempts => $ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$status       = Backoff::exhausted( $attempts ) ? self::STATUS_DEAD : self::STATUS_PENDING;
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, attempts = %d, next_attempt_at = %s, last_error = %s WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					array_merge( array( $status, min( 255, $attempts ), Dates::mysql_utc( time() + Backoff::delay( $attempts ) ), mb_substr( $error, 0, 255 ) ), $ids )
				)
			);
		}
	}

	/**
	 * Devuelve filas a pendientes sin contar un intento (lote partido por tamaño o una falla de la conexión).
	 *
	 * @param list<int> $ids IDs.
	 */
	public static function release( array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		global $wpdb;
		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, next_attempt_at = %s WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( self::STATUS_PENDING, Dates::mysql_utc() ), $ids )
			)
		);
	}

	/**
	 * Recupera filas que quedaron en `sending` (proceso interrumpido).
	 */
	public static function recover_stale(): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE status = %s AND next_attempt_at < %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_PENDING,
				self::STATUS_SENDING,
				Dates::mysql_utc()
			)
		);
	}

	/**
	 * Reintento manual de los muertos (Diagnóstico).
	 *
	 * @param list<int>|null $ids IDs o null para todos.
	 */
	public static function retry_dead( ?array $ids = null ): int {
		global $wpdb;
		$table = self::table();
		if ( null === $ids ) {
			return (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET status = %s, attempts = 0, next_attempt_at = %s WHERE status = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					self::STATUS_PENDING,
					Dates::mysql_utc(),
					self::STATUS_DEAD
				)
			);
		}
		if ( array() === $ids ) {
			return 0;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, attempts = 0, next_attempt_at = %s WHERE status = %s AND id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( self::STATUS_PENDING, Dates::mysql_utc(), self::STATUS_DEAD ), $ids )
			)
		);
	}

	/**
	 * Rescata lo que murió sin que el hub lo hubiera rechazado (0.1.30): los plugins de antes gastaban sus 10 intentos con el
	 * hub caído, sin internet o con un cortafuegos en el camino. Lo que el hub no quiso por su contenido se queda como está.
	 *
	 * @param int $limit Máximo de filas por vez.
	 * @return int Filas rescatadas.
	 */
	public static function revive( int $limit = 2000 ): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s, attempts = 0, next_attempt_at = %s WHERE status = %s AND (last_error IS NULL OR (last_error NOT LIKE %s AND last_error NOT LIKE %s AND last_error NOT LIKE %s AND last_error NOT LIKE %s AND last_error <> %s)) LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				self::STATUS_PENDING,
				Dates::mysql_utc(),
				self::STATUS_DEAD,
				'rejected:%',
				'HTTP 400 %',
				'HTTP 413%',
				'HTTP 422 %',
				'too_large',
				$limit
			)
		);
	}

	/**
	 * Purga diaria: enviados de más de 7 días, muertos de más de 30, eventos del navegador pendientes de más de 14 y el resto
	 * de los pendientes de más de 45. Repite por tandas hasta terminar o hasta gastar el tiempo (0.1.30): una tienda grande
	 * genera más filas al día de las que cabían en una sola.
	 *
	 * @param int $budget_seconds Tiempo máximo; siempre hace al menos una tanda.
	 * @return int Filas borradas.
	 */
	public static function purge( int $budget_seconds = 20 ): int {
		$until   = microtime( true ) + $budget_seconds;
		$deleted = self::delete_where( 'status = %s AND sent_at < %s', array( self::STATUS_SENT, Dates::mysql_utc( time() - 7 * DAY_IN_SECONDS ) ), $until );
		if ( 0 === $deleted || microtime( true ) < $until ) {
			$deleted += self::delete_where( 'status = %s AND created_at < %s', array( self::STATUS_DEAD, Dates::mysql_utc( time() - 30 * DAY_IN_SECONDS ) ), $until );
			// Eventos del navegador que esperan hace más de 14 días (G1): el hub ya no los aprovecha. Nunca un pedido.
			$stale = self::delete_where(
				'status = %s AND created_at < %s AND (event LIKE %s OR event LIKE %s OR event = %s)',
				array( self::STATUS_PENDING, Dates::mysql_utc( time() - self::BROWSER_MAX_AGE_DAYS * DAY_IN_SECONDS ), 'cart.%', 'checkout.%', 'coupon.applied' ),
				$until
			);
			if ( $stale > 0 ) {
				Logger::warning( 'Se borraron datos de carritos que llevaban más de 14 días sin poder enviarse.', array( 'count' => $stale ) );
			}
			$lost = self::delete_where( 'status = %s AND created_at < %s', array( self::STATUS_PENDING, Dates::mysql_utc( time() - self::MAX_AGE_DAYS * DAY_IN_SECONDS ) ), $until );
			if ( $lost > 0 ) {
				Logger::error( 'Se borraron datos que llevaban más de 45 días sin poder enviarse. Al volver a conectar el sitio, importa el historial para recuperar los pedidos.', array( 'count' => $lost ) );
			}
			$deleted += $stale + $lost;
		}
		RateLimit::purge();
		self::refresh_guard();
		return $deleted;
	}

	/**
	 * Borra por tandas las filas que cumplen una condición.
	 *
	 * @param string       $where Condición con marcadores.
	 * @param list<string> $args  Valores.
	 * @param float        $until Hasta cuándo (`microtime`).
	 * @return int Filas borradas.
	 */
	private static function delete_where( string $where, array $args, float $until ): int {
		global $wpdb;
		$total = 0;
		do {
			$deleted = (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE ' . $where . ' LIMIT ' . self::PURGE_BATCH, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- La condición es fija y lleva sus marcadores.
			$total  += $deleted;
		} while ( $deleted >= self::PURGE_BATCH && microtime( true ) < $until );
		return $total;
	}

	/**
	 * Borra los pendientes (al desconectar: llevan el site_id anterior).
	 *
	 * @param bool $all Borrar también enviados y muertos.
	 */
	public static function clear( bool $all = false ): void {
		global $wpdb;
		$table = self::table();
		if ( $all ) {
			$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
			return;
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN (%s, %s)", self::STATUS_PENDING, self::STATUS_SENDING ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Adelanta los pendientes que esperaban: quedan listos para enviarse ya (envío forzado desde el admin).
	 *
	 * @param bool $only_connection Solo los que esperaban por una falla de la conexión, cuando el hub vuelve a aceptar (0.1.30).
	 *                              Lo que espera a propósito (el correo que la persona todavía escribe en el pago) y lo que
	 *                              el hub no entendió siguen esperando su turno.
	 * @return int Eventos adelantados.
	 */
	public static function expedite( bool $only_connection = false ): int {
		global $wpdb;
		$table = self::table();
		$now   = Dates::mysql_utc();
		$sql   = "UPDATE {$table} SET next_attempt_at = %s WHERE status = %s AND next_attempt_at > %s";
		$args  = array( $now, self::STATUS_PENDING, $now );
		if ( $only_connection ) {
			$sql .= ' AND attempts > 0 AND (last_error IS NULL OR (last_error NOT LIKE %s AND last_error NOT LIKE %s))';
			array_push( $args, 'HTTP 400 %', 'HTTP 422 %' );
		}
		return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Lleva sus marcadores.
	}

	/**
	 * Conteo por estado.
	 *
	 * @return array{pending:int, sending:int, sent:int, dead:int, oldest_pending_at:?string}
	 */
	public static function stats(): array {
		global $wpdb;
		$table  = self::table();
		$counts = array(
			'pending'           => 0,
			'sending'           => 0,
			'sent'              => 0,
			'dead'              => 0,
			'oldest_pending_at' => null,
		);
		$rows   = $wpdb->get_results( "SELECT status, COUNT(*) AS n, MIN(created_at) AS oldest FROM {$table} GROUP BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$counts[ $row['status'] ] = (int) $row['n'];
			if ( self::STATUS_PENDING === $row['status'] && null !== $row['oldest'] ) {
				$counts['oldest_pending_at'] = gmdate( 'c', (int) strtotime( $row['oldest'] . ' UTC' ) );
			}
		}
		return $counts;
	}

	/**
	 * Eventos de las últimas 24 h por tipo.
	 *
	 * @return array<string, int>
	 */
	public static function last_24h_by_event(): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT event, COUNT(*) AS n FROM {$table} WHERE created_at >= %s GROUP BY event ORDER BY n DESC", Dates::mysql_utc( time() - DAY_IN_SECONDS ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		$out   = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['event'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Últimos eventos muertos (sin el payload: puede tener datos personales).
	 *
	 * @param int $limit Máximo.
	 * @return list<array<string, mixed>>
	 */
	public static function dead( int $limit = 50 ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, event_id, event, attempts, last_error, created_at FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d", self::STATUS_DEAD, $limit ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return array_values( (array) $rows );
	}
}
