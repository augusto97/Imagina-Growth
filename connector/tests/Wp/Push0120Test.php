<?php
/**
 * Plugin 0.1.20 (hub 0.57.0): avisos del navegador a compradores.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Onsite\BrowserPush;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\PageData;
use ImaginaGrowth\Connector\Tracking\PushWorker;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * El service worker en `/?igr_sw=1`, el interruptor `ps`, `igr-push.js` y `pushSw` en `igrConfig`.
 */
final class Push0120Test extends WpTestCase {

	/** Llave pública VAPID de ejemplo (la de la documentación de web-push). */
	private const VAPID = 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U';

	public function set_up(): void {
		parent::set_up();
		$this->connect();
	}

	public function tear_down(): void {
		unset( $_GET[ PushWorker::QUERY ], $_GET['tab'], $_COOKIE['_igr_aid'] );
		delete_option( Settings::OPTION );
		delete_option( RemoteConfig::OPTION );
		RemoteConfig::reset();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * `/v1/s/config` con los módulos de `onsite` y, si se pide, `push` en la raíz.
	 *
	 * @param array<string, bool>       $onsite Módulos.
	 * @param array<string, mixed>|null $push   `{public_key, sw_version}`.
	 */
	private function hub( array $onsite, ?array $push = null ): void {
		update_option(
			RemoteConfig::OPTION,
			array(
				'onsite' => $onsite,
				'push'   => $push,
			),
			false
		);
		RemoteConfig::reset();
		TrackerConfig::rebuild();
	}

	public function test_el_service_worker_lleva_las_cabeceras_y_la_linea_de_configuracion(): void {
		$res = PushWorker::response();
		$this->assertNotNull( $res );
		$this->assertSame( 'application/javascript; charset=utf-8', $res['headers']['Content-Type'] );
		$this->assertSame( 'public, max-age=3600', $res['headers']['Cache-Control'] );
		$this->assertSame( 'nosniff', $res['headers']['X-Content-Type-Options'] );

		[ $line, $script ] = explode( "\n", $res['body'], 2 );
		$this->assertSame( 'self.IGR={h:"http://hub.test",k:"pk_' . str_repeat( 'a', 32 ) . '"};', $line, 'la base es el origen de la ingesta del navegador, sin /v1/b' );
		$this->assertSame( (string) file_get_contents( IGR_PLUGIN_DIR . '/assets/igr-push-sw.js' ), $script ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$this->assertStringContainsString( 'pushsubscriptionchange', $script );
		$this->assertStringNotContainsString( '"fetch"', $script, 'no escucha fetch: nunca controla las páginas' );
	}

	public function test_el_mismo_cuerpo_para_todos_y_aunque_el_push_este_apagado(): void {
		$anon = PushWorker::response();

		$_COOKIE['_igr_aid'] = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'customer' ) ) );
		$this->hub( array( 'push' => true ), array( 'public_key' => self::VAPID ) );
		$this->assertSame( $anon, PushWorker::response(), 'ni la sesión, ni la cookie, ni el módulo cambian el archivo' );

		Settings::save( array( 'push' => false ) );
		$this->assertSame( $anon, PushWorker::response(), 'los navegadores ya suscritos siguen recibiendo su service worker' );
	}

	public function test_recien_conectado_sin_la_copia_del_tracker_usa_los_datos_de_la_conexion(): void {
		Connection::update_state( array( 'trk' => null ) );
		$this->assertNull( TrackerConfig::get() );
		$res = PushWorker::response();
		$this->assertNotNull( $res );
		$this->assertStringStartsWith( 'self.IGR={h:"http://hub.test",k:"pk_', $res['body'] );
	}

	public function test_sin_conexion_la_peticion_sigue_como_una_pagina_normal(): void {
		Connection::forget();
		$this->assertNull( PushWorker::response() );
		$_GET[ PushWorker::QUERY ] = '1';
		PushWorker::maybe_serve(); // Sin conexión no responde ni termina la petición: la prueba sigue.
		$this->assertSame( 'self.IGR={h:"https://in.growth.imagina.cloud",k:"pk_x\u003C/script\u003E"};', PushWorker::config_line( 'https://in.growth.imagina.cloud', 'pk_x</script>' ) );
	}

	public function test_se_atiende_temprano_en_init(): void {
		PushWorker::register();
		$this->assertSame( 0, has_action( 'init', array( PushWorker::class, 'maybe_serve' ) ) );
		unset( $_GET[ PushWorker::QUERY ] );
		PushWorker::maybe_serve(); // Sin `?igr_sw` no hace nada.
		$this->assertTrue( true );
	}

	public function test_ps_depende_del_hub_y_del_interruptor_local(): void {
		$this->assertTrue( Settings::DEFAULTS['push'], 'encendido de fábrica' );
		$this->hub( array() );
		$this->assertFalse( TrackerConfig::on( 'ps' ), 'un hub anterior no manda onsite.push' );

		$this->hub( array( 'push' => true ), array( 'public_key' => self::VAPID ) );
		$this->assertTrue( TrackerConfig::on( 'ps' ) );
		$this->assertTrue( TrackerConfig::get()['ons']['ps'] );

		Settings::save( array( 'push' => false ) );
		$this->assertFalse( TrackerConfig::on( 'ps' ), '«Avisos del navegador» apagado en «En el sitio»' );
		$this->assertFalse( Settings::all()['push'] );
	}

	public function test_igr_push_solo_con_ps_y_junto_al_tracker(): void {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->hub( array( 'push' => true ) );
		BrowserPush::enqueue();
		$this->assertFalse( wp_script_is( BrowserPush::HANDLE, 'enqueued' ), 'sin el tracker (rol excluido o apagado) no va' );

		wp_register_script( 'igr-tracker', 'https://tienda.test/tracker.min.js', array(), '1', true );
		$this->hub( array() );
		BrowserPush::enqueue();
		$this->assertFalse( wp_script_is( BrowserPush::HANDLE, 'enqueued' ) );

		$this->hub( array( 'push' => true ) );
		BrowserPush::enqueue();
		$this->assertTrue( wp_script_is( BrowserPush::HANDLE, 'enqueued' ) );
		$script = wp_scripts()->registered[ BrowserPush::HANDLE ];
		$this->assertStringEndsWith( 'assets/igr-push.js', $script->src );
		$this->assertSame( array( 'igr-tracker' ), $script->deps );
		$this->assertSame( IGR_VERSION, $script->ver );
		$this->assertSame( 'defer', wp_scripts()->get_data( BrowserPush::HANDLE, 'strategy' ) );

		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_register_script( 'igr-tracker', 'https://tienda.test/tracker.min.js', array(), '1', true );
		Settings::save( array( 'push' => false ) );
		BrowserPush::enqueue();
		$this->assertFalse( wp_script_is( BrowserPush::HANDLE, 'enqueued' ) );
	}

	public function test_igrconfig_dice_donde_esta_el_service_worker_solo_con_ps(): void {
		$this->hub( array() );
		$this->assertArrayNotHasKey( 'pushSw', PageData::config( (array) TrackerConfig::get() ) );

		$this->hub( array( 'push' => true ) );
		$cfg = PageData::config( (array) TrackerConfig::get() );
		$this->assertSame( home_url( '/?igr_sw=1' ), $cfg['pushSw'] );
		$this->assertArrayHasKey( 'widgetsUrl', $cfg, 'igr-push.js pide widgets.json en el carrito' );
	}

	public function test_el_estado_en_el_admin_con_la_llave_del_hub(): void {
		$this->assertSame( '', BrowserPush::public_key() );
		$this->hub( array( 'push' => true ), array( 'public_key' => 'no es una llave' ) );
		$this->assertSame( '', BrowserPush::public_key() );
		$this->hub(
			array( 'push' => true ),
			array(
				'public_key' => self::VAPID,
				'sw_version' => '1',
			)
		);
		$this->assertSame( self::VAPID, BrowserPush::public_key() );
		$status = AdminPage::push_status( self::VAPID );
		$this->assertStringContainsString( substr( self::VAPID, -6 ), $status );
		$this->assertStringNotContainsString( self::VAPID, $status );
		$this->assertStringContainsString( 'todavía no mandó la llave', AdminPage::push_status( '' ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_GET['tab'] = 'onsite';
		ob_start();
		AdminPage::render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="igr_push" value="1" checked', $html );
		$this->assertStringContainsString( 'Avisos del navegador', $html );
		$this->assertStringContainsString( '…' . substr( self::VAPID, -6 ), $html );
	}
}
