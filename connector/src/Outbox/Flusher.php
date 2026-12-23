<?php
/**
 * Envío del outbox al hub por lotes firmados y comprimidos.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Outbox;

use ImaginaGrowth\Connector\Collectors\OrderChanges;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Http;
use ImaginaGrowth\Connector\Support\HttpResponse;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\RateLimit;

/**
 * Acción `igr_flush_outbox` (cada minuto) e `igr_flush_now` (tras cada lote del backfill).
 *
 * Toma hasta 500 eventos o 1 MB comprimido, los envía a `/v1/s` y procesa la respuesta
 * (docs/api-connector.md §4.1). Repite mientras quede tiempo en el presupuesto.
 *
 * Desde la 0.1.30 una falla de la conexión (red, firma, cortafuegos, límite o hub en mantenimiento) no dice nada de los
 * datos: no gasta sus intentos. Se guardan como estaban y es el envío entero el que espera (1, 2, 5, 10 y 15 minutos, o lo
 * que pida `Retry-After`, como mucho una hora). Solo cuenta un intento lo que el hub no entiende, y un dato malo no arrastra
 * a los demás de su lote.
 */
final class Flusher {

	public const MAX_EVENTS     = 500;
	public const MAX_GZIP_BYTES = 1048576;
	public const STATUS_OPTION  = 'igr_flush_status';

	/** Bytes sin comprimir que se toman por lote antes de comprimir (luego se ajusta). */
	private const MAX_RAW_BYTES = 8388608;

	/** Segundos de espera de todo el envío según cuántas veces seguidas falló la conexión. */
	private const PAUSES = array( 60, 120, 300, 600, 900 );

	/** Lo máximo que se espera, aunque el hub pida más. */
	private const MAX_PAUSE = HOUR_IN_SECONDS;

	/**
	 * ¿El hub espera que el dueño diga qué es esta dirección? Null: en este envío no lo dijo.
	 *
	 * @var bool|null
	 */
	private static ?bool $address_pending = null;

	/**
	 * Ejecuta el envío.
	 *
	 * @param int  $budget_seconds Tiempo máximo.
	 * @param bool $force          Lo pidió una persona: no espera la pausa de una falla anterior.
	 * @return array{batches:int, sent:int, dead:int, retried:int, error:?string}
	 */
	public static function run( int $budget_seconds = 20, bool $force = false ): array {
		$stats = array(
			'batches' => 0,
			'sent'    => 0,
			'dead'    => 0,
			'retried' => 0,
			'error'   => null,
		);
		if ( ! Connection::is_connected() || Connection::is_copy() ) {
			return $stats;
		}
		$url = Connection::endpoint( 'ingest_server' );
		if ( '' === $url ) {
			$stats['error'] = 'sin endpoint de ingesta';
			return $stats;
		}
		if ( ! $force && self::next_try() > time() ) {
			$stats['error'] = 'en pausa hasta el próximo intento';
			return $stats;
		}
		if ( ! self::lock() ) {
			$stats['error'] = 'otro envío en curso';
			return $stats;
		}
		$status = self::status();
		$down   = null;
		try {
			Outbox::recover_stale();
			Outbox::refresh_guard(); // Tope de la cola del navegador (G1): se cuenta aquí, no en la petición del visitante.
			$deadline  = microtime( true ) + $budget_seconds;
			$limit     = self::batch_cap();
			$recovered = false;
			do {
				$rows = Outbox::claim( $limit, self::MAX_RAW_BYTES );
				if ( array() === $rows ) {
					break;
				}
				$result = self::send_batch( $url, $rows );
				++$stats['batches'];
				$stats['sent']    += $result['sent'];
				$stats['dead']    += $result['dead'];
				$stats['retried'] += $result['retried'];
				if ( $result['accepted'] && ! $recovered ) {
					$recovered = true;
					$status    = self::recover( $status );
				}
				if ( null !== $result['error'] ) {
					$stats['error'] = $result['error'];
					$down           = $result['down'];
					break;
				}
			} while ( microtime( true ) < $deadline );
		} finally {
			self::unlock();
		}
		self::watch_address();
		self::save_status( $status, $stats, $down );
		return $stats;
	}

	/**
	 * El hub dice en cada respuesta si espera saber qué es esta dirección (0.1.30). Si cambió, se vuelve a leer la configuración,
	 * que trae dónde se responde; como mucho cada 10 minutos.
	 */
	private static function watch_address(): void {
		if ( null !== self::$address_pending && ( 'pending' === RemoteConfig::address()['status'] ) !== self::$address_pending && RateLimit::lock( 'address-config', 10 * MINUTE_IN_SECONDS ) ) {
			Scheduler::next( Scheduler::CONFIG, 0 );
		}
		self::$address_pending = null;
	}

	/**
	 * Cuándo se vuelve a intentar después de una falla de la conexión (0: sin pausa).
	 */
	public static function next_try(): int {
		return (int) ( self::status()['wait_until'] ?? 0 );
	}

	/**
	 * Quita la pausa: lo pidió una persona («Enviar ahora», «Volver a intentar») o el hub.
	 */
	public static function resume(): void {
		$status = self::status();
		if ( ! empty( $status['wait_until'] ) ) {
			update_option( self::STATUS_OPTION, array_merge( $status, array( 'wait_until' => 0 ) ), false );
		}
	}

	/**
	 * Olvida las fallas anteriores: eran de las claves de antes (al conectar).
	 */
	public static function forget_failures(): void {
		$status = self::status();
		if ( array() !== $status ) {
			$clean = array(
				'last_error'    => null,
				'fails'         => 0,
				'failing_since' => null,
				'wait_until'    => 0,
			);
			update_option( self::STATUS_OPTION, array_merge( $status, $clean ), false );
		}
	}

	/**
	 * Estado guardado del envío.
	 *
	 * @return array<string, mixed>
	 */
	public static function status(): array {
		$status = get_option( self::STATUS_OPTION, array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * El hub volvió a aceptar un lote (S3 y S10 de la auditoría): sale ya lo que esperaba un reintento, hasta doce horas con los
	 * plugins de antes, y se rescata por tandas lo que murió sin que el hub lo rechazara. Si no queda nada que rescatar, no se
	 * vuelve a mirar en una hora.
	 *
	 * @param array<string, mixed> $status Estado guardado.
	 * @return array<string, mixed> Con las fallas en cero.
	 */
	private static function recover( array $status ): array {
		if ( ! empty( $status['fails'] ) || ! isset( $status['revive_after'] ) ) {
			Outbox::expedite( true );
			$status['revive_after'] = 0;
		}
		if ( time() >= (int) $status['revive_after'] ) {
			$status['revive_after'] = Outbox::revive() > 0 ? 0 : time() + HOUR_IN_SECONDS;
		}
		$status['fails']         = 0;
		$status['failing_since'] = null;
		return $status;
	}

	/**
	 * Envía un lote.
	 *
	 * @param string                                                                                     $url  Endpoint.
	 * @param list<array{id:int, event_id:string, event:string, payload:string, attempts:int}> $rows Filas.
	 * @return array{sent:int, dead:int, retried:int, error:?string, accepted:bool, down:?int} `accepted`: el hub aceptó algo;
	 *         `down`: falló la conexión, con los segundos que pidió esperar el hub (0 si no dijo).
	 */
	private static function send_batch( string $url, array $rows ): array {
		$out = array(
			'sent'     => 0,
			'dead'     => 0,
			'retried'  => 0,
			'error'    => null,
			'accepted' => false,
			'down'     => null,
		);
		// Ajusta el lote para que comprimido no pase de 1 MB.
		$body  = self::body( $rows );
		$count = count( $rows );
		$size  = strlen( (string) gzencode( $body, 6 ) );
		while ( $count > 1 && $size > self::MAX_GZIP_BYTES ) {
			$half = (int) ceil( $count / 2 );
			Outbox::release( array_column( array_slice( $rows, $half ), 'id' ) );
			$rows  = array_slice( $rows, 0, $half );
			$body  = self::body( $rows );
			$count = count( $rows );
			$size  = strlen( (string) gzencode( $body, 6 ) );
		}

		$response = Http::signed( 'POST', $url, $body, Connection::site_id(), Connection::secret(), true, 15 );
		// El host de ingesta no existe en el DNS (falta `in.<dominio>`): se pasa al dominio principal del hub y se
		// reintenta una vez ahí. El cambio queda guardado para los envíos siguientes y para el tracker.
		if ( 0 === $response->status && self::dns_failure( $response ) && Connection::use_hub_host_for_ingest() ) {
			$url = Connection::endpoint( 'ingest_server' );
			Logger::warning( 'El host de ingesta no existe en el DNS; se usa el dominio principal del hub: ' . $url );
			$response = Http::signed( 'POST', $url, $body, Connection::site_id(), Connection::secret(), true, 15 );
		}

		// Una página del hosting o de un cortafuegos también puede responder 200: solo cuenta si es la respuesta del hub.
		if ( in_array( $response->status, array( 200, 202 ), true ) && isset( $response->json['accepted'] ) ) {
			self::$address_pending = 'pending' === ( $response->json['address'] ?? '' );
			return array_merge( $out, self::handle_accepted( $rows, $response ), array( 'accepted' => true ) );
		}
		if ( 413 === $response->status ) {
			if ( 1 === count( $rows ) ) {
				Outbox::mark_dead( array( $rows[0]['id'] ), 'too_large' );
				$out['dead'] = 1;
				return $out;
			}
			set_transient( 'igr_batch_cap', max( 1, intdiv( count( $rows ), 2 ) ), HOUR_IN_SECONDS );
			Outbox::release( array_column( $rows, 'id' ) );
			$out['error'] = 'lote demasiado grande; se reduce';
			return $out;
		}
		if ( in_array( $response->status, array( 400, 422 ), true ) && '' !== $response->error_code() ) {
			return self::isolate( $url, $rows, $response, $out );
		}
		// La conexión: red, tiempo de espera, 5xx, 401, 403, 429 o algo en el camino. Los datos quedan como estaban.
		Outbox::release( array_column( $rows, 'id' ) );
		$out['error'] = $response->describe();
		$out['down']  = (int) $response->retry_after;
		if ( 'site_copy' === $response->error_code() ) {
			return $out; // Ya quedó marcada como copia de prueba (`Http::signed`).
		}
		if ( 'address_pending' === $response->error_code() ) {
			self::$address_pending = true;
		}
		if ( in_array( $response->status, array( 401, 403 ), true ) ) {
			Logger::error( 'El hub rechazó la firma o el sitio, o algo en el camino lo bloquea: ' . $response->describe() );
		} else {
			Logger::warning( 'Envío al hub fallido, se reintentará: ' . $response->describe(), array( 'events' => count( $rows ) ) );
		}
		return $out;
	}

	/**
	 * El hub no entendió el lote: se parte por la mitad hasta dar con el dato malo, que es el único que gasta un intento.
	 *
	 * @param string                                                                                     $url      Endpoint.
	 * @param list<array{id:int, event_id:string, event:string, payload:string, attempts:int}> $rows     Filas.
	 * @param HttpResponse                                                                         $response Respuesta.
	 * @param array{sent:int, dead:int, retried:int, error:?string, accepted:bool, down:?int}  $out      Resultado vacío.
	 * @return array{sent:int, dead:int, retried:int, error:?string, accepted:bool, down:?int}
	 */
	private static function isolate( string $url, array $rows, HttpResponse $response, array $out ): array {
		if ( 1 === count( $rows ) ) {
			Outbox::mark_retry( $rows, $response->describe() );
			Logger::warning( 'El hub no entendió un dato: ' . $response->describe(), array( 'event' => $rows[0]['event'] ) );
			$out['retried'] = 1;
			return $out;
		}
		$half = (int) ceil( count( $rows ) / 2 );
		foreach ( array( array_slice( $rows, 0, $half ), array_slice( $rows, $half ) ) as $i => $part ) {
			$result          = self::send_batch( $url, $part );
			$out['sent']    += $result['sent'];
			$out['dead']    += $result['dead'];
			$out['retried'] += $result['retried'];
			$out['accepted'] = $out['accepted'] || $result['accepted'];
			if ( null !== $result['error'] ) {
				if ( 0 === $i ) {
					Outbox::release( array_column( array_slice( $rows, $half ), 'id' ) );
				}
				$out['error'] = $result['error'];
				$out['down']  = $result['down'];
				break;
			}
		}
		return $out;
	}

	/**
	 * ¿El error es que el nombre del host no existe en el DNS? (cURL error 6.)
	 *
	 * @param HttpResponse $response Respuesta.
	 */
	private static function dns_failure( HttpResponse $response ): bool {
		$error = (string) $response->error;
		return str_contains( $error, 'cURL error 6' ) || str_contains( $error, 'Could not resolve host' );
	}

	/**
	 * Procesa un 202: los rechazados pasan a `dead` con su motivo y el resto a `sent`.
	 *
	 * @param list<array{id:int, event_id:string, event:string, payload:string, attempts:int}> $rows     Filas.
	 * @param HttpResponse                                                                         $response Respuesta.
	 * @return array{sent:int, dead:int, retried:int, error:?string}
	 */
	private static function handle_accepted( array $rows, HttpResponse $response ): array {
		$rejected = array();
		if ( is_array( $response->json ) && is_array( $response->json['rejected'] ?? null ) ) {
			foreach ( $response->json['rejected'] as $item ) {
				if ( is_array( $item ) && isset( $item['event_id'] ) ) {
					$rejected[ (string) $item['event_id'] ] = (string) ( $item['reason'] ?? 'rejected' );
				}
			}
		}
		$sent = array();
		$kept = array();
		$dead = 0;
		foreach ( $rows as $row ) {
			if ( isset( $rejected[ $row['event_id'] ] ) ) {
				Outbox::mark_dead( array( $row['id'] ), 'rejected: ' . $rejected[ $row['event_id'] ] );
				++$dead;
				Logger::warning(
					'El hub rechazó un evento',
					array(
						'event'  => $row['event'],
						'reason' => $rejected[ $row['event_id'] ],
					)
				);
			} else {
				$sent[] = $row['id'];
				$kept[] = $row;
			}
		}
		Outbox::mark_sent( $sent );
		OrderChanges::delivered( $kept );
		return array(
			'sent'    => count( $sent ),
			'dead'    => $dead,
			'retried' => 0,
			'error'   => null,
		);
	}

	/**
	 * Arma el cuerpo sin decodificar los payloads (ya son JSON).
	 *
	 * @param list<array{payload:string}> $rows Filas.
	 */
	public static function body( array $rows ): string {
		return '{"sent_at":"' . Dates::now() . '","events":[' . implode( ',', array_column( $rows, 'payload' ) ) . ']}';
	}

	/**
	 * Tamaño de lote vigente (se reduce tras un 413).
	 */
	private static function batch_cap(): int {
		$cap = (int) get_transient( 'igr_batch_cap' );
		return $cap > 0 ? min( self::MAX_EVENTS, $cap ) : self::MAX_EVENTS;
	}

	/**
	 * Último resultado para el panel y cuándo se vuelve a intentar si falló la conexión.
	 *
	 * @param array<string, mixed>                                               $status Estado antes de este envío.
	 * @param array{batches:int, sent:int, dead:int, retried:int, error:?string} $stats  Resultado.
	 * @param int|null                                                           $down   Falló la conexión: segundos que pidió
	 *                                                                                   esperar el hub (0 si no dijo).
	 */
	private static function save_status( array $status, array $stats, ?int $down ): void {
		$status['last_attempt_at'] = time();
		if ( $stats['batches'] > 0 ) {
			$status['last_batch'] = $stats;
			$status['wait_until'] = 0;
		}
		if ( null === $stats['error'] && $stats['sent'] > 0 ) {
			$status['last_success_at'] = time();
		}
		if ( null !== $down ) {
			$fails                   = (int) ( $status['fails'] ?? 0 ) + 1;
			$pause                   = max( self::PAUSES[ min( $fails, count( self::PAUSES ) ) - 1 ], $down );
			$status['fails']         = $fails;
			$status['failing_since'] = (int) ( $status['failing_since'] ?? 0 ) > 0 ? $status['failing_since'] : time();
			$status['wait_until']    = time() + min( self::MAX_PAUSE, $pause );
		}
		if ( $stats['batches'] > 0 || empty( $status['fails'] ) ) {
			$status['last_error'] = $stats['error'];
		}
		update_option( self::STATUS_OPTION, $status, false );
	}

	/**
	 * Bloqueo con nombre de MySQL para que no corran dos envíos a la vez.
	 */
	private static function lock(): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Libera el bloqueo.
	 */
	private static function unlock(): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Nombre del bloqueo (uno por instalación).
	 */
	private static function lock_name(): string {
		global $wpdb;
		return 'igr_flush_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 16 );
	}
}
