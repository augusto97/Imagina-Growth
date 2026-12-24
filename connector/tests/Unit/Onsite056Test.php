<?php
/**
 * Lo del plugin 0.1.19 que no necesita WordPress: interruptores `pc`, `aff` y `qa`, preguntas de la ficha y GTIN.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Catalog\ProductInfo;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Onsite\ProductQa;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;
use PHPUnit\Framework\TestCase;

/**
 * Hub 0.56.0: canje de puntos en el checkout, código único de afiliado, `product.qa.set` y GTIN (eventos v15).
 */
final class Onsite056Test extends TestCase {

	public function test_los_interruptores_nuevos_estan_encendidos_por_defecto_y_dependen_del_hub(): void {
		foreach ( array( 'points_checkout', 'affiliate_codes', 'product_qa' ) as $key ) {
			$this->assertTrue( Settings::DEFAULTS[ $key ], $key );
		}
		// Un hub anterior (sin las claves) los deja apagados: no manda los comandos ni tiene los endpoints.
		$off = TrackerConfig::onsite( Settings::DEFAULTS, array( 'loyalty' => true ) );
		$this->assertFalse( $off['pc'] );
		$this->assertFalse( $off['aff'] );
		$this->assertFalse( $off['qa'] );

		$hub = array(
			'points_checkout' => true,
			'affiliate_codes' => true,
			'product_qa'      => true,
		);
		$on  = TrackerConfig::onsite( Settings::DEFAULTS, $hub );
		$this->assertTrue( $on['pc'] && $on['aff'] && $on['qa'] );

		// Cada uno con su interruptor local en «En el sitio».
		$local = TrackerConfig::onsite(
			array_merge(
				Settings::DEFAULTS,
				array(
					'points_checkout' => false,
					'affiliate_codes' => false,
					'product_qa'      => false,
				)
			),
			$hub
		);
		$this->assertFalse( $local['pc'] || $local['aff'] || $local['qa'] );

		// Ajustes guardados por un plugin anterior (sin las claves): encendidos.
		$legacy = array_diff_key( Settings::DEFAULTS, array_flip( array( 'points_checkout', 'affiliate_codes', 'product_qa' ) ) );
		$this->assertSame( array( true, true, true ), array_values( array_intersect_key( TrackerConfig::onsite( $legacy, $hub ), array_flip( array( 'pc', 'aff', 'qa' ) ) ) ) );

		// Las claves de antes no cambian (la 0.1.20 suma `ps` al final, la 0.1.27, `pw`, y la 0.1.32, la ayuda y los casos).
		$this->assertSame( array( 'bis', 'pd', 'points', 'rw', 'wallet', 'top', 'rp', 'rc', 'pc', 'aff', 'qa', 'pw', 'ps', 'hp', 'cf', 'oh' ), array_keys( $on ) );
	}

	public function test_preguntas_limpias_en_texto_plano(): void {
		$items = ProductQa::normalize(
			array(
				array(
					'id' => 'pq_01JF0QA000000000000000001',
					'q'  => "  ¿Sirve para <b>exteriores</b>?\n ",
					'a'  => "Sí, resiste lluvia y sol.<script>alert(1)</script>\n\n\n\nSe seca en  2 horas.\r\nLávala con agua.",
				),
				array(
					'id' => 'pq_2',
					'q'  => 'Qué incluye',
					'a'  => '<p>La pintura y el <a href="https://x.co">rodillo</a></p>',
				),
			)
		);
		$this->assertSame(
			array(
				array(
					'id' => 'pq_01JF0QA000000000000000001',
					'q'  => '¿Sirve para exteriores?',
					'a'  => "Sí, resiste lluvia y sol.\n\nSe seca en 2 horas.\nLávala con agua.",
				),
				array(
					'id' => 'pq_2',
					'q'  => 'Qué incluye',
					'a'  => 'La pintura y el rodillo',
				),
			),
			$items
		);
		$this->assertSame( array(), ProductQa::normalize( array() ), 'una lista vacía borra' );

		// Se vuelve a cortar: 300 la pregunta y 1.000 la respuesta.
		$long = ProductQa::normalize(
			array(
				array(
					'id' => 'pq_3',
					'q'  => str_repeat( 'ñ', 400 ),
					'a'  => str_repeat( 'á', 1500 ),
				),
			)
		);
		$this->assertSame( 300, mb_strlen( $long[0]['q'] ) );
		$this->assertSame( 1000, mb_strlen( $long[0]['a'] ) );
		$this->assertSame( 'Hola mundo', ProductQa::plain( "Hola\x00\x07 mundo", 300, false ) );
		$this->assertSame( 'ok ?', ProductQa::plain( "ok \xC3", 300, false ), 'UTF-8 inválido se reemplaza' );
	}

	/**
	 * Casos que responden `422 invalid_args`.
	 *
	 * @return array<string, array{0: mixed}>
	 */
	public static function invalid_items(): array {
		$ok = array(
			'id' => 'pq_1',
			'q'  => '¿Pregunta?',
			'a'  => 'Respuesta.',
		);
		return array(
			'no es lista'      => array( 'hola' ),
			'objeto'           => array( array( 'a' => $ok ) ),
			'más de 30'        => array( array_fill( 0, 31, $ok ) ),
			'elemento texto'   => array( array( 'x' ) ),
			'sin id'           => array( array( array_diff_key( $ok, array( 'id' => 1 ) ) ) ),
			'id largo'         => array( array( array_merge( $ok, array( 'id' => str_repeat( 'a', 41 ) ) ) ) ),
			'id con espacios'  => array( array( array_merge( $ok, array( 'id' => 'pq 1' ) ) ) ),
			'pregunta vacía'   => array( array( array_merge( $ok, array( 'q' => '<b> </b>' ) ) ) ),
			'respuesta número' => array( array( array_merge( $ok, array( 'a' => 12 ) ) ) ),
		);
	}

	/**
	 * Argumentos inválidos.
	 *
	 * @dataProvider invalid_items
	 * @param mixed $items Valor de `items`.
	 */
	public function test_preguntas_invalidas_responden_422( mixed $items ): void {
		try {
			ProductQa::normalize( $items );
			$this->fail( 'debía rechazarse' );
		} catch ( CommandError $e ) {
			$this->assertSame( 'invalid_args', $e->error_code );
			$this->assertSame( 422, $e->status );
		}
	}

	public function test_treinta_preguntas_si_caben(): void {
		$items = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$items[] = array(
				'id' => 'pq_' . $i,
				'q'  => 'Pregunta ' . $i,
				'a'  => 'Respuesta ' . $i,
			);
		}
		$this->assertCount( 30, ProductQa::normalize( $items ) );
	}

	public function test_gtin_normalizado_con_digito_de_control(): void {
		$this->assertSame( '7702001000012', ProductInfo::normalize_gtin( '7702001000012' ) );
		$this->assertSame( '7702001000012', ProductInfo::normalize_gtin( ' 770-2001-000012 ' ) );
		$this->assertSame( '4006381333931', ProductInfo::normalize_gtin( '4006381333931' ) );
		$this->assertSame( '036000291452', ProductInfo::normalize_gtin( '036000291452' ) );
		$this->assertSame( '96385074', ProductInfo::normalize_gtin( 96385074 ) );
		$this->assertSame( '10012345678902', ProductInfo::normalize_gtin( '10012345678902' ) );
		// Dígito de control equivocado, longitudes que no son GTIN, letras o nada.
		foreach ( array( '7702001000015', '1234567', '123456789', '12345678901', '123456789012345', 'ABC4006381333931', '', null, 4.5, true ) as $bad ) {
			$this->assertNull( ProductInfo::normalize_gtin( $bad ), var_export( $bad, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- mensaje de la prueba.
		}
		// Las metas que guardan un arreglo: Google Product Feed y Yoast WooCommerce SEO.
		$this->assertSame(
			'4006381333931',
			ProductInfo::normalize_gtin(
				array(
					'gtin'  => '4006381333931',
					'brand' => 'X',
				)
			)
		);
		$this->assertSame(
			'036000291452',
			ProductInfo::normalize_gtin(
				array(
					'gtin8'  => '',
					'gtin12' => '036000291452',
					'mpn'    => 'A-1',
				)
			)
		);
		$this->assertNull( ProductInfo::normalize_gtin( array( 'mpn' => '4006381333931' ) ) );
		$this->assertContains( '_woocommerce_gpf_data', ProductInfo::GTIN_META_KEYS );
	}
}
