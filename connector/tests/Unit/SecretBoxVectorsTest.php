<?php
/**
 * Contrato del secreto cifrado de `secret.rotate` (docs/api-connector.md §6): los mismos vectores que el hub.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Support\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * Lee `hub/tests/fixtures/signature/secret-box.json`: si el plugin o el hub cambian la caja, alguna suite falla.
 */
final class SecretBoxVectorsTest extends TestCase {

	/**
	 * Vectores compartidos.
	 *
	 * @return array<string, mixed>
	 */
	private static function vectors(): array {
		$file = dirname( __DIR__, 3 ) . '/hub/tests/fixtures/signature/secret-box.json';
		if ( ! is_readable( $file ) ) {
			self::markTestSkipped( 'Sin el hub en el repositorio' );
		}
		return (array) json_decode( (string) file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}

	public function test_abre_y_cifra_como_el_hub(): void {
		$data = self::vectors();
		$this->assertSame( $data['info'], SecretBox::INFO );
		foreach ( $data['vectors'] as $vector ) {
			$this->assertSame( $vector['secret'], SecretBox::open( $vector['box'], $vector['signing_secret'] ) );
			$this->assertSame( $vector['box'], SecretBox::seal( $vector['secret'], $vector['signing_secret'], (string) hex2bin( $vector['nonce_hex'] ) ) );
			$this->assertNull( SecretBox::open( $vector['box'], $vector['signing_secret'] . 'x' ), 'con otro secreto no abre' );
			$tampered     = $vector['box'];
			$tampered[40] = 'A' === $tampered[40] ? 'B' : 'A';
			$this->assertNull( SecretBox::open( $tampered, $vector['signing_secret'] ), 'una caja alterada no abre' );
		}
		$this->assertNull( SecretBox::open( 'sk_' . str_repeat( 'a', 43 ), 'sk_x' ), 'un secreto en claro no es una caja' );
	}
}
