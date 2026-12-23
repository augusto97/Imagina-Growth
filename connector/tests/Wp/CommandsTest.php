<?php
/**
 * Comandos firmados del hub (docs/api-connector.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\RateLimit;
use ImaginaGrowth\Connector\Support\SecretBox;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Firma ±300 s, nonce de 10 minutos e idempotencia por request_id.
 */
final class CommandsTest extends WpTestCase {

	/**
	 * Llama al endpoint como lo haría el hub.
	 *
	 * @param array<string, mixed> $payload Cuerpo.
	 * @param string|null          $secret  Secreto para firmar.
	 * @param int|null             $time    Hora de la firma.
	 */
	private function call( array $payload, ?string $secret = null, ?int $time = null ): \WP_REST_Response {
		$body    = (string) wp_json_encode( $payload );
		$request = new \WP_REST_Request( 'POST', '/' . CommandsController::NAMESPACE_V1 . '/commands' );
		$request->set_body( $body );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-igr-signature', Hmac::header( $secret ?? self::SECRET, $body, $time ) );
		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Cuerpo de un comando.
	 *
	 * @param string               $command Comando.
	 * @param array<string, mixed> $args    Argumentos.
	 * @return array<string, mixed>
	 */
	private function cmd( string $command, array $args = array() ): array {
		return array(
			'command'    => $command,
			'args'       => (object) $args,
			'request_id' => '01JD' . wp_generate_password( 22, false ),
			'nonce'      => bin2hex( random_bytes( 16 ) ),
			'issued_at'  => gmdate( 'c' ),
		);
	}

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
	}

	public function test_volver_a_enviar_lo_que_fallo_desde_el_panel(): void {
		$this->connect();
		global $wpdb;
		$f = new EventFactory( self::SITE_ID, 'wordpress' );
		foreach ( array( 'rejected: schema', 'HTTP 503' ) as $reason ) {
			Outbox::insert( $f->make( 'form.submitted', array( 'form_id' => '7' ) ) );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Outbox::table() . " SET status = 'dead', attempts = 10, last_error = %s WHERE status = 'pending'", $reason ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		}
		update_option( Flusher::STATUS_OPTION, array( 'wait_until' => time() + 900 ), false );

		$res = $this->call( $this->cmd( 'outbox.retry' ) );
		$this->assertSame( 200, $res->get_status() );
		$this->assertSame(
			array(
				'retried' => 2,
				'pending' => 2,
				'dead'    => 0,
			),
			(array) $res->get_data()['data'],
			'los dos: lo pidió una persona'
		);
		$this->assertTrue( as_has_scheduled_action( Scheduler::FLUSH_NOW, array(), Scheduler::GROUP ), 'sale enseguida' );
		$this->assertSame( 0, Flusher::next_try(), 'sin esperar la pausa' );
		$this->assertSame( array(), $this->http, 'la respuesta no espera el envío' );
		Scheduler::unschedule_all();
		delete_option( Flusher::STATUS_OPTION );
	}

	public function test_diagnostico_con_firma_valida(): void {
		$this->connect();
		$res = $this->call( $this->cmd( 'site.diagnostics' ) );
		$this->assertSame( 200, $res->get_status() );
		$data = $res->get_data();
		$this->assertTrue( $data['ok'] );
		$this->assertArrayHasKey( 'outbox', (array) $data['data'] );
	}

	public function test_rechaza_firma_mala_vencida_y_sin_conexion(): void {
		$this->assertSame( 403, $this->call( $this->cmd( 'site.diagnostics' ) )->get_status() );
		$this->connect();
		$this->assertSame( 401, $this->call( $this->cmd( 'site.diagnostics' ), 'sk_otro' )->get_status() );
		$this->assertSame( 401, $this->call( $this->cmd( 'site.diagnostics' ), null, time() - 301 )->get_status() );
	}

	public function test_nonce_repetido_e_idempotencia(): void {
		$this->connect();
		$cmd   = $this->cmd( 'catalog.resync' );
		$first = $this->call( $cmd );
		$this->assertSame( 200, $first->get_status() );
		// Mismo request_id: misma respuesta, sin ejecutar de nuevo.
		$again = $this->call( $cmd );
		$this->assertSame( $first->get_data(), $again->get_data() );
		// Mismo nonce con otro request_id: repetición.
		$replay               = $cmd;
		$replay['request_id'] = 'otro-' . $cmd['request_id'];
		$this->assertSame( 409, $this->call( $replay )->get_status() );
	}

	public function test_el_bloqueo_es_atomico_aunque_otro_proceso_lo_tome_a_la_vez(): void {
		global $wpdb;
		$name = 'igr_lk_' . substr( hash( 'sha256', 'prueba|carrera' ), 0, 32 );
		// Este proceso ya miró y no lo encontró (queda en la caché de opciones que no existen)…
		$this->assertFalse( get_option( $name ) );
		// …y otro proceso lo toma justo antes de que este lo escriba (G10).
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => (string) ( time() + 300 ),
				'autoload'     => 'no',
			)
		);
		$this->assertFalse( RateLimit::lock( 'prueba|carrera', 60 ) );

		// Uno vencido (un proceso que se cayó) lo toma uno solo.
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 1 ) ), array( 'option_name' => $name ) );
		$this->assertTrue( RateLimit::lock( 'prueba|carrera', 60 ) );
		$this->assertFalse( RateLimit::lock( 'prueba|carrera', 60 ) );
		RateLimit::unlock( 'prueba|carrera' );
		$this->assertTrue( RateLimit::lock( 'prueba|carrera', 60 ) );
	}

	public function test_dos_copias_del_mismo_comando_a_la_vez_se_ejecutan_una_sola_vez(): void {
		$this->connect();
		$order = wc_create_order();
		$order->save();
		$notes = count( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		$cmd   = $this->cmd(
			'order.add_note',
			array(
				'order_id' => (string) $order->get_id(),
				'note'     => 'Nota de prueba',
			)
		);
		// Mientras el primero corre llega otra copia con el mismo request_id (y otro nonce, o el mismo).
		$inner = array();
		$hook  = function () use ( $cmd, &$inner ): void {
			if ( array() !== $inner ) {
				return;
			}
			$inner[]        = 'corriendo';
			$copy           = $cmd;
			$copy['nonce']  = bin2hex( random_bytes( 16 ) );
			$inner['otro']  = $this->call( $copy );
			$inner['mismo'] = $this->call( $cmd );
		};
		add_action( 'woocommerce_order_note_added', $hook );
		$first = $this->call( $cmd );
		remove_action( 'woocommerce_order_note_added', $hook );

		$this->assertSame( 200, $first->get_status() );
		$this->assertSame( 409, $inner['otro']->get_status() );
		$this->assertSame( 'in_progress', $inner['otro']->get_data()['error']['code'] );
		$this->assertSame( 409, $inner['mismo']->get_status() );
		$this->assertSame( 'replay', $inner['mismo']->get_data()['error']['code'] );
		$this->assertCount( $notes + 1, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
		// Ya terminado, otra copia devuelve la respuesta guardada sin ejecutar otra vez.
		$copy          = $cmd;
		$copy['nonce'] = bin2hex( random_bytes( 16 ) );
		$this->assertSame( $first->get_data(), $this->call( $copy )->get_data() );
		$this->assertCount( $notes + 1, wc_get_order_notes( array( 'order_id' => $order->get_id() ) ) );
	}

	public function test_comando_desconocido_y_argumentos_invalidos(): void {
		$this->connect();
		$this->assertSame( 404, $this->call( $this->cmd( 'coupon.inventado' ) )->get_status() );
		$this->assertSame( 422, $this->call( $this->cmd( 'backfill.start', array( 'from' => 'ayer' ) ) )->get_status() );
		$this->assertSame( 422, $this->call( $this->cmd( 'secret.rotate', array( 'secret' => 'corto' ) ) )->get_status() );
	}

	public function test_rotacion_del_secreto_acepta_ambos_24_horas(): void {
		$this->connect();
		$new = 'sk_' . str_repeat( 'N', 43 );
		$res = $this->call( $this->cmd( 'secret.rotate', array( 'secret' => $new ) ) );
		$this->assertSame( 200, $res->get_status() );
		Connection::flush_cache();
		$this->assertSame( $new, Connection::secret() );
		$this->assertContains( self::SECRET, Connection::valid_secrets() );
		$this->assertSame( 200, $this->call( $this->cmd( 'site.diagnostics' ), $new )->get_status() );
		$this->assertSame( 200, $this->call( $this->cmd( 'site.diagnostics' ), self::SECRET )->get_status() );
	}

	public function test_dos_rotaciones_seguidas_no_sacan_al_secreto_bueno(): void {
		$this->connect();
		// Alguien con el secreto actual (filtrado) rota una vez: el del hub sigue valiendo 24 h…
		$attacker = 'sk_' . str_repeat( 'A', 43 );
		$this->assertSame( 200, $this->call( $this->cmd( 'secret.rotate', array( 'secret' => $attacker ) ) )->get_status() );
		// …y una segunda rotación, firmada con el nuevo o con el anterior, se rechaza.
		$second = $this->call( $this->cmd( 'secret.rotate', array( 'secret' => 'sk_' . str_repeat( 'B', 43 ) ) ), $attacker );
		$this->assertSame( 409, $second->get_status() );
		$this->assertSame( 'rotation_in_progress', $second->get_data()['error']['code'] );
		$this->assertSame( 409, $this->call( $this->cmd( 'secret.rotate', array( 'secret' => 'sk_' . str_repeat( 'C', 43 ) ) ) )->get_status() );
		Connection::flush_cache();
		$this->assertContains( self::SECRET, Connection::valid_secrets(), 'el secreto del hub sigue vigente' );
		$this->assertSame( $attacker, Connection::secret() );
	}

	public function test_el_hub_puede_repetir_la_misma_rotacion_si_no_supo_la_respuesta(): void {
		$this->connect();
		$new = 'sk_' . str_repeat( 'N', 43 );
		$this->assertSame( 200, $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => SecretBox::seal( $new, self::SECRET ) ) ) )->get_status() );
		// La respuesta se perdió: el hub repite la misma, firmada con el secreto anterior.
		$again = $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => SecretBox::seal( $new, self::SECRET ) ) ) );
		$this->assertSame( 200, $again->get_status() );
		Connection::flush_cache();
		$this->assertSame( $new, Connection::secret() );
		$this->assertSame( array( $new, self::SECRET ), Connection::valid_secrets() );
	}

	public function test_el_secreto_nuevo_llega_cifrado_y_no_se_abre_con_otro_secreto(): void {
		$this->connect();
		$new = 'sk_' . str_repeat( 'Z', 43 );
		$box = SecretBox::seal( $new, self::SECRET );
		$this->assertStringNotContainsString( $new, $box );
		$this->assertSame( 422, $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => SecretBox::seal( $new, 'sk_otro' ) ) ) )->get_status(), 'cifrado con otro secreto' );
		$this->assertSame( 422, $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => 'no-es-una-caja' ) ) )->get_status() );
		$this->assertSame( 200, $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => $box ) ) )->get_status() );
		Connection::flush_cache();
		$this->assertSame( $new, Connection::secret() );
		$log = (string) wp_json_encode( Logger::recent(), JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'Se cambió la clave de conexión', $log, 'queda en Diagnóstico' );
		$this->assertStringNotContainsString( $new, $log );
		$this->assertStringNotContainsString( self::SECRET, $log );
	}

	public function test_pasadas_las_24_horas_se_puede_volver_a_rotar(): void {
		$this->connect();
		$first = 'sk_' . str_repeat( 'F', 43 );
		$this->assertSame( 200, $this->call( $this->cmd( 'secret.rotate', array( 'secret' => $first ) ) )->get_status() );
		$data                               = get_option( Connection::OPTION );
		$data['previous_secret_expires_at'] = time() - 1;
		update_option( Connection::OPTION, $data, false );
		Connection::flush_cache();
		$second = 'sk_' . str_repeat( 'S', 43 );
		$this->assertSame( 200, $this->call( $this->cmd( 'secret.rotate', array( 'secret_box' => SecretBox::seal( $second, $first ) ) ), $first )->get_status() );
		Connection::flush_cache();
		$this->assertSame( array( $second, $first ), Connection::valid_secrets() );
	}
}
