<?php
/**
 * 0.1.30 (hub 0.84.0): se respeta la respuesta de más avisos de cookies, y el que no se puede leer se dice.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Admin\AdminPage;
use ImaginaGrowth\Connector\Connection\Capabilities;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Consent\Banners;
use ImaginaGrowth\Connector\Consent\ConsentState;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;
use ImaginaGrowth\Connector\Tracking\PageData;
use ImaginaGrowth\Connector\Tracking\RequestContext;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * Auditoría de la 0.83.0: S4 y S20.
 */
final class ConsentBannersTest extends WpTestCase {

	/** Archivo principal de cada aviso. */
	private const PLUGINS = array(
		'cookieyes'         => 'cookie-law-info/cookie-law-info.php',
		'cookie_notice'     => 'cookie-notice/cookie-notice.php',
		'moove'             => 'gdpr-cookie-compliance/moove-gdpr.php',
		'borlabs'           => 'borlabs-cookie/borlabs-cookie.php',
		'iubenda'           => 'iubenda-cookie-law-solution/iubenda_cookie_solution.php',
		'wp_cookie_consent' => 'gdpr-cookie-consent/gdpr-cookie-consent.php',
	);

	public function tear_down(): void {
		remove_all_filters( 'pre_option_active_plugins' );
		remove_all_filters( 'igr_consent_cookies' );
		parent::tear_down();
	}

	/**
	 * Casos que también corre el navegador (`tracker/test/consent-banners.test.ts`).
	 *
	 * @return array{rows: array<string, list<string>>, cases: list<array<string, mixed>>}
	 */
	private static function fixture(): array {
		return (array) json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/consent-banners.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local de la prueba.
	}

	/**
	 * Activa plugins (sin instalarlos).
	 *
	 * @param string ...$files Archivos.
	 */
	private function active( string ...$files ): void {
		remove_all_filters( 'pre_option_active_plugins' );
		add_filter( 'pre_option_active_plugins', static fn(): array => $files );
	}

	/**
	 * Modo elegido en el panel.
	 *
	 * @param string $mode Modo.
	 */
	private function mode( string $mode ): void {
		update_option( RemoteConfig::OPTION, array( 'consent' => array( 'mode' => $mode ) ), false );
		TrackerConfig::rebuild();
	}

	public function test_el_servidor_lee_lo_mismo_que_el_navegador(): void {
		$fixture = self::fixture();
		foreach ( self::PLUGINS as $key => $file ) {
			$this->active( $file );
			$this->assertSame( array( $fixture['rows'][ $key ] ), Banners::rows(), $key );
			$this->assertSame( $fixture['rows'][ $key ][0], ConsentState::banner(), $key );
			$this->assertSame( 'strict', ConsentState::mode(), $key . ': con aviso, sin aceptar no hay identificador' );
			$this->assertSame( $key, Capabilities::detect()['cookie_banner'] );
		}
		foreach ( $fixture['cases'] as $case ) {
			$this->active( self::PLUGINS[ $case['banner'] ] );
			$state = ConsentState::from_request( $case['cookies'] );
			$name  = $case['banner'] . ' ' . wp_json_encode( $case['cookies'] );
			$this->assertSame( (bool) $case['analytics'], $state['analytics'], $name );
			$this->assertSame( (bool) $case['marketing'], $state['marketing'], $name );
			$this->assertSame( $fixture['rows'][ $case['banner'] ][0], $state['source'], $name );
		}
	}

	public function test_sin_ese_aviso_activo_su_cookie_no_cuenta(): void {
		$this->active();
		$this->assertSame( array(), Banners::rows() );
		$state = ConsentState::from_request( array( 'cookie_notice_accepted' => 'false' ) );
		$this->assertSame( 'none', $state['source'] );
	}

	public function test_el_navegador_recibe_solo_el_aviso_del_sitio(): void {
		$this->connect();
		$this->active( 'woocommerce/woocommerce.php', self::PLUGINS['moove'] );
		$cfg = PageData::config( (array) TrackerConfig::get() );
		$this->assertSame( 'strict', $cfg['consentMode'] );
		$this->assertSame(
			array(
				'analytics' => false,
				'marketing' => false,
				'source'    => 'moove',
			),
			$cfg['consent']
		);
		$this->assertSame( array( self::fixture()['rows']['moove'] ), $cfg['consentCookies'] );
		$this->assertArrayNotHasKey( 'banner', $cfg, 'no se muestra otro aviso encima' );

		$this->active( 'woocommerce/woocommerce.php' );
		$this->assertArrayNotHasKey( 'consentCookies', PageData::config( (array) TrackerConfig::get() ), 'sin peso de más en la página' );
	}

	public function test_quien_dijo_que_no_no_deja_rastro_en_su_pedido(): void {
		$this->active( self::PLUGINS['cookie_notice'] );
		$cookies = array(
			'_igr_aid'               => 'c3b0f4a2-1111-4b2b-9d3e-aaaaaaaaaaaa',
			'_fbp'                   => 'fb.1.1700000000.123456',
			'cookie_notice_accepted' => 'false',
		);
		$context = RequestContext::capture( $cookies );
		$this->assertFalse( $context['context']['consent']['analytics'] );
		$this->assertArrayNotHasKey( 'ad_cookies', $context['context'] );
	}

	public function test_un_aviso_que_no_se_puede_leer_no_mide_a_nadie_y_lo_dice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->connect();
		$this->active( 'real-cookie-banner/index.php' );
		$_GET['tab'] = 'data';
		foreach ( array( 'auto', 'informed', 'strict' ) as $mode ) {
			$this->mode( $mode );
			$this->assertSame( 'real-cookie-banner', ConsentState::banner() );
			$this->assertSame( 'strict', ConsentState::mode(), $mode . ': no se sabe quién dijo que no' );
			$this->assertFalse( ConsentState::from_request( array( 'real_cookie_banner-v:3' => '1:2:{}' ) )['analytics'] );
			ob_start();
			AdminPage::render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'Real Cookie Banner', $html );
			$this->assertStringContainsString( 'WP Consent API', $html );
			$this->assertStringContainsString( 'no se mide a nadie', $html );
		}
		$this->assertSame( 'real_cookie_banner', Capabilities::detect()['cookie_banner'] );
		$this->assertSame( array(), Banners::rows() );
		unset( $_GET['tab'] );
	}

	public function test_la_pestana_datos_nombra_el_aviso_como_lo_conoce_el_dueno(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->connect();
		$this->active( self::PLUGINS['cookie_notice'] );
		$_GET['tab'] = 'data';
		ob_start();
		AdminPage::render();
		$html = (string) ob_get_clean();
		unset( $_GET['tab'] );
		$this->assertStringContainsString( 'Se respeta la decisión del visitante en Cookie Notice.', $html );
		$this->assertStringNotContainsString( 'no se mide a nadie', $html );
	}

	public function test_se_puede_ensenar_otro_aviso(): void {
		$this->active();
		$row = array( 'mi-aviso', 'mi_aviso=', 'mi_aviso=[^;]*a', 'mi_aviso=[^;]*m' );
		add_filter( 'igr_consent_cookies', static fn( array $rows ): array => array_merge( $rows, array( $row, array( 'mal hecho' ), 'x' ) ) );
		$this->assertSame( array( $row ), Banners::rows(), 'lo que no sirve se descarta' );
		$this->assertSame( 'mi-aviso', ConsentState::banner() );
		$this->assertSame( 'strict', ConsentState::mode() );
		$this->assertTrue( ConsentState::from_request( array( 'mi_aviso' => 'a' ) )['analytics'] );
		$this->assertFalse( ConsentState::from_request( array( 'mi_aviso' => 'x' ) )['analytics'] );
	}

	public function test_un_patron_mal_escrito_no_rompe_la_pagina(): void {
		add_filter( 'igr_consent_cookies', static fn(): array => array( array( 'roto', 'x=(', 'x=(', 'x=(' ) ) );
		$this->assertFalse( ConsentState::from_request( array( 'x' => '1' ) )['analytics'] );
	}

	public function test_el_pais_de_la_tienda_viaja_al_navegador(): void {
		$this->connect();
		update_option( 'woocommerce_default_country', 'MX:JAL' );
		$this->assertSame( 'MX', PageData::config( (array) TrackerConfig::get() )['country'] );
		update_option( 'woocommerce_default_country', 'CO:CO-CAL' );
	}

	public function test_el_aviso_propio_sigue_igual(): void {
		$this->connect();
		$this->active();
		Settings::save( array( 'banner' => true ) );
		TrackerConfig::rebuild();
		$this->assertSame( 'igr-banner', ConsentState::banner() );
		$this->assertTrue( ConsentState::from_request( array( '_igr_consent' => 'a1m1' ) )['marketing'] );
		Settings::save( array( 'banner' => false ) );
	}
}
