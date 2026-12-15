<?php
/**
 * Sobre del evento `shipment.updated` (docs/eventos.md §4.2, plugin 0.1.17, hub 0.49.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Events;

/**
 * Una guía de un pedido apareció o cambió de estado. El `event_id` es determinista por pedido, guía, estado y detalle
 * (docs/api-connector.md §1.1): guardar el pedido otra vez no duplica nada en el hub.
 */
final class ShipmentEvents {

	/**
	 * Constructor.
	 *
	 * @param EventFactory $factory Fábrica.
	 */
	public function __construct( private readonly EventFactory $factory ) {}

	/**
	 * `shipment.updated`.
	 *
	 * @param \WC_Order                                                                                   $order Pedido.
	 * @param array{number: string, carrier: string, url: string, source: string, status: string, detail: string} $item  Guía de `Shipping::trackings()`.
	 * @return array<string, mixed>
	 */
	public function updated( \WC_Order $order, array $item ): array {
		$identity = array_intersect_key( OrderEvents::identity( $order ), array_flip( array( 'customer_ref', 'email', 'phone' ) ) );
		$number   = (string) $order->get_order_number();
		return $this->factory->make(
			'shipment.updated',
			array(
				'order_id'        => (string) $order->get_id(),
				'number'          => '' !== $number ? mb_substr( $number, 0, 64 ) : null,
				'tracking_number' => $item['number'],
				'carrier'         => '' !== $item['carrier'] ? $item['carrier'] : null,
				'tracking_url'    => '' !== $item['url'] ? $item['url'] : null,
				'status'          => $item['status'],
				'detail'          => '' !== $item['detail'] ? $item['detail'] : null,
				'source'          => $item['source'],
			),
			array(
				'key'      => 'order:' . $order->get_id() . ':shipment:' . substr( hash( 'sha256', strtoupper( $item['number'] ) . '|' . $item['status'] . '|' . $item['detail'] ), 0, 24 ),
				'identity' => $identity,
				'context'  => array( 'currency' => (string) $order->get_currency() ),
			)
		);
	}
}
