<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Tools;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Messaging\Models\WebChatCheck;
use App\Domain\Messaging\WebChat\Verify\ChatIdentity;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Queries\SiteOrderOptions;
use App\Domain\Sites\Support\SiteCommandRejected;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * `get_order_status` en el chat de la web con «Comprobar quién es» prendido (0.90.0): los pedidos de quien lo comprobó, por su número o
 * el último. El correo y el teléfono ya no se piden: no prueban nada. Mientras falta comprobarlo, `IdentityGate` no la deja correr.
 *
 * Un pedido que el sistema ya tiene como suyo se consulta en la tienda con los datos de su ficha. Uno que no, solo con el correo o el
 * WhatsApp que comprobó: en la ficha puede haber un teléfono que escribió otra persona.
 */
final class OwnOrders
{
    private const TIMEOUT = 8;

    /** Cuántos se le dicen cuando no da el número. */
    private const LATEST = 5;

    public function __construct(private readonly SendSiteCommand $command) {}

    public function tool(AgentRun $run, string $shipmentHint): AiTool
    {
        return new AiTool('get_order_status',
            'Los pedidos de la persona de este chat (solo los suyos): el que diga por su número o, si no lo sabe, el último y los demás que tiene.'.$shipmentHint,
            ['type' => 'object', 'properties' => (object) ['order_number' => ['type' => ['string', 'null'], 'description' => 'Número del pedido, p. ej. 10683. null si no lo dijo: trae el último']],
                'required' => ['order_number'], 'additionalProperties' => false],
            function (array $in) use ($run): array {
                $site = $run->site ?? throw new RuntimeException('No hay una tienda conectada.');
                $contact = $run->contact;
                if ($contact === null || ! $run->knowsWho()) {
                    return ['found' => false, 'message' => 'No puedo verificar pedidos desde este chat.'];
                }
                $number = preg_replace('/[^0-9A-Za-z\-]/', '', (string) ($in['order_number'] ?? '')) ?? '';
                if ($number !== '') {
                    $order = self::mine($site, $contact)->where(fn (Builder $q) => $q->where('number', $number)->orWhere('external_id', $number))
                        ->orderByRaw('number = ? desc', [$number])->latest('created_at')->first();

                    return $this->look($run, $site, $contact, $number, $order);
                }
                $orders = self::mine($site, $contact)->latest('created_at')->latest('id')->limit(self::LATEST)->get();
                $last = $orders->first();
                if ($last === null) {
                    return ['found' => false, 'message' => ($run->conversation?->isMail() === true ? 'No tiene pedidos con este correo.' : 'No tiene pedidos con el correo o el WhatsApp que comprobó.').' Si sabe el número, pídeselo; si compró con otros datos, le ayuda una persona.'];
                }

                return $this->look($run, $site, $contact, self::number($last), $last)
                    + ($orders->count() > 1 ? ['others' => $orders->skip(1)->map(fn (Order $o): array => self::facts($site, $o))->values()->all()] : []);
            });
    }

    /**
     * Lo que dice la tienda ahora. Si el pedido es suyo y la tienda no lo encuentra con esos datos (lo hizo con otro correo), lo que ya
     * sabe el sistema.
     *
     * @return array<string, mixed>
     */
    private function look(AgentRun $run, Site $site, Contact $contact, string $number, ?Order $order): array
    {
        $extra = fn (): array => AgentToolbox::payUrl($run, $site->id, $number) + AgentToolbox::shipment($run, $site->id, $number);
        $who = $order !== null ? array_filter(['email' => $contact->email, 'phone' => $contact->phone]) : self::proven($run, $contact);
        $missing = 'No tiene un pedido con ese número. Si lo hizo con otro correo o con otro teléfono, le ayuda una persona.';
        if ($who === []) {
            return $order !== null ? ['found' => true] + self::facts($site, $order) + $extra() : ['found' => false, 'order_number' => $number, 'message' => $missing];
        }
        try {
            $data = $this->command->handle($site, 'order.status', ['number' => $number] + $who, timeout: self::TIMEOUT);
        } catch (RuntimeException $e) {
            return $order !== null && $e instanceof SiteCommandRejected && $e->errorCode === 'not_found'
                ? ['found' => true] + self::facts($site, $order) + $extra()
                : AgentToolbox::orderNotRead($run, $number, $e, $missing);
        }

        return ['found' => true, 'order_number' => $number] + array_intersect_key($data, array_flip(['status', 'status_label', 'total', 'currency', 'created_at', 'tracking'])) + $extra();
    }

    /** @return Builder<Order> */
    private static function mine(Site $site, Contact $contact): Builder
    {
        return Order::query()->where('site_id', $site->id)->whereIn('contact_id', ExportContactData::contactIds($contact))->where('status', '<>', 'trash');
    }

    /**
     * El correo o el WhatsApp que comprobó, si todavía es el de su ficha.
     *
     * @return array{email?: string, phone?: string}
     */
    private static function proven(AgentRun $run, Contact $contact): array
    {
        // En un correo comprobado (0.96.0) lo que se sabe es que es el dueño de esa dirección.
        if ($run->conversation?->isMail() === true) {
            return $run->knowsWho() && is_string($contact->email) && $contact->email !== '' ? ['email' => $contact->email] : [];
        }
        $check = $run->conversation !== null ? ChatIdentity::proof($run->conversation) : null;

        return match (true) {
            $check === null || $check->to_bidx === null => [],
            $check->channel === WebChatCheck::EMAIL && $contact->email !== null && $contact->email_bidx === $check->to_bidx => ['email' => $contact->email],
            $check->channel === WebChatCheck::WHATSAPP && $contact->phone !== null && $contact->phone_bidx === $check->to_bidx => ['phone' => $contact->phone],
            default => [],
        };
    }

    /** @return array{order_number: string, status: string, status_label: string, total: string, currency: string|null, created_at: string|null} */
    private static function facts(Site $site, Order $order): array
    {
        return ['order_number' => self::number($order), 'status' => $order->status, 'status_label' => SiteOrderOptions::label($site, preg_replace('/^wc-/', '', $order->status) ?? $order->status),
            'total' => (string) $order->total, 'currency' => $order->currency, 'created_at' => $order->created_at?->toIso8601String()];
    }

    /** El número que ve el cliente. */
    private static function number(Order $order): string
    {
        return (string) ($order->number ?: $order->external_id);
    }
}
