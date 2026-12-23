<?php
/**
 * 0.1.30 (hub 0.84.0): una falla de la conexión no pierde ni atrasa nada, y la tabla no crece sin control.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Admin\Wording;
use ImaginaGrowth\Connector\Backfill\Runner;
use ImaginaGrowth\Connector\Connection\ConnectionManager;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Installer;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Pruebas sobre la tabla propia.

/**
 * Auditoría de la 0.83.0: S3, S10, S11, S21 y S34.
 */
final class Outbox0130Test extends WpTestCase {

	private const DAY = DAY_IN_SECONDS;

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		delete_option( Flusher::STATUS_OPTION );
	}

	public function tear_down(): void {
		delete_option( Flusher::STATUS_OPTION );
		delete_option( Runner::OPTION );
		Scheduler::unschedule_all();
		parent::tear_down();
	}

	/**
	 * Registra datos de prueba y devuelve sus `event_id`.
	 *
	 * @param int    $n     Cuántos.
	 * @param string $event Evento.
	 * @param int    $delay Segundos antes de poder salir.
	 * @return list<string>
	 */
	private function record( int $n, string $event = 'custom.prueba', int $delay = 0 ): array {
		$f   = new EventFactory( self::SITE_ID, 'woocommerce' );
		$ids = array();
		for ( $i = 0; $i < $n; $i++ ) {
			$e = $f->make( $event, array( 'i' => $i ) );
			$this->assertTrue( Outbox::insert( $e, $delay ) );
			$ids[] = (string) $e['event_id'];
		}
		return $ids;
	}

	/**
	 * Responde siempre lo mismo.
	 *
	 * @param int                   $status  Código (0: falla de red).
	 * @param string                $body    Cuerpo.
	 * @param array<string, string> $headers Cabeceras.
	 */
	private function answer( int $status, string $body = '', array $headers = array() ): void {
		$this->responder = static fn(): array => 0 === $status ? array( 'error' => 'cURL error 28: Operation timed out' ) : array(
			'status'  => $status,
			'body'    => $body,
			'headers' => $headers,
		);
	}

	/**
	 * El hub acepta todo.
	 */
	private function hub_is_back(): void {
		$this->responder = static fn(): array => array(
			'status' => 202,
			'body'   => '{"accepted":1,"rejected":[]}',
		);
	}

	/**
	 * Cambia filas a mano.
	 *
	 * @param string       $set  Columnas (`attempts = 9`).
	 * @param list<string> $ids  `event_id` (vacío: todas).
	 */
	private function alter( string $set, array $ids = array() ): void {
		global $wpdb;
		$where = array() === $ids ? '' : " WHERE event_id IN ('" . implode( "','", array_map( 'esc_sql', $ids ) ) . "')";
		$wpdb->query( 'UPDATE ' . Outbox::table() . ' SET ' . $set . $where );
	}

	/**
	 * Estado e intentos de una fila.
	 *
	 * @param string $event_id ID.
	 * @return array{status:string, attempts:string, last_error:?string}
	 */
	private function row( string $event_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT status, attempts, last_error, next_attempt_at FROM ' . Outbox::table() . ' WHERE event_id = %s', $event_id ), ARRAY_A );
	}

	/**
	 * Estado del envío.
	 *
	 * @return array<string, mixed>
	 */
	private function status(): array {
		return (array) get_option( Flusher::STATUS_OPTION, array() );
	}

	public function test_una_falla_de_la_conexion_no_gasta_intentos_ni_manda_lo_mismo_cada_minuto(): void {
		$ids   = $this->record( 3 );
		$waits = array();
		$this->answer( 503 );
		for ( $i = 0; $i < 12; $i++ ) {
			$this->http = array();
			$stats      = Flusher::run( 5 );
			$this->assertSame( 0, $stats['dead'] );
			$this->assertCount( 1, $this->http, 'una sola petición por vez' );
			$waits[] = (int) round( ( (int) $this->status()['wait_until'] - time() ) / MINUTE_IN_SECONDS );
			Flusher::run( 5 );
			$this->assertCount( 1, $this->http, 'mientras espera no toca la conexión' );
			update_option( Flusher::STATUS_OPTION, array_merge( $this->status(), array( 'wait_until' => time() - 1 ) ), false );
		}
		$this->assertSame( array( 1, 2, 5, 10, 15, 15, 15, 15, 15, 15, 15, 15 ), $waits );
		foreach ( $ids as $id ) {
			$this->assertSame( array( 'pending', '0' ), array( $this->row( $id )['status'], $this->row( $id )['attempts'] ), 'después de 12 fallas sigue completo' );
		}

		$this->hub_is_back();
		$this->assertSame( 3, Flusher::run( 5 )['sent'], 'cuando vuelve sale todo, sin esperar' );
		$this->assertEmpty( $this->status()['wait_until'] ?? 0 );
		$this->assertNull( $this->status()['last_error'] );
	}

	/**
	 * Lo que no dice nada del dato: red, firma, cortafuegos, límite, hub en mantenimiento o una página que no es del hub.
	 *
	 * @return array<string, array{0:int, 1:string}>
	 */
	public static function connection_failures(): array {
		return array(
			'red'                             => array( 0, '' ),
			'firma'                           => array( 401, '{"error":"signature"}' ),
			'sitio desconectado'              => array( 403, '{"error":"site_disconnected"}' ),
			'cortafuegos'                     => array( 403, '<html>Request blocked</html>' ),
			'un cortafuegos que responde 400' => array( 400, '<html>Bad Request</html>' ),
			'no existe'                       => array( 404, '' ),
			'tarda'                           => array( 408, '' ),
			'límite'                          => array( 429, '{"error":"rate_limited"}' ),
			'error del hub'                   => array( 500, '' ),
			'en cola'                         => array( 503, '{"error":"busy"}' ),
			'redirige'                        => array( 302, '' ),
			'una página del hosting con 200'  => array( 200, '<html>Verificando tu navegador</html>' ),
		);
	}

	/**
	 * Ninguna de esas respuestas gasta un intento ni da por enviado lo que no llegó.
	 *
	 * @dataProvider connection_failures
	 * @param int    $status Código.
	 * @param string $body   Cuerpo.
	 */
	public function test_ninguna_falla_ajena_al_dato_gasta_intentos( int $status, string $body ): void {
		[ $id ] = $this->record( 1 );
		$this->alter( 'attempts = 9' );
		$this->answer( $status, $body );
		$stats = Flusher::run( 5 );
		$this->assertNotNull( $stats['error'] );
		$this->assertSame( array( 'pending', '9' ), array( $this->row( $id )['status'], $this->row( $id )['attempts'] ) );
		$this->assertGreaterThan( time(), (int) $this->status()['wait_until'] );
	}

	public function test_respeta_el_tiempo_que_pide_el_hub_hasta_una_hora(): void {
		$this->record( 1 );
		$this->answer( 503, '{"error":"address_pending"}', array( 'retry-after' => '900' ) );
		Flusher::run( 5 );
		$this->assertEqualsWithDelta( time() + 900, (int) $this->status()['wait_until'], 5 );

		$this->answer( 503, '', array( 'retry-after' => '999999' ) );
		Flusher::run( 5, true );
		$this->assertEqualsWithDelta( time() + HOUR_IN_SECONDS, (int) $this->status()['wait_until'], 5, 'un valor absurdo no apaga el envío' );
	}

	public function test_un_dato_malo_no_arrastra_a_los_demas_del_lote(): void {
		$ids             = $this->record( 7 );
		$bad             = $ids[4];
		$this->responder = static function ( array $req ) use ( $bad ): array {
			$raw = (string) gzdecode( $req['body'] );
			return str_contains( $raw, $bad )
				? array(
					'status' => 400,
					'body'   => '{"error":"bad_request"}',
				)
				: array(
					'status' => 202,
					'body'   => '{"accepted":1,"rejected":[]}',
				);
		};
		$stats           = Flusher::run( 5 );
		$this->assertSame( 6, $stats['sent'] );
		$this->assertSame( 1, $stats['retried'] );
		$this->assertSame( array( 'pending', '1' ), array( $this->row( $bad )['status'], $this->row( $bad )['attempts'] ) );
		$this->assertEmpty( $this->status()['wait_until'] ?? 0, 'la conexión funciona: el resto sigue saliendo' );
	}

	public function test_al_volver_el_hub_se_rescata_lo_que_murio_por_la_conexion_y_no_lo_rechazado(): void {
		$dead = array(
			'HTTP 503'                   => true,
			'network: cURL error 28'     => true,
			'HTTP 403 site_disconnected' => true,
			'HTTP 401 signature'         => true,
			'HTTP 400'                   => true,
			'rejected: envelope'         => false,
			'too_large'                  => false,
			'HTTP 400 bad_request'       => false,
			'HTTP 413 too_many_events'   => false,
		);
		$rows = array();
		foreach ( array_keys( $dead ) as $reason ) {
			[ $id ]      = $this->record( 1, 'form.submitted' );
			$rows[ $id ] = $reason;
			$this->alter( "status = 'dead', attempts = 10, last_error = '" . esc_sql( $reason ) . "'", array( $id ) );
		}
		$this->record( 1 ); // Un latido cualquiera: es el primer envío que el hub acepta.
		$this->hub_is_back();
		Flusher::run( 5 );
		Flusher::run( 5 );
		foreach ( $rows as $id => $reason ) {
			$this->assertSame( $dead[ $reason ] ? 'sent' : 'dead', $this->row( $id )['status'], $reason );
		}
	}

	public function test_se_rescata_por_tandas(): void {
		$this->record( 5, 'form.submitted' );
		$this->alter( "status = 'dead', attempts = 10, last_error = 'HTTP 503'" );
		$this->assertSame( 2, Outbox::revive( 2 ) );
		$this->assertSame( 3, Outbox::stats()['dead'] );
		$this->assertSame( 3, Outbox::revive( 2000 ) );
		$this->assertSame( 0, Outbox::revive( 2000 ) );
	}

	public function test_lo_que_esperaba_doce_horas_sale_en_cuanto_el_hub_vuelve(): void {
		$waiting = $this->record( 2 );
		$this->alter( "attempts = 5, next_attempt_at = '" . gmdate( 'Y-m-d H:i:s', time() + 12 * HOUR_IN_SECONDS ) . "'" ); // Como lo dejaba la 0.1.29.
		$typing = $this->record( 1, 'checkout.contact_captured', 600 ); // La persona todavía escribe su correo en el pago.
		$this->record( 1 );
		$this->hub_is_back();
		$this->assertSame( 3, Flusher::run( 5 )['sent'] );
		foreach ( $waiting as $id ) {
			$this->assertSame( 'sent', $this->row( $id )['status'] );
		}
		$this->assertSame( 'pending', $this->row( $typing[0] )['status'], 'lo que espera a propósito no se adelanta' );
	}

	public function test_enviar_ahora_y_volver_a_conectar_no_esperan_la_pausa(): void {
		$this->record( 1 );
		$this->answer( 503 );
		Flusher::run( 5 );
		$this->assertGreaterThan( time(), (int) $this->status()['wait_until'] );
		$this->hub_is_back();
		$this->assertSame( 0, Flusher::run( 5 )['sent'], 'la tarea de cada minuto espera' );
		$this->assertSame( 1, Flusher::run( 5, true )['sent'], 'si lo pide una persona, no' );

		$this->record( 1 );
		$this->answer( 401, '{"error":"signature"}' );
		Flusher::run( 5 );
		ConnectionManager::after_connect();
		$this->hub_is_back();
		$this->assertGreaterThanOrEqual( 1, Flusher::run( 5 )['sent'], 'con las claves nuevas sale enseguida' );
	}

	public function test_la_pantalla_dice_que_paso_y_cuando_se_vuelve_a_intentar(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option(
			Flusher::STATUS_OPTION,
			array(
				'last_error'    => 'HTTP 403',
				'fails'         => 4,
				'failing_since' => time() - 3 * HOUR_IN_SECONDS,
				'wait_until'    => time() + 600,
			),
			false
		);
		ob_start();
		AdminPage::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'cortafuegos', $html, 'un 403 sin explicación no es del hub: algo en el camino lo bloquea' );
		$this->assertStringNotContainsString( 'Volver a conectar', $html, 'reconectar no lo arregla' );
		$this->assertStringContainsString( 'Se vuelve a intentar', $html );
		$this->assertStringContainsString( 'nada se pierde', $html );
		$this->assertTrue( Wording::needs_reconnect( 'HTTP 403 site_disconnected' ) );
		$this->assertTrue( Wording::needs_reconnect( 'HTTP 401 signature' ) );
	}

	public function test_volver_a_activar_el_plugin_repone_el_envio_y_la_importacion(): void {
		Scheduler::ensure_recurring();
		Runner::start( null, true );
		Installer::deactivate();
		$this->assertFalse( as_has_scheduled_action( Scheduler::FLUSH, array(), Scheduler::GROUP ) );
		$this->assertFalse( as_has_scheduled_action( Scheduler::BACKFILL, array(), Scheduler::GROUP ) );

		Installer::activate();
		foreach ( array( Scheduler::FLUSH, Scheduler::HEARTBEAT, Scheduler::PURGE, Scheduler::CONFIG, Scheduler::PENDING, Scheduler::RECONCILE ) as $hook ) {
			$this->assertTrue( as_has_scheduled_action( $hook, array(), Scheduler::GROUP ), $hook );
		}
		$this->assertTrue( as_has_scheduled_action( Scheduler::BACKFILL, array(), Scheduler::GROUP ), 'una importación a medias sigue donde iba' );
	}

	public function test_activar_sin_conexion_no_programa_nada(): void {
		ConnectionManager::disconnect();
		Installer::activate();
		$this->assertFalse( as_has_scheduled_action( Scheduler::FLUSH, array(), Scheduler::GROUP ) );
	}

	public function test_la_limpieza_borra_todo_lo_vencido_y_no_solo_diez_mil(): void {
		$this->many( 23000, 'sent', 9 );
		$this->many( 300, 'sent', 2 );
		$this->assertSame( 23000, Outbox::purge() );
		$this->assertSame( 300, Outbox::stats()['sent'] );

		// Con el tiempo contado hace al menos una tanda y sigue al otro día.
		$this->many( 12000, 'sent', 9 );
		$this->assertSame( 10000, Outbox::purge( 0 ) );
	}

	public function test_un_pedido_pendiente_espera_mes_y_medio_antes_de_borrarse(): void {
		$old = $this->record( 1, 'order.paid' );
		$ok  = $this->record( 1, 'order.paid' );
		$this->alter( "created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 46 * self::DAY ) . "'", $old );
		$this->alter( "created_at = '" . gmdate( 'Y-m-d H:i:s', time() - 44 * self::DAY ) . "'", $ok );
		$this->assertSame( 1, Outbox::purge() );
		$this->assertSame( array(), $this->row( $old[0] ) );
		$this->assertSame( 'pending', $this->row( $ok[0] )['status'] );
	}

	public function test_el_tope_no_reescribe_cada_minuto_una_opcion_que_carga_en_todas_las_paginas(): void {
		$writes = 0;
		$count  = static function () use ( &$writes ): void {
			++$writes;
		};
		add_action( 'update_option_' . Outbox::GUARD_OPTION, $count );
		$guard = static fn( int $minutes ): bool => update_option(
			Outbox::GUARD_OPTION,
			array(
				'checked' => time() - $minutes * MINUTE_IN_SECONDS,
				'pending' => 0,
				'since'   => null,
			),
			true
		);

		$guard( 20 );
		$writes = 0;
		$this->record( 1, 'cart.updated' );
		Outbox::refresh_guard();
		$this->assertSame( 0, $writes, 'no cambió nada que importe' );

		$guard( 31 );
		$writes = 0;
		Outbox::refresh_guard();
		$this->assertSame( 1, $writes, 'cada media hora deja constancia de que se revisó' );

		$guard( 1 );
		$writes = 0;
		add_filter( 'igr_outbox_max_pending', static fn(): int => 100 );
		$this->record( 120, 'cart.updated' );
		Outbox::refresh_guard();
		$this->assertSame( 1, $writes, 'la cola llena se marca en el momento' );
		$this->assertTrue( Outbox::overflowing() );
		remove_all_filters( 'igr_outbox_max_pending' );
		remove_action( 'update_option_' . Outbox::GUARD_OPTION, $count );
	}

	public function test_si_el_envio_no_corre_la_visita_cuenta_la_cola_como_mucho_cada_tres_cuartos_de_hora(): void {
		global $wpdb;
		foreach ( array(
			40 => 0,
			46 => 1,
		) as $minutes => $counts ) {
			update_option(
				Outbox::GUARD_OPTION,
				array(
					'checked' => time() - $minutes * MINUTE_IN_SECONDS,
					'pending' => 0,
					'since'   => null,
				),
				true
			);
			$before = $wpdb->num_queries;
			Outbox::overflowing();
			$this->assertSame( $counts > 0, $wpdb->num_queries > $before, $minutes . ' minutos' );
		}
	}

	/**
	 * Muchas filas de golpe.
	 *
	 * @param int    $n      Cuántas.
	 * @param string $status Estado.
	 * @param int    $days   Días de antigüedad.
	 */
	private function many( int $n, string $status, int $days ): void {
		global $wpdb;
		$when = gmdate( 'Y-m-d H:i:s', time() - $days * self::DAY );
		foreach ( array_chunk( range( 1, $n ), 5000 ) as $chunk ) {
			$values = array_map( static fn( int $i ): string => "(UUID(), 'custom.prueba', '{}', '{$status}', '{$when}', '{$when}', '{$when}')", $chunk );
			$wpdb->query( 'INSERT INTO ' . Outbox::table() . ' (event_id, event, payload, status, next_attempt_at, created_at, sent_at) VALUES ' . implode( ',', $values ) );
		}
	}
}
