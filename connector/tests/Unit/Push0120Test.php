<?php
/**
 * Lo del plugin 0.1.20 que no necesita WordPress: el interruptor `ps` de los avisos del navegador.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;
use PHPUnit\Framework\TestCase;

/**
 * Hub 0.57.0: `ps` = `onsite.push` del hub y el interruptor local «Avisos del navegador».
 */
final class Push0120Test extends TestCase {

	public function test_ps_encendido_de_fabrica_pero_solo_con_el_push_del_hub(): void {
		$this->assertTrue( Settings::DEFAULTS['push'] );
		$this->assertFalse( TrackerConfig::onsite( Settings::DEFAULTS, array() )['ps'], 'un hub anterior no manda onsite.push' );
		$this->assertFalse( TrackerConfig::onsite( Settings::DEFAULTS, array( 'push' => false ) )['ps'] );
		$this->assertTrue( TrackerConfig::onsite( Settings::DEFAULTS, array( 'push' => true ) )['ps'] );
	}

	public function test_el_interruptor_local_lo_apaga_y_unos_ajustes_viejos_lo_dejan_encendido(): void {
		$hub = array( 'push' => true );
		$this->assertFalse( TrackerConfig::onsite( array_merge( Settings::DEFAULTS, array( 'push' => false ) ), $hub )['ps'] );
		$legacy = array_diff_key( Settings::DEFAULTS, array( 'push' => true ) );
		$this->assertTrue( TrackerConfig::onsite( $legacy, $hub )['ps'], 'ajustes guardados por el 0.1.19 (sin la clave)' );
	}

	public function test_no_cambia_los_otros_elementos(): void {
		$on = TrackerConfig::onsite( Settings::DEFAULTS, array( 'push' => true ) );
		$this->assertSame( 'ps', array_key_last( $on ) );
		$this->assertSame( array( true ), array_values( array_unique( array_intersect_key( $on, array_flip( array( 'bis', 'ps' ) ) ) ) ) );
		$this->assertFalse( $on['points'] || $on['wallet'] || $on['aff'] || $on['qa'] );
	}
}
