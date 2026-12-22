<?php
/**
 * Eventos `subscription.*` (WooCommerce Subscriptions) contra el contrato del hub (v12, plugin 0.1.16).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Collectors\SubscriptionCollector;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\SubscriptionEvents;
use ImaginaGrowth\Connector\Support\Uuid;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

require_once dirname( __DIR__ ) . '/fixtures/wc-subscription.php';

/**
 * WooCommerce Subscriptions no está en la suite: una `WC_Subscription` falsa (extiende `WC_Order`, como la real) y el
 * recolector llamado directamente con los argumentos de cada hook.
 */
final class SubscriptionCollectorTest extends WpTestCase {

	private const SUB_ID = 987001;

	public function set_up(): void {
		parent::set_up();
		$this->connect();
	}

	public function tear_down(): void {
		remove_all_filters( 'woocommerce_get_checkout_payment_url' );
		parent::tear_down();
	}

	/**
	 * Suscripción mensual de $89.000 de la clienta 77, sin guardar (la real la guarda WooCommerce Subscriptions).
	 *
	 * @param \WC_Order $origin Pedido que la creó.
	 */
	private function subscription( \WC_Order $origin ): \WC_Subscription {
		$sub = new \WC_Subscription();
		$sub->set_id( self::SUB_ID );
		$sub->set_customer_id( 77 );
		$sub->set_parent_id( $origin->get_id() );
		$sub->set_currency( 'COP' );
		$sub->set_total( '89000' );
		$sub->set_billing_email( 'Ana@Example.com' );
		$sub->set_billing_phone( '300 123 4567' );
		$sub->set_billing_country( 'CO' );
		$sub->set_date_created( time() - DAY_IN_SECONDS );
		$sub->igr_dates['next_payment'] = '2027-01-17 05:00:00';
		return $sub;
	}

	/**
	 * Sobres del outbox de un evento.
	 *
	 * @param string $event Evento.
	 * @return list<array<string, mixed>>
	 */
	private function events( string $event ): array {
		$this->assertContract( $this->outbox_raw( $event ) );
		return $this->outbox( $event );
	}

	public function test_se_registra_solo_con_woocommerce_subscriptions(): void {
		$this->assertTrue( SubscriptionCollector::active(), 'la clase falsa hace las veces del plugin' );
		SubscriptionCollector::register();
		$this->assertSame( 20, has_action( 'woocommerce_checkout_subscription_created', array( SubscriptionCollector::class, 'on_created' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_renewal_payment_complete', array( SubscriptionCollector::class, 'on_renewed' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_renewal_payment_failed', array( SubscriptionCollector::class, 'on_renewal_failed' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_status_updated', array( SubscriptionCollector::class, 'on_status' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_status_cancelled', array( SubscriptionCollector::class, 'on_cancelled' ) ) );
		$this->assertSame( 20, has_action( 'woocommerce_subscription_status_expired', array( SubscriptionCollector::class, 'on_expired' ) ) );
	}

	public function test_cada_evento_de_la_suscripcion_cumple_el_contrato(): void {
		$parent = $this->order( array( 'status' => 'processing' ) );
		$sub    = $this->subscription( $parent );

		SubscriptionCollector::on_created( $sub );
		$created = $this->events( 'subscription.created' );
		$this->assertCount( 1, $created );
		$this->assertSame( RemoteConfig::schema_version(), $created[0]['schema_version'] );
		$this->assertSame( 'server', $created[0]['source']['type'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'subscription:' . self::SUB_ID . ':created' ), $created[0]['event_id'] );
		$this->assertSame(
			array(
				'subscription_id' => (string) self::SUB_ID,
				'status'          => 'active',
				'next_payment_at' => '2027-01-17T05:00:00.000+00:00',
				'total'           => '89000.00',
				'currency'        => 'COP',
				'billing_period'  => 'month',
				'customer_ref'    => 'wc:77',
				'parent_order_id' => (string) $parent->get_id(),
			),
			$created[0]['properties']
		);
		// La identidad como en los pedidos: la cuenta, el correo y el teléfono de facturación.
		$this->assertSame(
			array(
				'customer_ref' => 'wc:77',
				'email'        => 'ana@example.com',
				'phone'        => '+573001234567',
			),
			$created[0]['identity']
		);
		$this->assertSame( 'COP', $created[0]['context']['currency'] );

		// Renovación pagada.
		$renewal = $this->order( array( 'status' => 'processing' ) );
		SubscriptionCollector::on_renewed( $sub, $renewal );
		$renewed = $this->events( 'subscription.renewed' );
		$this->assertCount( 1, $renewed );
		$this->assertSame( (string) $renewal->get_id(), $renewed[0]['properties']['renewal_order_id'] );
		$this->assertArrayNotHasKey( 'pay_url', $renewed[0]['properties'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'subscription:' . self::SUB_ID . ':renewed:order:' . $renewal->get_id() ), $renewed[0]['event_id'] );

		// Cancelada y vencida, con la fecha de cada una.
		$sub->igr_status                = 'cancelled';
		$sub->igr_dates['cancelled']    = '2026-12-20 15:30:00';
		$sub->igr_dates['next_payment'] = 0;
		SubscriptionCollector::on_cancelled( $sub );
		$cancelled = $this->events( 'subscription.cancelled' );
		$this->assertCount( 1, $cancelled );
		$this->assertSame( 'cancelled', $cancelled[0]['properties']['status'] );
		$this->assertNull( $cancelled[0]['properties']['next_payment_at'] );
		$this->assertStringStartsWith( '2026-12-20T15:30:00', $cancelled[0]['occurred_at'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'subscription:' . self::SUB_ID . ':cancelled:2026-12-20 15:30:00' ), $cancelled[0]['event_id'] );

		$sub->igr_status       = 'expired';
		$sub->igr_dates['end'] = '2027-06-01 00:00:00';
		SubscriptionCollector::on_expired( $sub );
		$expired = $this->events( 'subscription.expired' );
		$this->assertCount( 1, $expired );
		$this->assertSame( 'expired', $expired[0]['properties']['status'] );

		// El mismo hook otra vez no duplica nada (event_id determinista).
		SubscriptionCollector::on_created( $sub );
		SubscriptionCollector::on_renewed( $sub, $renewal );
		$this->assertCount( 1, $this->outbox( 'subscription.created' ) );
		$this->assertCount( 1, $this->outbox( 'subscription.renewed' ) );
	}

	public function test_la_renovacion_fallida_trae_su_pedido_y_el_enlace_para_pagarla_solo_por_https(): void {
		$parent          = $this->order( array( 'status' => 'processing' ) );
		$sub             = $this->subscription( $parent );
		$renewal         = $this->order( array( 'status' => 'pending' ) );
		$sub->igr_status = 'on-hold';

		// El sitio de pruebas es http: sin enlace.
		SubscriptionCollector::on_renewal_failed( $sub, $renewal );
		$failed = $this->events( 'subscription.renewal_failed' );
		$this->assertCount( 1, $failed );
		$this->assertSame( (string) $renewal->get_id(), $failed[0]['properties']['renewal_order_id'] );
		$this->assertNull( $failed[0]['properties']['pay_url'] );
		$this->assertSame( 'on-hold', $failed[0]['properties']['status'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'subscription:' . self::SUB_ID . ':renewal_failed:order:' . $renewal->get_id() ), $failed[0]['event_id'] );

		// En https, el enlace de pago del pedido de renovación.
		add_filter( 'woocommerce_get_checkout_payment_url', static fn( string $url ): string => set_url_scheme( $url, 'https' ) );
		$second = $this->order( array( 'status' => 'pending' ) );
		SubscriptionCollector::on_renewal_failed( $sub, $second );
		$failed = $this->events( 'subscription.renewal_failed' );
		$this->assertCount( 2, $failed );
		$url = (string) $failed[1]['properties']['pay_url'];
		$this->assertStringStartsWith( 'https://', $url );
		$this->assertStringContainsString( 'pay_for_order=true', $url );
		$this->assertSame( set_url_scheme( wc_get_order( $second->get_id() )->get_checkout_payment_url(), 'https' ), $url );

		// Un pedido que ya no necesita pago no lleva enlace; sin pedido, la clave usa la fecha.
		$paid = $this->order( array( 'status' => 'processing' ) );
		$this->assertNull( SubscriptionEvents::pay_url( $paid ) );
		$events = new SubscriptionEvents( new EventFactory( self::SITE_ID, 'woocommerce' ) );
		$none   = $events->renewal_failed( $sub, null );
		$this->assertNull( $none['properties']['renewal_order_id'] );
		$this->assertNull( $none['properties']['pay_url'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'subscription:' . self::SUB_ID . ':renewal_failed:' . gmdate( 'Y-m-d' ) ), $none['event_id'] );
		$this->assertContract( array( $none ) );
	}

	public function test_la_importacion_y_el_evento_en_vivo_comparten_la_clave_de_la_creacion(): void {
		$sub    = $this->subscription( $this->order( array( 'status' => 'processing' ) ) );
		$events = new SubscriptionEvents( new EventFactory( self::SITE_ID, 'woocommerce' ) );
		$import = $events->created( $sub, true );
		$live   = $events->created( $sub );
		$this->assertSame( 'import', $import['source']['type'] );
		$this->assertSame( $live['event_id'], $import['event_id'], 'el hub no la cuenta dos veces' );
		$this->assertContract( array( $import, $live ) );

		// Sin WooCommerce Subscriptions los métodos propios no existen: un `WC_Order` simple también arma un sobre válido.
		$plain = $events->created( $this->order( array( 'status' => 'processing' ) ) );
		$this->assertNull( $plain['properties']['next_payment_at'] );
		$this->assertNull( $plain['properties']['billing_period'] );
		$this->assertContract( array( $plain ) );
	}

	/**
	 * El hub anuncia qué versión del contrato entiende.
	 *
	 * @param int $version Versión.
	 */
	private function hub_knows( int $version ): void {
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => $version ) ), false );
		RemoteConfig::reset();
	}

	/**
	 * Cambia el estado como WooCommerce Subscriptions: primero queda guardado y después avisa.
	 *
	 * @param \WC_Subscription $sub Suscripción.
	 * @param string           $to  Estado nuevo.
	 */
	private function change( \WC_Subscription $sub, string $to ): void {
		$from            = $sub->igr_status;
		$sub->igr_status = $to;
		SubscriptionCollector::on_status( $sub, $to, $from );
	}

	public function test_quien_pide_cancelar_pausa_o_reactiva_queda_registrado(): void {
		$this->hub_knows( 22 );
		$sub = $this->subscription( $this->order( array( 'status' => 'processing' ) ) );
		$sub->set_id( $this->order( array( 'status' => 'processing' ) )->get_id() ); // Existe, para guardar la marca de la pausa.

		// Pidió cancelar: sigue activa hasta que acaba lo que ya pagó.
		$sub->igr_dates['cancelled'] = '2026-12-20 15:30:00';
		$this->change( $sub, 'pending-cancel' );
		$asked = $this->events( 'subscription.cancel_requested' );
		$this->assertCount( 1, $asked );
		$this->assertSame( 'pending-cancel', $asked[0]['properties']['status'] );
		$this->assertStringStartsWith( '2026-12-20T15:30:00', $asked[0]['occurred_at'] );
		$this->assertSame( 'ana@example.com', $asked[0]['identity']['email'] );

		// Se arrepintió.
		$this->change( $sub, 'active' );
		$this->assertCount( 1, $this->events( 'subscription.reactivated' ) );

		// La pausó y la volvió a poner.
		$this->change( $sub, 'on-hold' );
		$this->assertCount( 1, $this->events( 'subscription.paused' ) );
		sleep( 1 ); // La clave lleva la hora con segundos.
		$this->change( $sub, 'active' );
		$this->assertCount( 2, $this->events( 'subscription.reactivated' ) );
		$this->assertSame( '', (string) $sub->get_meta( '_igr_paused' ) );
	}

	public function test_esperar_el_cobro_de_una_renovacion_no_es_una_pausa(): void {
		$this->hub_knows( 22 );
		$sub = $this->subscription( $this->order( array( 'status' => 'processing' ) ) );

		// El cobro programado la deja `on-hold` mientras se paga y después `active`.
		$cobro = function () use ( $sub ): void {
			$this->change( $sub, 'on-hold' );
		};
		add_action( 'woocommerce_scheduled_subscription_payment', $cobro );
		do_action( 'woocommerce_scheduled_subscription_payment', self::SUB_ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- el hook de WooCommerce Subscriptions.
		remove_action( 'woocommerce_scheduled_subscription_payment', $cobro );
		$this->change( $sub, 'active' );

		// Un cobro que falló (o una renovación a mano que espera el pago) tampoco.
		$sub->igr_needs_payment = true;
		$this->change( $sub, 'on-hold' );
		$sub->igr_needs_payment = false;
		$this->change( $sub, 'active' );
		$this->assertSame( array(), $this->outbox_raw() );
	}

	public function test_a_un_hub_que_no_conoce_la_pausa_no_se_le_manda(): void {
		$this->hub_knows( 21 );
		$sub = $this->subscription( $this->order( array( 'status' => 'processing' ) ) );
		$this->change( $sub, 'pending-cancel' );
		$this->assertSame( array(), $this->outbox_raw() );
	}

	public function test_un_hook_con_otra_cosa_no_registra_nada_ni_rompe_la_peticion(): void {
		SubscriptionCollector::on_created( null );
		SubscriptionCollector::on_renewed( 'nada', 5 );
		SubscriptionCollector::on_cancelled( new \stdClass() );
		SubscriptionCollector::on_status( new \stdClass(), 'pending-cancel', 'active' );
		$this->assertSame( array(), $this->outbox_raw() );
	}
}
