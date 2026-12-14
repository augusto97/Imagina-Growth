<?php
/**
 * `privacy.erase_local` (hub 0.45.0, plugin 0.1.15).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Commands\CommandsController;
use ImaginaGrowth\Connector\Commands\Handlers\CustomerSetTier;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\OrderEvents;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Support\Hmac;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Al borrar a una persona en el hub, el sitio borra los eventos del outbox que la mencionan (por correo o teléfono) y
 * el nivel VIP de su cuenta; lo de otras personas, los pedidos y las cuentas no se tocan.
 */
final class CommandsPrivacyEraseTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		do_action( 'rest_api_init' );
		$this->connect();
	}

	/**
	 * Ejecuta el comando firmado como el hub.
	 *
	 * @param array<string, mixed> $args Argumentos.
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private function erase( array $args ): array {
		$body    = (string) wp_json_encode(
			array(
				'command'    => 'privacy.erase_local',
				'args'       => (object) $args,
				'request_id' => '01JP' . wp_generate_password( 22, false ),
				'nonce'      => bin2hex( random_bytes( 16 ) ),
				'issued_at'  => gmdate( 'c' ),
			)
		);
		$request = new \WP_REST_Request( 'POST', '/' . CommandsController::NAMESPACE_V1 . '/commands' );
		$request->set_body( $body );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-igr-signature', Hmac::header( self::SECRET, $body ) );
		$response = rest_get_server()->dispatch( $request );
		return array( $response->get_status(), (array) json_decode( (string) wp_json_encode( $response->get_data() ), true ) );
	}

	public function test_borra_del_outbox_por_correo_y_telefono_y_el_nivel_vip_de_la_cuenta(): void {
		$events = new OrderEvents( new EventFactory( self::SITE_ID, 'woocommerce' ) );
		Outbox::insert(
			$events->created(
				$this->order(
					array(
						'email' => 'ana@example.com',
						'phone' => '310 555 0101',
					)
				)
			)
		);
		Outbox::insert(
			$events->created(
				$this->order(
					array(
						'email' => 'sin-correo-igual@example.com',
						'phone' => '+573001234567',
					)
				)
			)
		);
		Outbox::insert(
			$events->created(
				$this->order(
					array(
						'email' => 'otro@example.com',
						'phone' => '310 555 0202',
					)
				)
			)
		);
		$this->assertCount( 3, $this->outbox_raw() );

		$ana = self::factory()->user->create( array( 'role' => 'customer' ) );
		update_user_meta( $ana, CustomerSetTier::META, 'oro' );
		update_user_meta( $ana, CustomerSetTier::META_NAME, 'Oro' );
		$luis = self::factory()->user->create( array( 'role' => 'customer' ) );
		update_user_meta( $luis, CustomerSetTier::META, 'plata' );

		[ $status, $body ] = $this->erase(
			array(
				'emails'        => array( 'Ana@Example.com' ),
				'phones'        => array( '+573001234567' ),
				'customer_refs' => array( 'wc:' . $ana ),
			)
		);

		$this->assertSame( 200, $status );
		$this->assertSame( 2, $body['data']['outbox_removed'] );
		$this->assertSame( 1, $body['data']['customers_cleared'] );
		$this->assertCount( 1, $this->outbox_raw(), 'solo quedan los eventos de otras personas' );
		$this->assertStringContainsString( 'otro@example.com', $this->outbox_raw()[0] );
		$this->assertSame( '', (string) get_user_meta( $ana, CustomerSetTier::META, true ) );
		$this->assertSame( '', (string) get_user_meta( $ana, CustomerSetTier::META_NAME, true ) );
		$this->assertInstanceOf( \WP_User::class, get_user_by( 'id', $ana ), 'la cuenta no se borra' );
		$this->assertSame( 'plata', (string) get_user_meta( $luis, CustomerSetTier::META, true ) );

		// Repetirlo no borra nada más.
		[ $status, $body ] = $this->erase(
			array(
				'emails'        => array( 'ana@example.com' ),
				'customer_refs' => array( 'wc:' . $ana, 'wc:999999' ),
			)
		);
		$this->assertSame( 200, $status );
		$this->assertSame( 0, $body['data']['outbox_removed'] );
		$this->assertSame( 0, $body['data']['customers_cleared'] );
	}

	public function test_rechaza_argumentos_vacios_o_invalidos(): void {
		[ $status, $body ] = $this->erase( array() );
		$this->assertSame( 422, $status );
		$this->assertSame( 'invalid_args', $body['error']['code'] );

		[ $status ] = $this->erase( array( 'phones' => array( '3001234567' ) ) );
		$this->assertSame( 422, $status, 'el teléfono va en E.164' );

		[ $status ] = $this->erase( array( 'customer_refs' => array( 'wc:abc' ) ) );
		$this->assertSame( 422, $status );

		[ $status ] = $this->erase( array( 'emails' => array_map( static fn( int $i ): string => "p{$i}@example.com", range( 1, 11 ) ) ) );
		$this->assertSame( 422, $status, 'hasta 10 por lista' );
	}
}
