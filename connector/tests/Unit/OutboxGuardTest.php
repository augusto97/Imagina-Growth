<?php
/**
 * 0.67.0 (auditoría G1): IP del visitante, filtro de bots y carriles del outbox, sin WordPress.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Collectors\VisitorGuard;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Support\ClientIp;
use PHPUnit\Framework\TestCase;

/**
 * Funciones puras del límite por visitante y de la prioridad de los pedidos.
 */
final class OutboxGuardTest extends TestCase {

	public function test_la_ip_solo_cree_en_las_cabeceras_de_un_proxy_conocido(): void {
		$this->assertSame( '181.49.10.20', ClientIp::ip( array( 'REMOTE_ADDR' => '181.49.10.20' ) ) );
		$this->assertSame(
			'181.49.10.20',
			ClientIp::ip(
				array(
					'REMOTE_ADDR'           => '181.49.10.20',
					'HTTP_CF_CONNECTING_IP' => '1.2.3.4',
					'HTTP_X_FORWARDED_FOR'  => '5.6.7.8',
				)
			),
			'un visitante que inventa las cabeceras no cambia su IP'
		);
		$this->assertSame(
			'181.49.10.20',
			ClientIp::ip(
				array(
					'REMOTE_ADDR'           => '162.158.1.1',
					'HTTP_CF_CONNECTING_IP' => '181.49.10.20',
				)
			),
			'detrás de Cloudflare cuenta la IP del visitante'
		);
		$this->assertSame(
			'181.49.10.20',
			ClientIp::ip(
				array(
					'REMOTE_ADDR'          => '10.0.0.5',
					'HTTP_X_FORWARDED_FOR' => '9.9.9.9, 181.49.10.20, 10.0.0.2',
				)
			),
			'detrás del proxy del hosting cuenta la primera IP pública desde la derecha'
		);
		$this->assertSame(
			'181.49.10.20',
			ClientIp::ip(
				array(
					'REMOTE_ADDR'           => '127.0.0.1',
					'HTTP_X_FORWARDED_FOR'  => '181.49.10.20, 172.70.2.3',
					'HTTP_CF_CONNECTING_IP' => '181.49.10.20',
				)
			),
			'Cloudflare y luego el proxy del hosting'
		);
		$this->assertSame( '', ClientIp::ip( array( 'REMOTE_ADDR' => 'no-es-ip' ) ) );
	}

	public function test_la_red_de_una_ipv6_es_su_64_y_la_clave_no_lleva_la_ip(): void {
		$this->assertSame( '2800:e2:5c00:1a2::/64', ClientIp::network( '2800:e2:5c00:1a2:abcd:1:2:3' ) );
		$this->assertSame( ClientIp::key( '2800:e2:5c00:1a2::1' ), ClientIp::key( '2800:e2:5c00:1a2:ffff::9' ) );
		$this->assertNotSame( ClientIp::key( '181.49.10.20' ), ClientIp::key( '181.49.10.21' ) );
		$this->assertSame( '181.49.10.20', ClientIp::network( '::ffff:181.49.10.20' ) );
		$this->assertStringNotContainsString( '181', ClientIp::key( '181.49.10.20' ) );
		$this->assertSame( 24, strlen( ClientIp::key( '181.49.10.20' ) ) );
	}

	public function test_filtro_barato_de_bots_sin_tocar_a_las_personas(): void {
		foreach ( array( '', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 (compatible; bingbot/2.0)', 'AhrefsBot/7.0', 'python-requests/2.32.3', 'curl/8.5.0', 'Wget/1.21', 'Go-http-client/1.1', 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/131.0 Safari/537.36', 'facebookexternalhit/1.1', 'WhatsApp/2.23.20.0', 'Scrapy/2.11' ) as $ua ) {
			$this->assertTrue( VisitorGuard::is_bot( $ua ), $ua );
		}
		foreach ( array( 'Mozilla/5.0 (Linux; Android 14; SM-A146M) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36', 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1', 'Mozilla/5.0 (Linux; Android 13; CUBOT X70) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36', 'Mozilla/5.0 (Linux; Android 12; CUBOT_NOTE_20) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36', 'Mozilla/5.0 (Linux; Android 14; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0 Mobile Safari/537.36 Instagram 357.0' ) as $ua ) {
			$this->assertFalse( VisitorGuard::is_bot( $ua ), $ua );
		}
	}

	public function test_carriles_y_grupo_del_outbox(): void {
		$live   = array( 'source' => array( 'type' => 'server' ) );
		$import = array( 'source' => array( 'type' => 'import' ) );
		$this->assertSame( Outbox::LANE_PRIORITY, Outbox::lane( $live + array( 'event' => 'order.paid' ) ) );
		$this->assertSame( Outbox::LANE_PRIORITY, Outbox::lane( $live + array( 'event' => 'form.submitted' ) ) );
		$this->assertSame( Outbox::LANE_PRIORITY, Outbox::lane( $live + array( 'event' => 'subscription.renewed' ) ) );
		$this->assertSame( Outbox::LANE_NORMAL, Outbox::lane( $import + array( 'event' => 'order.created' ) ), 'la importación nunca se adelanta' );
		$this->assertSame( Outbox::LANE_NORMAL, Outbox::lane( $live + array( 'event' => 'catalog.product_upserted' ) ) );
		$this->assertSame( Outbox::LANE_BROWSER, Outbox::lane( $live + array( 'event' => 'cart.updated' ) ) );
		$this->assertSame( Outbox::LANE_BROWSER, Outbox::lane( $live + array( 'event' => 'checkout.contact_captured' ) ) );
		$this->assertSame( Outbox::LANE_BROWSER, Outbox::lane( $live + array( 'event' => 'coupon.applied' ) ) );

		$token = str_repeat( 'ab', 16 );
		$this->assertSame( $token, Outbox::group( array( 'properties' => array( 'cart_token' => $token ) ) ) );
		$this->assertSame( $token, Outbox::group( array( 'properties' => array( 'order' => array( 'cart_token' => $token ) ) ) ) );
		$this->assertNull( Outbox::group( array( 'properties' => new \stdClass() ) ) );
		$this->assertNull( Outbox::group( array( 'properties' => array( 'cart_token' => "x' OR 1=1" ) ) ) );
	}
}
