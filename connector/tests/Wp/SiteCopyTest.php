<?php
/**
 * 0.1.30 (hub 0.84.0, docs/api-connector.md §4.3): una copia de prueba no toca los datos reales y cambiar de dirección se responde
 * una sola vez.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Admin\AddressNotice;
use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Collectors\SiteCollector;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Plugin;
use ImaginaGrowth\Connector\Scheduler;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Auditoría de la 0.83.0: S36 en el plugin.
 */
final class SiteCopyTest extends WpTestCase {

	private const ANSWER = 'http://hub.test/w/ws_01JD3QF0A1B2C3D4E5F6G7H8J9/sitios/st_01JD3QG7Y2V8K6N4M5P9R0S1T2';

	public function set_up(): void {
		parent::set_up();
		$this->connect();
		delete_option( Flusher::STATUS_OPTION );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		remove_all_filters( 'igr_environment' );
		remove_all_filters( 'pre_option_home' );
		delete_option( Flusher::STATUS_OPTION );
		Scheduler::unschedule_all();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * El hub responde la configuración con lo que sabe de la dirección y, en la ingesta, lo que se le pida.
	 *
	 * @param string|null $status Estado de la dirección (null: un hub que todavía no la conoce).
	 * @param int         $code   Código de la ingesta.
	 * @param string      $body   Cuerpo de la ingesta.
	 */
	private function hub( ?string $status, int $code = 202, string $body = '{"accepted":1,"rejected":[]}' ): void {
		$address         = null === $status ? array() : array(
			'address' => array(
				'status'     => $status,
				'url'        => 'https://tienda.co',
				'answer_url' => self::ANSWER,
			),
		);
		$this->responder = static fn( array $req ): array => str_contains( $req['url'], '/v1/s/config' )
			? array(
				'status' => 200,
				'body'   => (string) wp_json_encode( array( 'settings' => array() ) + $address ),
			)
			: array(
				'status' => $code,
				'body'   => $body,
			);
	}

	/**
	 * Registra un dato y lo envía.
	 *
	 * @return array{batches:int, sent:int, dead:int, retried:int, error:?string}
	 */
	private function send(): array {
		$factory = EventFactory::current();
		if ( null !== $factory ) {
			Recorder::record( $factory->make( 'custom.prueba', array( 'ok' => true ) ) );
		}
		return Flusher::run( 5, true );
	}

	/**
	 * Cambia la dirección del sitio.
	 *
	 * @param string $url Dirección.
	 */
	private function home( string $url ): void {
		remove_all_filters( 'pre_option_home' );
		add_filter( 'pre_option_home', static fn(): string => $url );
	}

	/**
	 * Lo que se ve en una pantalla del administrador.
	 *
	 * @param string $screen Pantalla.
	 */
	private function notice( string $screen = 'dashboard' ): string {
		set_current_screen( $screen );
		ob_start();
		AddressNotice::render();
		return (string) ob_get_clean();
	}

	/**
	 * La pestaña Estado.
	 */
	private function page(): string {
		ob_start();
		AdminPage::render();
		return (string) ob_get_clean();
	}

	public function test_el_hub_sabe_desde_que_direccion_y_en_que_entorno_corre(): void {
		$this->hub( 'ok' );
		foreach ( array(
			'staging'     => '; staging',
			'development' => '; development',
			'local'       => '; local',
			'production'  => '',
			'Raro; x'     => '',
		) as $environment => $tail ) {
			remove_all_filters( 'igr_environment' );
			add_filter( 'igr_environment', static fn(): string => $environment );
			$this->http = array();
			$this->send();
			$this->assertSame( 'ImaginaGrowthConnector/' . IGR_VERSION . '; ' . home_url() . $tail, $this->http[0]['headers']['User-Agent'], $environment );
		}
	}

	public function test_la_direccion_se_compara_sin_esquema_www_ni_barra(): void {
		foreach ( array( 'https://www.Tienda.co/', 'http://tienda.co', 'https://tienda.co' ) as $url ) {
			$this->home( $url );
			$this->assertSame( 'tienda.co', Connection::address() );
		}
		$this->home( 'https://tienda.co/copia/' );
		$this->assertSame( 'tienda.co/copia', Connection::address() );
	}

	public function test_una_copia_de_prueba_deja_de_registrar_y_de_enviar(): void {
		$this->home( 'https://staging.tienda.co' );
		$this->assertTrue( Plugin::collects() );
		$this->assertNotNull( TrackerConfig::get() );
		$this->hub( 'copy', 403, '{"error":"site_copy"}' );
		$this->send();

		$this->assertTrue( Connection::is_copy() );
		$this->assertTrue( Connection::is_connected(), 'las claves siguen: si la respuesta estaba mal, se corrige' );
		$this->assertSame( 0, Outbox::stats()['pending'], 'lo que alcanzó a registrar no espera para salir después' );
		$this->assertNull( EventFactory::current() );
		$this->assertFalse( Plugin::collects(), 'ni recolectores ni script del navegador' );
		$this->assertNull( TrackerConfig::get() );
		$this->assertTrue( as_has_scheduled_action( Scheduler::CONFIG, array(), Scheduler::GROUP ), 'para saber de qué sitio es copia' );
		$this->http = array();
		Flusher::run( 5, true );
		$this->assertSame( array(), $this->http, 'ni una petición más' );
	}

	public function test_un_cortafuegos_que_responde_403_no_convierte_el_sitio_en_copia(): void {
		foreach ( array( '<html>site_copy</html>', '{"error":"forbidden"}', '' ) as $body ) {
			$this->hub( 'ok', 403, $body );
			$this->send();
			$this->assertFalse( Connection::is_copy() );
		}
		$this->assertGreaterThan( 0, Outbox::stats()['pending'] );
	}

	public function test_la_marca_es_de_esa_direccion_y_no_viaja_con_la_base_de_datos(): void {
		$this->home( 'https://staging.tienda.co' );
		Connection::mark_copy();
		$this->assertTrue( Connection::is_copy() );
		$this->home( 'https://tienda.co' ); // La copia se publicó encima de la tienda.
		$this->assertFalse( Connection::is_copy() );
		$this->assertNotNull( EventFactory::current() );
		$this->hub( 'ok' );
		$this->assertSame( 1, $this->send()['sent'] );
	}

	public function test_si_responden_que_cambio_de_direccion_vuelve_a_funcionar(): void {
		$this->home( 'https://nueva.co' );
		$this->hub( 'copy', 403, '{"error":"site_copy"}' );
		$this->send();
		$this->assertTrue( Connection::is_copy() );

		// La orden `config.refresh`, el latido de cada hora o la lectura diaria.
		$this->hub( 'ok' );
		SiteCollector::heartbeat();
		$this->assertFalse( Connection::is_copy() );
		$this->assertSame( array(), $this->outbox( 'site.heartbeat' ), 'en esa vuelta solo pregunta' );
		$this->assertTrue( Plugin::collects() );
		$this->assertNotNull( TrackerConfig::get() );
		$this->assertTrue( as_has_scheduled_action( Scheduler::PENDING, array(), Scheduler::GROUP ), 'las tareas siguen programadas' );
		$this->assertSame( 1, $this->send()['sent'], 'y sale enseguida, sin esperar una pausa vieja' );
	}

	public function test_mientras_es_copia_el_latido_solo_pregunta(): void {
		$this->home( 'https://staging.tienda.co' );
		$this->hub( 'copy' );
		Connection::mark_copy();
		SiteCollector::heartbeat();
		$this->assertCount( 1, $this->http );
		$this->assertStringContainsString( '/v1/s/config', $this->http[0]['url'] );
		$this->assertTrue( Connection::is_copy() );
		$this->assertSame( array(), $this->outbox() );
	}

	public function test_un_hub_que_no_conoce_la_direccion_no_apaga_nada(): void {
		Connection::mark_copy();
		$this->hub( null );
		$this->assertTrue( RemoteConfig::refresh() );
		$this->assertFalse( Connection::is_copy() );
	}

	public function test_conectarla_como_otro_sitio_quita_la_marca(): void {
		Connection::mark_copy();
		$this->connect();
		$this->assertFalse( Connection::is_copy() );
		Connection::mark_copy();
		Connection::forget();
		$this->assertArrayNotHasKey( 'cp', Connection::state() );
	}

	public function test_mientras_no_hay_respuesta_los_datos_salen_y_se_busca_donde_responder(): void {
		$this->hub( 'pending', 202, '{"accepted":1,"rejected":[],"address":"pending"}' );
		$this->assertSame( 1, $this->send()['sent'] );
		$this->assertTrue( as_has_scheduled_action( Scheduler::CONFIG, array(), Scheduler::GROUP ) );
		RemoteConfig::refresh();
		$this->assertSame(
			array(
				'status'     => 'pending',
				'url'        => 'https://tienda.co',
				'answer_url' => self::ANSWER,
			),
			RemoteConfig::address()
		);
		$this->assertFalse( Connection::is_copy() );

		// Ya se sabe: no se vuelve a pedir en cada envío.
		Scheduler::unschedule_all();
		$this->send();
		$this->assertFalse( as_has_scheduled_action( Scheduler::CONFIG, array(), Scheduler::GROUP ) );
	}

	public function test_el_aviso_se_ve_donde_se_puede_responder(): void {
		$this->home( 'https://staging.tienda.co' );
		$this->assertSame( '', $this->notice() );
		$this->hub( 'pending' );
		RemoteConfig::refresh();
		foreach ( array( 'dashboard', 'plugins', 'toplevel_page_imagina-growth' ) as $screen ) {
			$html = $this->notice( $screen );
			$this->assertStringContainsString( '¿Cambiaste de dirección o es una copia de prueba?', $html );
			$this->assertStringContainsString( 'staging.tienda.co', $html );
			$this->assertStringContainsString( 'href="' . self::ANSWER . '"', $html );
		}
		$this->assertSame( '', $this->notice( 'edit-post' ), 'no estorba en el resto del administrador' );
		$this->assertStringContainsString( 'En espera de tu respuesta', $this->page() );
		$this->assertStringNotContainsString( 'llegan a Imagina Growth', $this->page() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( '', $this->notice() );
	}

	public function test_un_enlace_que_no_es_del_hub_no_se_muestra(): void {
		$this->responder = static fn(): array => array(
			'status' => 200,
			'body'   => '{"address":{"status":"pending","url":"https://tienda.co","answer_url":"https://otro-sitio.com/robo"}}',
		);
		RemoteConfig::refresh();
		$this->assertSame( '', RemoteConfig::address()['answer_url'] );
		$this->assertStringNotContainsString( 'otro-sitio.com', $this->notice() . $this->page() );
	}

	public function test_la_respuesta_guardada_no_vale_en_otra_direccion(): void {
		$this->home( 'https://staging.tienda.co' );
		$this->hub( 'pending' );
		RemoteConfig::refresh();
		$this->home( 'https://tienda.co' );
		$this->assertSame( 'ok', RemoteConfig::address()['status'] );
		$this->assertSame( '', $this->notice() );
	}

	public function test_la_pantalla_de_una_copia_lo_dice_y_deja_corregirlo(): void {
		$this->home( 'https://staging.tienda.co' );
		$this->hub( 'copy' );
		RemoteConfig::refresh();
		$html = $this->page();
		$this->assertStringContainsString( 'Esta es una copia de prueba de tienda.co', $html );
		$this->assertStringContainsString( 'no se registra ni se envía nada', $html );
		$this->assertStringContainsString( 'href="' . self::ANSWER . '"', $html );
		$this->assertStringContainsString( 'value="igr_address"', $html );
		$this->assertStringNotContainsString( 'Importar y enviar ahora', $html );
		$this->assertStringNotContainsString( 'Datos esperando para enviarse', $html );
		$this->assertSame( '', $this->notice(), 'ya respondieron: no se pregunta más' );
	}
}
