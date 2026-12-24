<?php
/**
 * 0.1.32 (hub 0.91.0): la ayuda y los casos en la tienda dependen del hub, y el botón del pedido viene apagado.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tracking\PageToken;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;
use PHPUnit\Framework\TestCase;

/**
 * Lo que decide qué se pinta y el formato exacto de la firma del pedido.
 */
final class Help0132Test extends TestCase {

	public function test_cada_cosa_se_ve_solo_si_el_hub_la_manda(): void {
		$flags = static fn( array $help, bool $local = true ): array => array_intersect_key(
			TrackerConfig::onsite( array_merge( Settings::DEFAULTS, array( 'order_help' => $local ) ), array(), $help ),
			array_flip( array( 'hp', 'cf', 'oh' ) )
		);
		$off   = array(
			'hp' => false,
			'cf' => false,
			'oh' => false,
		);
		$this->assertSame( $off, $flags( array() ), 'un hub anterior no manda help' );
		$this->assertSame( $off, $flags( array( 'page' => null, 'form' => null ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertSame( array_merge( $off, array( 'hp' => true ) ), $flags( array( 'page' => array( 'title' => 'Ayuda' ) ) ) );
		$form = array( 'form' => array( 'name' => 'PQR' ) );
		$this->assertSame( array( 'hp' => false, 'cf' => true, 'oh' => true ), $flags( $form ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
		$this->assertFalse( $flags( $form, false )['oh'], 'el botón espera a que lo enciendan en la tienda' );
		$this->assertFalse( Settings::DEFAULTS['order_help'] );
	}

	/**
	 * El mismo token que comprueba el hub en `hub/tests/Feature/Cases/OrderProofTest.php`: si uno de los dos cambia el formato, esta prueba o
	 * aquella lo dicen.
	 */
	public function test_el_formato_de_la_firma_es_el_que_lee_el_hub(): void {
		$payload = array(
			'typ'          => 'order_help',
			'site'         => 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2',
			'order_ref'    => '1234',
			'customer_ref' => 'wc:77',
			'exp'          => 1893456000,
		);
		$this->assertSame(
			'eyJ0eXAiOiJvcmRlcl9oZWxwIiwic2l0ZSI6InN0XzAxSkQzUUc3WTJWOEs2TjRNNVA5UjBTMVQyIiwib3JkZXJfcmVmIjoiMTIzNCIsImN1c3RvbWVyX3JlZiI6IndjOjc3IiwiZXhwIjoxODkzNDU2MDAwfQ.b4d59dde472b01fcfb95256de82d1474765b16a304f66513d0c8de2594bd065e',
			PageToken::sign( $payload, 'sk_TestSecretTestSecretTestSecretTestSecret12' )
		);
		$token = PageToken::order_help( '1234', 'wc:77', 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2', 'sk_x' );
		$this->assertSame( array_keys( $payload ), array_keys( (array) PageToken::verify( $token, array( 'sk_x' ), 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2' ) ) );
	}
}
