<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Insights\Detectors;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Queries\SellStatus;
use App\Domain\Intelligence\Insights\Detector;
use App\Domain\Intelligence\Insights\InsightCandidate;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Insights\Support\Assumptions;
use App\Domain\Intelligence\Insights\Support\Impact;
use App\Domain\Intelligence\Insights\Support\Term;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * #27 Enlaces de pago o carritos enviados por el chat sin pagar (0.29.0, R7): de los enlaces para comprar o pagar que
 * salieron por la bandeja o la IA en los últimos 14 días (hasta ayer, para dar tiempo), cuántos siguen sin pagar según
 * `SellStatus` (ni atribuidos, ni el pedido pendiente pagado, ni otra compra de la persona después). Dinero en juego =
 * enlaces sin pagar × recuperación con un seguimiento (supuesto editable) × la venta promedio del chat (redonda).
 */
final class ChatLinksUnpaidDetector implements Detector
{
    private const MIN_LINKS = 5;

    private const MIN_UNPAID = 3;

    /** Tope de mensajes que se revisan por noche (el `payload` va cifrado: se lee en PHP). */
    private const MAX_SCANNED = 5000;

    public function __construct(private readonly ChatSignals $chats, private readonly Assumptions $assumptions) {}

    public function key(): string
    {
        return 'chat_links_unpaid';
    }

    public function detect(Workspace $workspace, CarbonImmutable $now): array
    {
        $from = $now->subDays(14);
        $to = $now->subDay();
        $links = [];
        $scanned = 0;
        $query = Message::query()->where('direction', 'out')->where('source_type', 'inbox')->whereNotNull('conversation_id')
            ->where('created_at', '>=', $from->utc())->where('created_at', '<', $to->utc())
            ->select(['id', 'contact_id', 'conversation_id', 'direction', 'payload', 'created_at']);
        ContactRelationship::onlyBusiness($query);
        foreach ($query->lazyById(500) as $message) {
            if (++$scanned > self::MAX_SCANNED) {
                break;
            }
            $sell = ((array) $message->payload)['sell'] ?? null;
            if (is_array($sell) && ($sell['kind'] ?? null) !== 'quote') { // una cotización espera un sí, no un pago (0.92.0)
                $links[$message->id] = $message;
            }
        }
        if (count($links) < self::MIN_LINKS) {
            return [];
        }
        $status = SellStatus::forMessages(collect(array_values($links)));
        $paidAfter = Order::query()->whereIn('contact_id', array_values(array_unique(array_map(fn (Message $m) => (string) $m->contact_id, $links))))
            ->where('is_paid', true)->where('paid_at', '>=', $from->utc())->get(['contact_id', 'paid_at'])
            ->filter(fn (Order $o) => $o->paid_at !== null)
            ->groupBy('contact_id')->map(fn ($orders) => $orders->map(fn (Order $o) => CarbonImmutable::parse($o->paid_at))->all());
        $unpaid = 0;
        $opened = 0;
        $chats = [];
        foreach ($links as $id => $m) {
            $state = $status[$id]['status'] ?? 'sent';
            // La consulta ya filtra por `created_at` dentro del periodo; sin hora, cuenta desde el inicio del periodo.
            $sentAt = $m->created_at !== null ? CarbonImmutable::instance($m->created_at) : $from;
            $paidLater = array_filter($paidAfter[(string) $m->contact_id] ?? [], fn (CarbonImmutable $at) => $at->greaterThanOrEqualTo($sentAt)) !== [];
            if ($state === 'paid' || $paidLater) {
                continue;
            }
            $unpaid++;
            $opened += $state === 'opened' ? 1 : 0;
            $chats[(string) $m->conversation_id] = true;
        }
        if ($unpaid < self::MIN_UNPAID) {
            return [];
        }
        $sales = $this->chats->salesByContact($workspace, $now->subDays(90), $now);
        $amounts = [];
        foreach ($sales as $list) {
            foreach ($list as $sale) {
                $amounts[] = $sale['amount'];
            }
        }
        $average = $amounts === [] ? 0.0 : ChatSignals::round(array_sum($amounts) / count($amounts));
        $rate = $this->assumptions->value('chat_link_recovery_rate');
        $formula = $average > 0 ? Impact::of(
            new Term(__('enlaces de pago o carritos sin pagar'), $unpaid, 'count'),
            new Term(__('que se recuperan con un seguimiento'), $rate, 'rate', 'chat_link_recovery_rate'),
            new Term(__('de venta promedio en el chat (redondo)'), $average, 'money'),
        ) : null;

        return [new InsightCandidate(
            fingerprint: 'week',
            severity: $unpaid >= 10 ? 'warning' : 'opportunity',
            title: __(':unpaid de :total enlaces de pago o carritos que mandaste por el chat siguen sin pagar', ['unpaid' => Money::number($unpaid), 'total' => Money::number(count($links))]),
            facts: ['links_sent' => count($links), 'unpaid' => $unpaid, 'opened_unpaid' => $opened, 'unpaid_chats' => count($chats),
                'avg_chat_sale' => $average, 'chat_link_recovery_rate' => $rate, 'window_days' => 14],
            assumptions: $formula !== null ? [__('Estimación: :formula. No es una promesa: ajusta el supuesto con tu experiencia.', ['formula' => $formula->text($workspace->currency)])] : [],
            action: ['label' => __('Ver los chats y hacer seguimiento'), 'to' => 'bandeja', 'kind' => 'link'],
            periodStart: $from->toDateString(),
            periodEnd: $to->toDateString(),
            formula: $formula,
            magnitude: (float) $unpaid,
        )];
    }
}
