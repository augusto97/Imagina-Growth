<?php
/**
 * Contrato del sobre armado por EventFactory (sin WordPress).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Unit;

use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Support\Uuid;
use ImaginaGrowth\Connector\Tests\Support\Schema;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/Support/Schema.php';

/**
 * El sobre cumple hub/resources/schemas/events/_envelope.json.
 */
final class EnvelopeContractTest extends TestCase {

	private const SITE = 'st_01JD3QG7Y2V8K6N4M5P9R0S1T2';

	public function test_sobre_minimo_con_identidad_y_propiedades_vacias(): void {
		$factory  = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$envelope = $factory->make( 'custom.igr_test', array() );
		$this->assertSame( array(), Schema::errors( $envelope ) );
		$this->assertStringContainsString( '"identity":{}', \ImaginaGrowth\Connector\Support\Json::encode( $envelope ) );
		$this->assertStringContainsString( '"properties":{}', \ImaginaGrowth\Connector\Support\Json::encode( $envelope ) );
		$this->assertArrayNotHasKey( 'context', $envelope, 'sin contexto no se envía la clave' );
	}

	public function test_event_id_determinista_con_clave(): void {
		$factory  = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$envelope = $factory->make( 'catalog.product_deleted', array( 'product_id' => '88' ), array( 'key' => 'product:88:deleted' ) );
		$this->assertSame( Uuid::event( self::SITE, 'product:88:deleted' ), $envelope['event_id'] );
		$this->assertSame( array(), Schema::errors( $envelope ) );
	}

	public function test_compacta_contexto_e_identidad(): void {
		$factory  = new EventFactory( self::SITE, 'wordpress', '0.1.0' ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Valor del contrato.
		$envelope = $factory->make(
			'catalog.category_deleted',
			array( 'category_id' => '12' ),
			array(
				'type'        => 'import',
				'occurred_at' => 1763420700,
				'identity'    => array(
					'anonymous_id' => '',
					'email'        => null,
				),
				'context'     => array(
					'utm'       => array( 'source' => '' ),
					'click_ids' => array(),
					'currency'  => 'COP',
				),
			)
		);
		$this->assertSame( array( 'currency' => 'COP' ), $envelope['context'] );
		$this->assertSame( 'import', $envelope['source']['type'] );
		$this->assertSame( 'connector/0.1.0', $envelope['source']['sdk'] );
		$this->assertSame( array(), Schema::errors( $envelope ) );
	}

	public function test_captura_temprana_v6_con_el_dato_en_identity(): void {
		$factory  = new EventFactory( self::SITE, 'woocommerce', '0.1.3' );
		$envelope = $factory->make(
			'checkout.contact_captured',
			array(
				'has_email'  => true,
				'has_phone'  => true,
				'cart_token' => 'a3f9c2e1b7d84f0e9c1a2b3c4d5e6f70',
				'checkout'   => 'blocks',
			),
			array(
				'identity' => array(
					'anonymous_id' => 'c3b0f4a2-1d2e-4f5a-8b9c-0d1e2f3a4b5c',
					'email'        => 'ana@ejemplo.com',
					'phone'        => '+573001234567',
				),
				'context'  => array( 'page_type' => 'checkout' ),
			)
		);
		$this->assertSame( EventFactory::SCHEMA_VERSION, $envelope['schema_version'] );
		$this->assertSame( array(), Schema::errors( $envelope ) );

		// El dato nunca va en properties.
		$leaky                        = $envelope;
		$leaky['properties']['email'] = 'ana@ejemplo.com';
		$this->assertNotSame( array(), Schema::errors( $leaky ) );

		// Desde el navegador no puede viajar con el correo (eventos.md §2).
		$browser                   = $envelope;
		$browser['source']['type'] = 'browser';
		$this->assertNotSame( array(), Schema::errors( $browser ) );

		// Un evento de la versión anterior (sin carrito ni tipo de checkout) sigue siendo válido.
		$old                   = $factory->make(
			'checkout.contact_captured',
			array(
				'has_email' => true,
				'has_phone' => false,
			)
		);
		$old['schema_version'] = 4;
		$this->assertSame( array(), Schema::errors( $old ) );
	}

	public function test_el_contrato_v7_del_hub_sigue_aceptando_la_version_del_plugin(): void {
		// La v7 (lote 4) solo cambió un evento del hub (`lead.created.origin` con messenger e instagram): el plugin
		// sigue en la 6 y su sobre sigue siendo válido.
		$schema   = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/hub/resources/schemas/events/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertContains( 7, $versions );
		$this->assertContains( EventFactory::SCHEMA_VERSION, $versions );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$this->assertSame( array(), Schema::errors( $factory->make( 'custom.igr_test', array() ) ) );
	}

	public function test_el_contrato_v8_del_hub_sigue_aceptando_la_version_del_plugin(): void {
		// La v8 (negocios sin tienda) solo cambió eventos del hub: `lead.created.origin` acepta `landing`, `meta_lead_ads`
		// y `google_lead_form`, y hay dos eventos nuevos que solo genera el hub (`appointment.confirmed` y `quote.sent`).
		// El plugin no envía nada nuevo: sigue en la 6 y su sobre sigue siendo válido.
		$schema   = json_decode( (string) file_get_contents( dirname( __DIR__, 3 ) . '/hub/resources/schemas/events/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertContains( 8, $versions );
		$this->assertContains( EventFactory::SCHEMA_VERSION, $versions );
		$this->assertFileExists( dirname( __DIR__, 3 ) . '/hub/resources/schemas/events/appointment.confirmed.json' );
		$this->assertFileExists( dirname( __DIR__, 3 ) . '/hub/resources/schemas/events/quote.sent.json' );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$this->assertSame( array(), Schema::errors( $factory->make( 'custom.igr_test', array() ) ) );
		// Un formulario del sitio sigue entrando igual: el plugin no conoce los orígenes nuevos de los leads.
		$form = $factory->make(
			'form.submitted',
			array(
				'form_plugin' => 'cf7',
				'form_id'     => '12',
				'fields'      => array( 'email' => 'ana@ejemplo.com' ),
			)
		);
		$this->assertSame( array(), Schema::errors( $form ) );
	}

	public function test_el_contrato_v9_del_hub_sigue_aceptando_la_version_del_plugin(): void {
		// La v9 (0.30.0) suma cuatro eventos del navegador que envía el tracker (`recommendation.viewed`,
		// `recommendation.clicked`, `banner.viewed` y `banner.clicked`). El plugin no los envía desde el servidor: sigue en
		// la 6 y su sobre sigue siendo válido. El tracker compilado que lleva el plugin salió con la 9 y, desde el 0.1.22, sale
		// con la 16 (`li_fat_id`): la 17 no cambia nada del navegador.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertContains( 9, $versions );
		$this->assertContains( EventFactory::SCHEMA_VERSION, $versions );
		foreach ( array( 'recommendation.viewed', 'recommendation.clicked', 'banner.viewed', 'banner.clicked' ) as $event ) {
			$this->assertFileExists( $dir . '/' . $event . '.json' );
		}
		$tracker = (string) file_get_contents( dirname( __DIR__, 2 ) . '/assets/tracker.min.js' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local compilado.
		$this->assertStringContainsString( 'schema_version:16', $tracker );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$this->assertSame( array(), Schema::errors( $factory->make( 'custom.igr_test', array() ) ) );
	}

	public function test_el_contrato_v11_del_hub_sigue_aceptando_la_version_del_plugin(): void {
		// La v11 (hub 0.46.0) solo suma `pipeline_id` (opcional) a `lead.stage_changed`, que genera el hub. El plugin no
		// envía eventos de leads: sigue en la 6 y su sobre sigue siendo válido. El tracker sigue en la 9.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertContains( 11, $versions );
		$this->assertContains( 10, $versions );
		$this->assertContains( EventFactory::SCHEMA_VERSION, $versions );
		$stage = json_decode( (string) file_get_contents( $dir . '/lead.stage_changed.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$this->assertArrayHasKey( 'pipeline_id', $stage['properties'] );
		$this->assertNotContains( 'pipeline_id', $stage['required'] );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$this->assertSame( array(), Schema::errors( $factory->make( 'custom.igr_test', array() ) ) );
	}

	public function test_el_contrato_v10_del_hub_sigue_aceptando_la_version_del_plugin(): void {
		// La v10 (hub 0.44.1) solo amplía los `message.*`, que genera el hub: `channel` acepta messenger e instagram y
		// `source_type` todos los orígenes del hub (comment_reply, call, loyalty…). El plugin no envía `message.*`: sigue
		// en la 6 y su sobre sigue siendo válido. El tracker sigue en la 9.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertContains( 10, $versions );
		$this->assertContains( 9, $versions );
		$this->assertContains( EventFactory::SCHEMA_VERSION, $versions );
		$sent = json_decode( (string) file_get_contents( $dir . '/message.sent.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$this->assertContains( 'instagram', $sent['properties']['channel']['enum'] );
		$this->assertContains( 'comment_reply', $sent['properties']['source_type']['enum'] );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$this->assertSame( array(), Schema::errors( $factory->make( 'custom.igr_test', array() ) ) );
	}

	public function test_el_contrato_v12_lo_envia_el_plugin_con_las_renovaciones_de_las_suscripciones(): void {
		// La v12 (hub 0.48.0, plugin 0.1.16) suma `renewal_order_id` a `subscription.renewed` y `renewal_order_id` y
		// `pay_url` (https o null) a `subscription.renewal_failed`. El plugin las envía desde el recolector de WooCommerce
		// Subscriptions: pasa a la 12 en todos sus eventos (como el tracker pasó a la 9). Un sobre v6 sigue valiendo.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertGreaterThanOrEqual( 12, EventFactory::SCHEMA_VERSION );
		$this->assertContains( 12, $versions );
		foreach ( array( 'subscription.renewed', 'subscription.renewal_failed' ) as $event ) {
			$props = json_decode( (string) file_get_contents( $dir . '/' . $event . '.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
			$this->assertArrayHasKey( 'renewal_order_id', $props['properties'], $event );
			$this->assertNotContains( 'renewal_order_id', $props['required'], $event );
		}

		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.16' );
		$failed  = $factory->make(
			'subscription.renewal_failed',
			array(
				'subscription_id'  => '700',
				'status'           => 'on-hold',
				'next_payment_at'  => null,
				'total'            => '89000.00',
				'currency'         => 'COP',
				'billing_period'   => 'month',
				'customer_ref'     => 'wc:77',
				'parent_order_id'  => '690',
				'renewal_order_id' => '1302',
				'pay_url'          => 'https://tienda.co/finalizar-compra/order-pay/1302/?pay_for_order=true&key=wc_order_x',
			),
			array( 'key' => 'subscription:700:renewal_failed:order:1302' )
		);
		$this->assertSame( EventFactory::SCHEMA_VERSION, $failed['schema_version'] );
		$this->assertSame( array(), Schema::errors( $failed ) );

		// Solo por https.
		$http                          = $failed;
		$http['properties']['pay_url'] = 'http://tienda.co/finalizar-compra/order-pay/1302/';
		$this->assertNotSame( array(), Schema::errors( $http ) );

		// El sobre de antes de la 0.1.16 (v6) sigue siendo válido.
		$old                   = $factory->make( 'custom.igr_test', array() );
		$old['schema_version'] = 6;
		$this->assertSame( array(), Schema::errors( $old ) );
	}

	public function test_el_contrato_v13_trae_las_guias_del_pedido(): void {
		// La v13 (hub 0.49.0, plugin 0.1.17) suma `shipment.updated`: una guía nueva o un estado nuevo de una guía que
		// dejó un plugin de seguimiento. El plugin pasa a la 13 en todos sus eventos; un sobre v12 sigue valiendo.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertGreaterThanOrEqual( 13, EventFactory::SCHEMA_VERSION );
		// El hub puede ir más adelante con eventos solo suyos (la v14 de la 0.53.0 es de Instagram y Messenger): lo
		// que importa es que acepte la 13 de los plugins 0.1.17 y 0.1.18.
		$this->assertContains( 13, $versions, 'el contrato del hub acepta la 13' );
		$this->assertGreaterThanOrEqual( 13, max( $versions ) );
		$props = json_decode( (string) file_get_contents( $dir . '/shipment.updated.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$this->assertSame( array( 'order_id', 'tracking_number', 'status', 'source' ), $props['required'] );
		$this->assertSame( \ImaginaGrowth\Connector\Support\Shipping::SHIPMENT_STATUSES, $props['properties']['status']['enum'] );

		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.17' );
		$event   = $factory->make(
			'shipment.updated',
			array(
				'order_id'        => '1301',
				'number'          => '1301',
				'tracking_number' => '9400111899223',
				'carrier'         => 'Servientrega',
				'tracking_url'    => 'https://www.servientrega.com/rastreo?guia=9400111899223',
				'status'          => 'in_transit',
				'detail'          => null,
				'source'          => 'shipment_tracking',
			),
			array( 'key' => 'order:1301:shipment:abc' )
		);
		$this->assertSame( EventFactory::SCHEMA_VERSION, $event['schema_version'] );
		$this->assertSame( array(), Schema::errors( $event ) );

		$bad                               = $event;
		$bad['properties']['tracking_url'] = 'javascript:alert(1)';
		$this->assertNotSame( array(), Schema::errors( $bad ) );
		$bad                         = $event;
		$bad['properties']['status'] = 'lost';
		$this->assertNotSame( array(), Schema::errors( $bad ) );

		$old                   = $factory->make( 'custom.igr_test', array() );
		$old['schema_version'] = 12;
		$this->assertSame( array(), Schema::errors( $old ) );
	}

	public function test_el_contrato_v15_trae_el_gtin_del_producto(): void {
		// La v15 (hub 0.56.0, plugin 0.1.19) suma `gtin` (opcional, string|null, solo dígitos, 8 a 14) a
		// `catalog.product_upserted`, para las reseñas en Google Shopping. El plugin pasa a la 15 en todos sus eventos; un
		// sobre v13 y un producto sin `gtin` siguen valiendo.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertGreaterThanOrEqual( 15, EventFactory::SCHEMA_VERSION );
		$this->assertContains( 15, $versions, 'el contrato del hub acepta la 15' );
		$props = json_decode( (string) file_get_contents( $dir . '/catalog.product_upserted.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$this->assertArrayHasKey( 'gtin', $props['properties'] );
		$this->assertNotContains( 'gtin', $props['required'] );

		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.19' );
		$product = array(
			'product_id'   => '88',
			'parent_id'    => null,
			'type'         => 'simple',
			'sku'          => 'PNT-AZ',
			'name'         => 'Pintura Azul',
			'brand'        => 'Pintuco',
			'gtin'         => '7702001000012',
			'price'        => '150000.00',
			'stock_status' => 'instock',
			'status'       => 'publish',
			'hash'         => '9f2c1a7b3d4e5f609f2c1a7b3d4e5f60',
		);
		$event   = $factory->make( 'catalog.product_upserted', $product, array( 'key' => 'product:88:9f2c1a7b' ) );
		$this->assertSame( EventFactory::SCHEMA_VERSION, $event['schema_version'] );
		$this->assertSame( array(), Schema::errors( $event ) );

		// null y sin la clave también valen (un producto sin GTIN o un plugin anterior).
		$none                       = $event;
		$none['properties']['gtin'] = null;
		$this->assertSame( array(), Schema::errors( $none ) );
		$old = $event;
		unset( $old['properties']['gtin'] );
		$old['schema_version'] = 13;
		$this->assertSame( array(), Schema::errors( $old ) );

		// Solo dígitos, de 8 a 14.
		foreach ( array( '770-2001-00001', '1234567', '123456789012345', 'ABC12345678' ) as $bad_gtin ) {
			$bad                       = $event;
			$bad['properties']['gtin'] = $bad_gtin;
			$this->assertNotSame( array(), Schema::errors( $bad ), $bad_gtin );
		}

		// Lo que arma el plugin siempre cumple el contrato.
		foreach ( array( '7702001000012', '96385074', '036000291452', '10012345678902', ' 7702001-000012 ' ) as $raw ) {
			$gtin = \ImaginaGrowth\Connector\Catalog\ProductInfo::normalize_gtin( $raw );
			$this->assertNotNull( $gtin, $raw );
			$this->assertMatchesRegularExpression( '/^[0-9]{8,14}$/', $gtin );
			$ok                       = $event;
			$ok['properties']['gtin'] = $gtin;
			$this->assertSame( array(), Schema::errors( $ok ), $raw );
		}
	}

	public function test_el_contrato_v16_trae_el_clic_de_linkedin(): void {
		// La v16 (hub 0.66.0, plugin 0.1.22) suma `li_fat_id` (el clic de un anuncio de LinkedIn) a `context.click_ids`,
		// para las conversiones a LinkedIn Ads. El plugin pasa a la 16 en todos sus eventos y lo copia del toque que guardó
		// el tracker en `_igr_src`; un sobre v15 sin `li_fat_id` sigue valiendo.
		$dir      = dirname( __DIR__, 3 ) . '/hub/resources/schemas/events';
		$schema   = json_decode( (string) file_get_contents( $dir . '/_envelope.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$versions = $schema['properties']['schema_version']['enum'];
		$this->assertGreaterThanOrEqual( 16, EventFactory::SCHEMA_VERSION );
		$this->assertContains( 16, $versions, 'el contrato del hub acepta la 16' );
		$defs = json_decode( (string) file_get_contents( $dir . '/_defs.json' ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- archivo local del contrato.
		$this->assertArrayHasKey( 'li_fat_id', $defs['$defs']['click_ids']['properties'] );

		// Solo el clic y la hora (las UTM y las URL pasan por funciones de WordPress; las prueba tests/Wp).
		$touch = array(
			'click_ids' => array( 'li_fat_id' => '8c9e1a7f-2b4d-4e3a-9f10-1234567890ab' ),
			'at'        => 1763420700000,
		);
		$src   = \ImaginaGrowth\Connector\Tracking\RequestContext::source(
			\ImaginaGrowth\Connector\Support\Json::encode(
				array(
					'f' => $touch,
					'l' => $touch,
				)
			)
		);
		$this->assertSame( array( 'li_fat_id' => '8c9e1a7f-2b4d-4e3a-9f10-1234567890ab' ), $src['last']['click_ids'] ?? null );

		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.24', 16 );
		$event   = $factory->make(
			'form.submitted',
			array(
				'form_id'     => 'cf7:12',
				'form_plugin' => 'cf7',
				'fields'      => array( 'email' => 'ana@ejemplo.com' ),
			),
			array(
				'context' => array(
					'click_ids'  => $src['last']['click_ids'],
					'last_touch' => $src['last'],
				),
			)
		);
		$this->assertSame( 16, $event['schema_version'] );
		$this->assertSame( array(), Schema::errors( $event ) );

		// Un valor con caracteres raros no se copia; una clave que no está en el contrato no vale.
		$bad = \ImaginaGrowth\Connector\Tracking\RequestContext::source( \ImaginaGrowth\Connector\Support\Json::encode( array( 'l' => array( 'click_ids' => array( 'li_fat_id' => 'x y<script>' ) ) ) ) );
		$this->assertArrayNotHasKey( 'click_ids', $bad['last'] ?? array() );
		$unknown                                   = $event;
		$unknown['context']['click_ids']['li_xyz'] = 'abc';
		$this->assertNotSame( array(), Schema::errors( $unknown ) );

		$old                   = $event;
		$old['schema_version'] = 15;
		$old['context']        = array( 'currency' => 'COP' );
		$this->assertSame( array(), Schema::errors( $old ) );
	}

	public function test_el_validador_detecta_un_objeto_vacio_mal_codificado(): void {
		$factory              = new EventFactory( self::SITE, 'woocommerce', '0.1.0' );
		$envelope             = $factory->make( 'custom.x', array( 'a' => 1 ) );
		$envelope['identity'] = array();
		$this->assertNotSame( array(), Schema::errors( $envelope ), '[] en vez de {} debe fallar' );
	}

	public function test_el_contrato_v17_trae_todas_las_respuestas_de_un_formulario(): void {
		// La v17 (hub 0.75.0, plugin 0.1.25) suma `answers` a `form.submitted`: cada respuesta con su pregunta.
		$factory = new EventFactory( self::SITE, 'wordpress', '0.1.25', 17 ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Valor del contrato.
		$props   = array(
			'form_id'     => '3',
			'form_plugin' => 'fluentforms',
			'fields'      => array( 'email' => 'ana@ejemplo.com' ),
			'answers'     => array(
				array(
					'key'      => 'tipo',
					'question' => '¿Qué tipo de inmueble es?',
					'answer'   => 'Casa campestre',
				),
			),
		);
		$event   = $factory->make( 'form.submitted', $props );
		$this->assertSame( 17, $event['schema_version'] );
		$this->assertSame( array(), Schema::errors( $event ) );

		$bad                                      = $event;
		$bad['properties']['answers'][0]['valor'] = 'x';
		$this->assertNotSame( array(), Schema::errors( $bad ), 'una clave que no está en el contrato no vale' );
		$bad                          = $event;
		$bad['properties']['answers'] = array_fill( 0, 41, $props['answers'][0] );
		$this->assertNotSame( array(), Schema::errors( $bad ), 'hasta 40 respuestas' );

		// El plugin de antes (v16, sin `answers`) sigue valiendo.
		unset( $props['answers'] );
		$this->assertSame( array(), Schema::errors( ( new EventFactory( self::SITE, 'wordpress', '0.1.24', 16 ) )->make( 'form.submitted', $props ) ) ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Valor del contrato.
	}

	public function test_el_contrato_v19_avisa_un_pedido_editado_y_una_resena_retirada_con_su_texto(): void {
		// La v19 (hub 0.78.0, plugin 0.1.27) suma `order.updated`, `review.updated` y el texto y la firma en `review.submitted`.
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.27' );
		$this->assertGreaterThanOrEqual( 19, EventFactory::SCHEMA_VERSION );
		$review = $factory->make(
			'review.updated',
			array(
				'product_id'  => '88',
				'rating'      => 5,
				'review_id'   => '901',
				'status'      => 'spam',
				'body'        => 'Cubre muy bien.',
				'author_name' => 'Ana Ruiz',
			)
		);
		$this->assertSame( EventFactory::SCHEMA_VERSION, $review['schema_version'] );
		$this->assertSame( array(), Schema::errors( $review ) );
		$bad                              = $review;
		$bad['properties']['author_mail'] = 'ana@ejemplo.com';
		$this->assertNotSame( array(), Schema::errors( $bad ), 'el correo de quien la escribió no viaja aquí' );

		// Borrar un pedido usa el evento de siempre, sin la foto: lo entiende un hub anterior.
		$deleted = $factory->make(
			'order.status_changed',
			array(
				'order_id' => '1234',
				'from'     => 'processing',
				'to'       => 'trash',
			)
		);
		$this->assertSame( array(), Schema::errors( $deleted ) );
		$this->assertNotSame(
			array(),
			Schema::errors(
				$factory->make(
					'order.updated',
					array(
						'order_id' => '1234',
						'reason'   => 'edited',
					)
				)
			),
			'un pedido editado sin su foto no dice nada'
		);
	}

	public function test_el_contrato_v22_trae_la_pausa_el_pidio_cancelar_y_la_reactivacion_de_una_suscripcion(): void {
		// La v22 (hub 0.80.0). De la 20 y la 21 el plugin no manda nada: solo cambian eventos del hub.
		$this->assertSame( 22, EventFactory::SCHEMA_VERSION );
		$factory = new EventFactory( self::SITE, 'woocommerce', '0.1.27' );
		foreach ( array( 'cancel_requested', 'paused', 'reactivated' ) as $kind ) {
			$event = $factory->make(
				'subscription.' . $kind,
				array(
					'subscription_id' => '700',
					'status'          => 'pending-cancel',
					'total'           => '89000.00',
				)
			);
			$this->assertSame( array(), Schema::errors( $event ), $kind );
			unset( $event['properties']['subscription_id'] );
			$this->assertNotSame( array(), Schema::errors( $event ), $kind );
		}
	}
}
