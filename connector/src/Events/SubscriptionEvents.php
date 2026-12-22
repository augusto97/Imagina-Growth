<?php
/**
 * Sobres de los eventos `subscription.*` (docs/eventos.md §4.2), compartidos por el recolector y la importación.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Events;

use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Money;

/**
 * Una suscripción de WooCommerce Subscriptions es un `WC_Order` (`WC_Subscription`), así que se tipa como tal: el
 * plugin funciona sin WooCommerce Subscriptions y las pruebas usan una clase falsa. Los métodos propios de la
 * suscripción (`get_date`, `get_billing_period`) se llaman solo si existen.
 *
 * `event_id` determinista (docs/api-connector.md §1.1): la suscripción, el evento y el pedido de renovación o la fecha.
 */
final class SubscriptionEvents {

	/**
	 * Constructor.
	 *
	 * @param EventFactory $factory Fábrica.
	 */
	public function __construct( private readonly EventFactory $factory ) {}

	/**
	 * `subscription.created` (también en la importación, con la misma clave: el hub no lo duplica).
	 *
	 * @param \WC_Order $subscription Suscripción.
	 * @param bool      $import       Importación histórica.
	 * @return array<string, mixed>
	 */
	public function created( \WC_Order $subscription, bool $import = false ): array {
		return $this->make( 'created', $subscription, self::properties( $subscription ), $subscription->get_date_created(), 'subscription:' . $subscription->get_id() . ':created', $import );
	}

	/**
	 * `subscription.renewed`: se pagó un pedido de renovación.
	 *
	 * @param \WC_Order      $subscription Suscripción.
	 * @param \WC_Order|null $renewal      Pedido de renovación.
	 * @return array<string, mixed>
	 */
	public function renewed( \WC_Order $subscription, ?\WC_Order $renewal ): array {
		$props                     = self::properties( $subscription );
		$props['renewal_order_id'] = null !== $renewal ? (string) $renewal->get_id() : null;
		$when                      = null !== $renewal ? ( $renewal->get_date_paid() ?? $renewal->get_date_created() ) : null;
		return $this->make( 'renewed', $subscription, $props, $when, self::key( $subscription, 'renewed', $renewal ), false );
	}

	/**
	 * `subscription.renewal_failed`: el cobro de la renovación falló. `pay_url` es el enlace para pagarla a mano.
	 *
	 * @param \WC_Order      $subscription Suscripción.
	 * @param \WC_Order|null $renewal      Pedido de renovación.
	 * @return array<string, mixed>
	 */
	public function renewal_failed( \WC_Order $subscription, ?\WC_Order $renewal ): array {
		$props                     = self::properties( $subscription );
		$props['renewal_order_id'] = null !== $renewal ? (string) $renewal->get_id() : null;
		$props['pay_url']          = self::pay_url( $renewal );
		return $this->make( 'renewal_failed', $subscription, $props, null, self::key( $subscription, 'renewal_failed', $renewal ), false );
	}

	/**
	 * `subscription.cancelled` o `subscription.expired`.
	 *
	 * @param \WC_Order $subscription Suscripción.
	 * @param string    $kind         `cancelled` o `expired`.
	 * @return array<string, mixed>
	 */
	public function ended( \WC_Order $subscription, string $kind ): array {
		$date = self::date( $subscription, 'cancelled' === $kind ? 'cancelled' : 'end' );
		$when = null !== $date ? $date . ' UTC' : null;
		$key  = 'subscription:' . $subscription->get_id() . ':' . $kind . ':' . ( $date ?? gmdate( 'Y-m-d' ) );
		return $this->make( $kind, $subscription, self::properties( $subscription ), $when, $key, false );
	}

	/**
	 * `subscription.cancel_requested`, `.paused` o `.reactivated` (v22). Puede pausarse y reactivarse varias veces en el
	 * día: la clave lleva la hora.
	 *
	 * @param \WC_Order $subscription Suscripción.
	 * @param string    $kind         `cancel_requested`, `paused` o `reactivated`.
	 * @return array<string, mixed>
	 */
	public function changed( \WC_Order $subscription, string $kind ): array {
		$date = 'cancel_requested' === $kind ? self::date( $subscription, 'cancelled' ) : null; // Cuándo pidió cancelar.
		$when = $date ?? gmdate( 'Y-m-d H:i:s' );
		return $this->make( $kind, $subscription, self::properties( $subscription ), $when . ' UTC', 'subscription:' . $subscription->get_id() . ':' . $kind . ':' . $when, false );
	}

	/**
	 * Propiedades comunes (esquemas `subscription.*`).
	 *
	 * @param \WC_Order $subscription Suscripción.
	 * @return array<string, mixed>
	 */
	public static function properties( \WC_Order $subscription ): array {
		$next     = self::date( $subscription, 'next_payment' );
		$period   = method_exists( $subscription, 'get_billing_period' ) ? (string) $subscription->get_billing_period() : '';
		$customer = (int) $subscription->get_customer_id();
		$parent   = (int) $subscription->get_parent_id();
		return array(
			'subscription_id' => (string) $subscription->get_id(),
			'status'          => mb_substr( (string) $subscription->get_status(), 0, 40 ),
			'next_payment_at' => null !== $next ? Dates::iso( $next . ' UTC' ) : null,
			'total'           => Money::format( $subscription->get_total() ),
			'currency'        => (string) $subscription->get_currency(),
			'billing_period'  => '' !== $period ? mb_substr( $period, 0, 20 ) : null,
			'customer_ref'    => $customer > 0 ? 'wc:' . $customer : null,
			'parent_order_id' => $parent > 0 ? (string) $parent : null,
		);
	}

	/**
	 * Enlace para pagar la renovación a mano: solo si el pedido necesita pago y el enlace es https.
	 *
	 * @param \WC_Order|null $renewal Pedido de renovación.
	 */
	public static function pay_url( ?\WC_Order $renewal ): ?string {
		if ( null === $renewal || ! $renewal->needs_payment() ) {
			return null;
		}
		$url = (string) $renewal->get_checkout_payment_url();
		return str_starts_with( $url, 'https://' ) && strlen( $url ) <= 2048 ? $url : null;
	}

	/**
	 * Arma el sobre: la identidad del comprador (cuenta, correo y teléfono de facturación, como los pedidos) y el
	 * contexto mínimo (moneda e idioma; nada del navegador: la renovación no la hace una visita).
	 *
	 * @param string               $kind         Parte final del evento.
	 * @param \WC_Order            $subscription Suscripción.
	 * @param array<string, mixed> $props        Propiedades.
	 * @param mixed                $when         Fecha del evento (null: ahora).
	 * @param string               $key          Clave del `event_id`.
	 * @param bool                 $import       Importación histórica.
	 * @return array<string, mixed>
	 */
	private function make( string $kind, \WC_Order $subscription, array $props, mixed $when, string $key, bool $import ): array {
		$identity = array_intersect_key( OrderEvents::identity( $subscription ), array_flip( array( 'customer_ref', 'email', 'phone' ) ) );
		$context  = array( 'currency' => (string) $subscription->get_currency() );
		$locale   = (string) get_locale();
		if ( 1 === preg_match( '/^[a-z]{2}([-_][A-Za-z]{2})?$/', $locale ) ) {
			$context['locale'] = $locale;
		}
		return $this->factory->make(
			'subscription.' . $kind,
			$props,
			array(
				'type'        => $import ? 'import' : 'server',
				'occurred_at' => $when instanceof \DateTimeInterface || is_string( $when ) || is_int( $when ) ? $when : null,
				'key'         => $key,
				'identity'    => $identity,
				'context'     => $context,
			)
		);
	}

	/**
	 * Clave determinista con el pedido de renovación o, sin él, la fecha (UTC).
	 *
	 * @param \WC_Order      $subscription Suscripción.
	 * @param string         $kind         Evento.
	 * @param \WC_Order|null $renewal      Pedido de renovación.
	 */
	private static function key( \WC_Order $subscription, string $kind, ?\WC_Order $renewal ): string {
		$suffix = null !== $renewal && $renewal->get_id() > 0 ? 'order:' . $renewal->get_id() : gmdate( 'Y-m-d' );
		return 'subscription:' . $subscription->get_id() . ':' . $kind . ':' . $suffix;
	}

	/**
	 * Una fecha de la suscripción (`next_payment`, `cancelled`, `end`) en UTC `Y-m-d H:i:s`, o null.
	 *
	 * @param \WC_Order $subscription Suscripción.
	 * @param string    $type         Tipo de fecha.
	 */
	private static function date( \WC_Order $subscription, string $type ): ?string {
		if ( ! method_exists( $subscription, 'get_date' ) ) {
			return null;
		}
		$value = $subscription->get_date( $type, 'gmt' );
		return is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) && ! str_starts_with( $value, '0000' ) ? $value : null;
	}
}
