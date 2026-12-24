<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Orders;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Commerce\Projectors\OrderProjector;
use App\Domain\Commerce\Shipping\ShipmentFacts;
use App\Domain\Commerce\Shipping\ShipmentStatus;
use App\Domain\Commerce\Shipping\ShippingSettings;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\SiteOrderOptions;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Cómo está un pedido en un momento (0.87.0, docs/diseno/agente-pregunta-equipo.md §3), con lo que contesta la tienda (`order.status`)
 * o con lo que el plugin ya mandó al hub. Con el de cuando el agente prometió avisar (`seen`) y el de ahora se sabe si hay novedad
 * (`news`).
 */
final class OrderState
{
    /** Qué tan lejos va un envío. Con varias guías cuenta la que más avanzó. */
    private const RANK = ['created' => 0, 'shipped' => 1, 'in_transit' => 2, 'exception' => 3, 'out_for_delivery' => 4, 'delivered' => 5, 'returned' => 6, 'canceled' => 6];

    /** Un pedido que ya no va a cambiar: es novedad para cualquiera que espere algo de él. */
    private const CLOSED = ['cancelled' => 'cancelled', 'refunded' => 'refunded', 'failed' => 'failed', 'trash' => 'gone'];

    /** @param list<string> $guides los números de todas sus guías (`OrderShipment::keyOf`) */
    public function __construct(
        public readonly string $number,
        public readonly string $status,
        public readonly string $label,
        public readonly bool $paid,
        public readonly ?string $shipment = null,
        public readonly array $guides = [],
        public readonly ?string $carrier = null,
        public readonly ?string $guide = null,
        public readonly ?string $page = null,
        public readonly ?string $detail = null,
    ) {}

    /**
     * Lo que contestó la tienda, con lo que el hub sabe del envío (la página para seguirlo y la novedad de la transportadora).
     *
     * @param  array<string, mixed>  $data  la respuesta de `order.status`
     * @param  Order|null  $order  el del hub, si ya llegó: dice si es contra entrega
     * @param  array<string, mixed>|null  $facts  su envío en el hub (`ShipmentFacts::forOrderNumber`)
     */
    public static function fromStore(Workspace $workspace, Site $site, string $number, array $data, ?Order $order, ?array $facts): self
    {
        $status = self::slug((string) ($data['status'] ?? ''));
        $label = is_string($data['status_label'] ?? null) && trim($data['status_label']) !== '' ? trim($data['status_label']) : SiteOrderOptions::label($site, $status);
        $rows = [];
        foreach (is_array($data['tracking'] ?? null) ? $data['tracking'] : [] as $row) {
            if (is_array($row)) {
                $shipped = is_string($row['status'] ?? null) && ShipmentStatus::valid($row['status']) ? $row['status'] : 'shipped';
                $rows[] = ['status' => $shipped, 'carrier' => self::text($row['provider'] ?? null), 'guide' => self::text($row['number'] ?? null), 'page' => self::text($row['url'] ?? null), 'detail' => null];
            }
        }
        if ($facts !== null) {
            $rows[] = self::row($facts);
        }

        return self::of($workspace, $number, $status, $label, app(OrderProjector::class)->isPaid($site, $status, $order?->is_cod === true), $rows);
    }

    /**
     * Lo que el plugin ya mandó al hub desde que se prometió. Lo que no haya cambiado sigue como estaba.
     *
     * @param  array<string, mixed>  $seen  cómo estaba al prometerlo
     * @param  Order|null  $order  el pedido, si llegó otra vez después de la promesa
     * @param  iterable<OrderShipment>  $shipments  los envíos que cambiaron después de la promesa, del más viejo al más nuevo
     */
    public static function fromHub(Workspace $workspace, Site $site, string $number, array $seen, ?Order $order, iterable $shipments): self
    {
        $rows = is_string($seen['shipment'] ?? null) ? [['status' => $seen['shipment'], 'carrier' => null, 'guide' => null, 'page' => null, 'detail' => null]] : [];
        foreach ($shipments as $shipment) {
            $rows[] = self::row(ShipmentFacts::of($shipment));
        }
        $status = self::slug($order !== null ? $order->status : (string) ($seen['status'] ?? ''));

        return self::of($workspace, $number, $status, SiteOrderOptions::label($site, $status), $order !== null ? $order->is_paid : ($seen['paid'] ?? false) === true, $rows);
    }

    /**
     * La novedad para quien espera eso, o null si sigue igual. Que salga, que llegue o que le pase algo al envío es novedad para
     * todos; también que el pedido se cancele, se reembolse o no se pueda cobrar.
     *
     * @param  string  $waitingFor  shipment | payment | status
     * @param  array<string, mixed>  $seen  cómo estaba al prometerlo
     * @return string|null el tipo de novedad (`OrderNews`)
     */
    public function news(string $waitingFor, array $seen): ?string
    {
        $before = (string) ($seen['status'] ?? '');
        if (isset(self::CLOSED[$this->status])) {
            return $this->status !== $before ? self::CLOSED[$this->status] : null;
        }
        $stage = self::stage($this->shipment);
        if ($stage !== null && $stage !== self::stage(is_string($seen['shipment'] ?? null) ? $seen['shipment'] : null)) {
            return $stage;
        }
        if (array_diff($this->guides, (array) ($seen['guides'] ?? [])) !== []) {
            return $stage === OrderNews::SHIPPED ? OrderNews::SHIPPED : OrderNews::GUIDE; // otro paquete
        }
        if ($waitingFor !== 'shipment' && $this->paid && ($seen['paid'] ?? false) !== true) {
            return OrderNews::PAID;
        }

        return match ($waitingFor) {
            'status' => $this->status !== $before ? OrderNews::STATUS : null,
            // La tienda lo completó sin decir nada del envío: se cuenta tal cual, sin decir que ya salió.
            'shipment' => $this->status === 'completed' && $before !== 'completed' ? OrderNews::STATUS : null,
            default => null,
        };
    }

    /** Lo que esa persona espera ya pasó, o ese pedido ya no va a cambiar: qué hay que decirle, sin prometerle nada. */
    public function already(string $waitingFor): ?string
    {
        return self::CLOSED[$this->status] ?? match (true) {
            $waitingFor === 'payment' => $this->paid ? OrderNews::PAID : null,
            in_array($this->shipment, ['delivered', 'returned', 'canceled'], true) => self::stage($this->shipment),
            default => null,
        };
    }

    /** ¿Este texto lo nombra por su número? */
    public function named(string $text): bool
    {
        return preg_match('/(?<![0-9a-z])'.preg_quote(Str::lower(Str::ascii($this->number)), '/').'(?![0-9a-z])/', Str::lower(Str::ascii($text))) === 1;
    }

    /** @return array{status: string, paid: bool, shipment: string|null, guides: list<string>} lo que se guarda al prometer */
    public function seen(): array
    {
        return ['status' => $this->status, 'paid' => $this->paid, 'shipment' => $this->shipment, 'guides' => $this->guides];
    }

    /** @return array<string, mixed> completo, para contarlo después (`fromArray`) */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $text = fn (string $key): ?string => self::text($data[$key] ?? null);

        return new self((string) ($data['number'] ?? ''), (string) ($data['status'] ?? ''), (string) ($data['label'] ?? ''), ($data['paid'] ?? false) === true, $text('shipment'),
            array_values(array_map('strval', (array) ($data['guides'] ?? []))), $text('carrier'), $text('guide'), $text('page'), $text('detail'));
    }

    /** @param list<array{status: string, carrier: string|null, guide: string|null, page: string|null, detail: string|null}> $rows */
    private static function of(Workspace $workspace, string $number, string $status, string $label, bool $paid, array $rows): self
    {
        // Sin guía, el estado del pedido también puede decir que ya salió (los de los plugins de envío).
        $said = ShippingSettings::fromOrderStatus($workspace, $status);
        if ($said !== null) {
            $rows[] = ['status' => $said, 'carrier' => null, 'guide' => null, 'page' => null, 'detail' => null];
        }
        $rank = fn (array $row): int => self::RANK[$row['status']] ?? 0;
        $top = null;
        foreach ($rows as $row) {
            if ($top === null || $rank($row) > $rank($top)) {
                $top = $row;
            }
        }
        // El estado sale del que más avanzó; la guía, la transportadora y la página, del que las tenga (la del hub va al final y manda).
        $with = array_values(array_filter($rows, fn (array $row): bool => $row['guide'] !== null));
        $guide = $with !== [] ? $with[count($with) - 1] : null;
        $keys = array_values(array_unique(array_filter(array_map(fn (array $row): ?string => OrderShipment::keyOf($row['guide']), $rows))));

        // El estado lo nombra la tienda y la novedad la escribe la transportadora: son datos, nunca órdenes (`UntrustedText`).
        $detail = UntrustedText::line((string) ($top['detail'] ?? ''), 300);

        return new self($number, $status, UntrustedText::line($label, 120), $paid, $top['status'] ?? null, $keys, $guide['carrier'] ?? null, $guide['guide'] ?? null, $guide['page'] ?? null, $detail !== '' ? $detail : null);
    }

    /**
     * @param  array<string, mixed>  $facts  (`ShipmentFacts`)
     * @return array{status: string, carrier: string|null, guide: string|null, page: string|null, detail: string|null}
     */
    private static function row(array $facts): array
    {
        return ['status' => (string) $facts['status'], 'carrier' => self::text($facts['carrier']), 'guide' => self::text($facts['tracking_number']), 'page' => self::text($facts['tracking_page']), 'detail' => self::text($facts['detail'])];
    }

    /** Lo que se cuenta de un envío: «en camino» es la primera vez que sale; una guía recién creada todavía no salió. */
    public static function stage(?string $shipment): ?string
    {
        return match ($shipment) {
            null, 'created' => null,
            'returned' => OrderNews::RETURNED,
            'canceled' => OrderNews::SHIPPING_CANCELED,
            default => ShipmentStatus::notifyAs($shipment),
        };
    }

    private static function slug(string $status): string
    {
        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
