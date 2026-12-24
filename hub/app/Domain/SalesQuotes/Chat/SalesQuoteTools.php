<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Chat;

use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Page\QuotePayment;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLink;
use App\Domain\SalesQuotes\Totals\QuoteTotals;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * El agente cotiza (0.92.0, docs/diseno/venta-en-el-chat.md §2.5):
 *
 * - `prepare_quote`: arma la cotización de varias cosas. La IA dice qué y cuánto; los precios los pone `QuoteOrder` con el catálogo y la
 *   agenda. Es algo que compromete al negocio y lleva su permiso (`OwnThings::QUOTE`, apagado hasta que alguien lo elija): la aprueba el
 *   equipo, la confirma el cliente o sale sola hasta el valor que se puso.
 * - **Siempre la ve el equipo**, diga lo que diga el permiso, si a algo le falta el precio, si no hay, si pasa de ese valor o si la persona
 *   pidió algo especial (un descuento, otra fecha): eso va en `note`, que solo lee el equipo.
 * - Si la persona cambia de opinión sobre una de la IA que sigue abierta, se cambia esa: el mismo enlace. Una que hizo alguien del equipo no
 *   la toca.
 * - `my_quotes`: las de **esa** persona, con los datos de verdad. En el chat de la web, solo las que se mandaron en ese mismo chat.
 *
 * El borrador queda hecho desde que se pide: si el equipo no contesta a tiempo y el chat pasa a una persona, ya la tiene lista.
 *
 * @phpstan-import-type Row from QuoteOrder
 */
final class SalesQuoteTools
{
    public const PREPARE = 'prepare_quote';

    public const MINE = 'my_quotes';

    /** Las que caben en una respuesta, las últimas primero. */
    private const MAX_MINE = 5;

    private const BY_TEAM = 'La hizo una persona del equipo: no la cambies tú ni prometas el cambio. Pregúntale al equipo o pásale el chat con lo que la persona quiere cambiar.';

    public function __construct(private readonly ActionTools $actions, private readonly QuoteDesk $desk, private readonly QuotePayment $payment) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        return [...($this->prepares($run) ? [$this->prepareTool($run)] : []), ...(SalesQuote::query()->whereNotNull('number')->exists() ? [$this->mineTool($run)] : [])];
    }

    /** Cuando la IA atiende sola, con alguien a quién cotizarle y si el negocio lo prendió. */
    private function prepares(AgentRun $run): bool
    {
        return $run->organizing && ($run->isTest || ($run->conversation !== null && $run->contact !== null)) && OwnThings::mode($run->settings, OwnThings::QUOTE) !== OwnThings::OFF;
    }

    private function prepareTool(AgentRun $run): AiTool
    {
        $line = ['product_id' => ['type' => ['string', 'null'], 'description' => 'El product_id de search_products'], 'variation_id' => ['type' => ['string', 'null'], 'description' => 'La opción que eligió, si el producto tiene variaciones'],
            'service_id' => ['type' => ['string', 'null'], 'description' => 'El service_id de list_booking_services, si es un servicio de la agenda'],
            'name' => ['type' => ['string', 'null'], 'description' => 'Qué es, corto y sin precio. Solo si no está en el catálogo ni en la agenda: el precio lo pone el equipo'], 'quantity' => ['type' => 'number', 'description' => 'Cuánto quiere']];

        return new AiTool(self::PREPARE, 'Arma una cotización formal: un enlace con lo que lleva, el total y hasta cuándo vale, donde la persona la acepta. Úsala cuando pide una cotización, un presupuesto o el precio de varias cosas juntas y ya sabes cuáles y cuántas. '
            .'Para el precio de una sola cosa contesta con el precio. Los precios los pone el sistema y no se negocian aquí. Si después cambia algo (otra cantidad, algo más o algo menos), vuelve a usarla con la lista completa.'.self::asks(OwnThings::mode($run->settings, OwnThings::QUOTE)),
            self::schema(['lines' => ['type' => 'array', 'items' => self::schema($line), 'description' => 'Todo lo que lleva, completo'],
                'note' => ['type' => ['string', 'null'], 'description' => 'Lo especial que pidió para esta cotización, con sus palabras: un descuento, una entrega, una medida. Solo lo lee el equipo, que decide. null si no pidió nada especial']]),
            fn (array $in): array => $this->prepare($run, $in));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function prepare(AgentRun $run, array $in): array
    {
        $run->quote = null; // si en el mismo turno la vuelve a armar, vale la última
        [$rows, $missing] = QuoteOrder::rows($run->workspace, $run->site, (array) ($in['lines'] ?? []));
        if ($missing !== null) {
            return $missing;
        }
        $note = UntrustedText::line(is_scalar($in['note'] ?? null) ? (string) $in['note'] : '', 300);
        $was = self::revised($run, $rows);
        if ($was !== null && $note === '' && QuoteOrder::same($was, $rows)) {
            $run->requiredLink = QuoteLink::url($run->workspace, $was);

            return ['ok' => true, 'already_sent' => true] + $this->facts($run->workspace, $was) + ['note' => 'Es la que ya tiene y sigue abierta: compártele otra vez el enlace con el total y hasta cuándo vale.'];
        }
        if ($was !== null && $was->created_via !== 'ai') {
            return ['ok' => false, 'quote' => $was->number, 'note' => self::BY_TEAM];
        }
        $order = QuoteOrder::of($run->workspace, $rows, $was);
        $totals = $order->input->totals($order->currency);
        if (BigDecimal::of($totals->total)->isGreaterThan(QuoteTotals::MAX_TOTAL)) {
            return ['ok' => false, 'note' => 'El total es más de lo que se puede cotizar por aquí. Revisa con la persona las cantidades; si están bien, pásala al equipo (needs_person).'];
        }
        $mode = OwnThings::mode($run->settings, OwnThings::QUOTE);
        $review = [...$order->review, ...($mode !== 'team' ? self::overLimit($run, $order) : [])];
        $permission = $totals->missing > 0 || $review !== [] || $note !== '' ? 'team' : $mode;
        $key = self::key($run, $rows, $was);
        if ($permission === 'team' && ($waiting = self::otherWaiting($run, $order)) !== null) {
            // Espera una sola por chat y la nueva reemplaza a la de antes: sin nada en común, lo primero se perdería.
            return ['ok' => false, 'waiting' => $waiting, 'note' => 'El equipo ya está revisando otra cotización para esta persona (waiting). Van juntas: usa otra vez prepare_quote con todo, lo de antes y lo nuevo. Si ya no quiere lo de antes, retíralo primero con withdraw_request.'];
        }
        if ($permission === 'alone' && ! $run->isTest) {
            return $this->ready($run, $order, $was, $key);
        }
        $said = $this->actions->own($run, OwnThings::action(OwnThings::QUOTE, $permission), QuoteRunner::data($order, $key, $was, $note !== '' ? $note : null, $review));
        // Lo tiene que ver una persona, ahora o cuando el chat le llegue: la encuentra hecha.
        if ($was === null && ! $run->isTest && (($said['asked'] ?? $said['handoff'] ?? false) === true)) {
            $this->draft($run, $order, $key);
        }

        return $said;
    }

    /**
     * Sale con esta respuesta: queda en borrador y se da por mandada justo antes (`ReadyQuote`).
     *
     * @return array<string, mixed>
     */
    private function ready(AgentRun $run, QuoteOrder $order, ?SalesQuote $was, string $key): array
    {
        $quote = $was ?? $this->draft($run, $order, $key);
        if ($quote === null || $run->conversation === null) {
            return ['ok' => false, 'note' => 'No se pudo armar: pásale el chat a una persona del equipo para que la haga (needs_person).'];
        }
        $url = QuoteLink::url($run->workspace, $quote);
        $run->quote = new ReadyQuote($quote, $was !== null ? $order->input : null, $run->conversation, $url);
        // Lo que le iba a pedir al equipo en este mismo turno ya no hace falta.
        $run->teamAsks = array_values(array_filter($run->teamAsks, fn (array $a): bool => OwnThings::keyOf((string) ($a['proposal']['key'] ?? '')) !== OwnThings::QUOTE));
        $totals = $order->input->totals($order->currency);
        $until = $quote->expires_at ?? CarbonImmutable::now(QuoteDesk::timezoneOf($run->workspace))->addDays((int) $order->input->validDays);

        return ['ok' => true] + ($was !== null ? ['changed' => true] : []) + self::told($run->workspace, $order->currency, $totals->total, $totals->deposit, $until, $url)
            + ['lines' => array_map(fn (array $l, int $n): array => ['name' => $l['name'], 'quantity' => QuoteTexts::plain($l['quantity']), 'price_each' => QuoteTexts::price((string) $l['price'], $order->currency),
                'amount' => QuoteTexts::money((string) $totals->lines[$n]->net, $order->currency)], $order->input->lines, array_keys($order->input->lines)),
                'note' => ($was !== null ? 'Es la misma cotización con lo que cambió: su enlace es el de antes. ' : '').'Comparte el enlace tal cual con el total y hasta cuándo vale. Dile que ahí la ve completa y la puede aceptar; no repitas todo lo que lleva.'];
    }

    /** El borrador de esta cotización. Los que la IA dejó antes en este chat por lo mismo, y que nadie tocó, ya no sirven. */
    private function draft(AgentRun $run, QuoteOrder $order, string $key): ?SalesQuote
    {
        try {
            $quote = $this->desk->create($order->input, $run->contact, $run->conversation, via: 'ai', clientId: $key);
        } catch (QuoteRefused $e) {
            report($e);

            return null;
        }
        foreach (SalesQuote::query()->with('items')->where('conversation_id', $run->conversation?->id)->where('created_via', 'ai')->where('status', 'draft')->where('revision', 1)->whereKeyNot($quote->id)->get() as $old) {
            if (QuoteOrder::share(QuoteInput::of($old)['lines'], $order->input->lines)) {
                $this->desk->delete($old);
            }
        }

        return $quote;
    }

    /**
     * La que ya tiene en este chat y sigue abierta, si lo que pide ahora tiene algo en común: es la misma con cambios. Si no tiene nada que
     * ver, es otra.
     *
     * @param  list<Row>  $rows
     */
    private static function revised(AgentRun $run, array $rows): ?SalesQuote
    {
        if ($run->isTest || $run->conversation === null) {
            return null;
        }

        // En la moneda de hoy: con otra, los precios de antes y los nuevos no se pueden sumar.
        return SalesQuote::query()->with('items')->where('conversation_id', $run->conversation->id)->whereIn('status', SalesQuote::WAITING)->where('currency', strtoupper($run->workspace->currency ?: 'COP'))->orderByDesc('id')->limit(self::MAX_MINE)->get()
            ->first(fn (SalesQuote $q): bool => $q->waiting() && QuoteOrder::share(QuoteInput::of($q)['lines'], $rows));
    }

    /** Lo que el equipo ya está revisando para esta persona, si no tiene nada que ver con esto. */
    private static function otherWaiting(AgentRun $run, QuoteOrder $order): ?string
    {
        foreach ($run->teamQuestions as $q) {
            if ($q->status === 'pending' && $q->isApproval() && OwnThings::keyOf((string) ($q->proposal['key'] ?? '')) === OwnThings::QUOTE) {
                return QuoteOrder::share((array) ($q->proposal['values']['data']['lines'] ?? []), $order->input->lines) ? null : $q->question;
            }
        }

        return null;
    }

    /** @return list<string> por qué no puede salir sin que el equipo la vea: pasa del valor que puso el negocio, o no puso ninguno */
    private static function overLimit(AgentRun $run, QuoteOrder $order): array
    {
        $limit = OwnThings::quoteLimit($run->settings, $order->currency);
        if ($limit === null) {
            return [(string) __('Todavía no dices hasta cuánto puede cotizar solo tu agente.')];
        }

        return BigDecimal::of($order->input->totals($order->currency)->total)->isGreaterThan($limit) ? [(string) __('Pasa de :limit, lo que tu agente puede cotizar solo.', ['limit' => QuoteTexts::money($limit, $order->currency)])] : [];
    }

    /**
     * Lo mismo pedido dos veces en el mismo chat es la misma cotización; después de que contestó una, es otra.
     *
     * @param  list<Row>  $rows
     */
    private static function key(AgentRun $run, array $rows, ?SalesQuote $was): string
    {
        $chat = $run->conversation?->id;
        $last = $chat !== null && ! $run->isTest ? SalesQuote::query()->where('conversation_id', $chat)->where('created_via', 'ai')->whereNotNull('sent_at')->max('id') : null;

        return 'ai:'.substr(hash('sha256', (string) json_encode([$chat, $last, $was?->revision, array_map(fn (array $r): array => [$r['ref'], $r['quantity'], $r['price']], $rows)])), 0, 40);
    }

    private function mineTool(AgentRun $run): AiTool
    {
        return new AiTool(self::MINE, 'Las cotizaciones de la persona de este chat (solo las suyas): en qué va cada una, el total, hasta cuándo vale, qué ha pagado, qué le falta y cómo se paga. Úsala si pregunta por una cotización que ya pidió o que ya tiene.', self::schema([]),
            fn (array $in): array => $this->mine($run));
    }

    /** @return array<string, mixed> */
    private function mine(AgentRun $run): array
    {
        $web = $run->channel() === Channel::Web;
        $rows = $run->contact === null || $run->isTest ? collect() : SalesQuote::query()->with('items')->where('contact_id', $run->contact->id)->whereNotNull('sent_at')
            ->when($web, fn ($q) => $q->where('conversation_id', $run->conversation?->id))->orderByDesc('id')->limit(self::MAX_MINE)->get();
        $waits = collect($run->teamQuestions)->contains(fn ($q): bool => $q->status === 'pending' && $q->isApproval() && OwnThings::keyOf((string) ($q->proposal['key'] ?? '')) === OwnThings::QUOTE);

        return ['quotes' => array_values($rows->map(fn (SalesQuote $q): array => $this->facts($run->workspace, $q))->all())]
            + ($waits ? ['being_reviewed' => true] : [])
            + ['note' => ($rows->isEmpty() ? 'No tiene ninguna cotización'.($web ? ' en este chat. Si dice que tiene otra, no se lo confirmes ni se lo niegues: pásala a una persona.' : '.') : 'Son datos del sistema: dilos tal cual, sin sumar ni restar.'
                    .' status: open (falta que conteste), accepted, declined (dijo que no), withdrawn (el equipo la retiró) o expired (ya no vale; si la quiere, pide en su enlace que la actualicen). Comparte url cuando la pida o cuando pregunte cómo pagar.'
                    .($web ? ' Solo salen las de este mismo chat.' : ''))
                .($waits ? ' being_reviewed: pidió una y el equipo todavía la está revisando; dile eso y que le cuentas por aquí.' : '')];
    }

    /**
     * Una cotización, con los datos de verdad.
     *
     * @return array<string, mixed>
     */
    private function facts(Workspace $ws, SalesQuote $q): array
    {
        $state = $q->state();
        $tz = QuoteDesk::timezoneOf($ws);
        $pay = $this->payment->view($ws, $q, $state);
        $by = $q->owner_id !== null ? User::query()->whereKey($q->owner_id)->value('name') : null;
        $asked = SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'asked')->where('version', $q->version)->exists();

        return array_filter([
            'number' => $q->number, 'title' => $q->title, 'status' => match ($state) {
                'accepted', 'declined', 'expired' => $state, 'cancelled' => 'withdrawn', default => 'open',
            },
            'what' => implode(', ', $q->items->take(8)->map(fn (SalesQuoteItem $i): string => QuoteTexts::quantity($i->quantity, $i->unit).' × '.$i->name)->all()).($q->items->count() > 8 ? '…' : ''),
        ] + self::told($ws, $q->currency, $q->total, $q->deposit, $q->expires_at, $state !== 'cancelled' ? QuoteLink::url($ws, $q) : null) + [
            'accepted_at' => $q->accepted_at !== null ? QuoteTexts::day($q->accepted_at, $tz) : null,
            'paid' => $pay['paid'], 'next_payment' => $state === 'accepted' && $pay['kind'] !== null ? $pay['next'] : null,
            'payment_processing' => $pay['processing'] ?: null,
            'how_to_pay' => match (true) {
                $state === 'cancelled', $state === 'accepted' && $pay['kind'] === null => null,
                $pay['online'] => (string) __('En línea, en ese mismo enlace.'), $pay['by_hand'] !== null => $pay['by_hand'], default => null,
            },
            'made_by' => is_string($by) ? $by : null, 'question_pending' => $asked && $state !== 'accepted' ? true : null,
        ], fn (mixed $v): bool => $v !== null && $v !== '');
    }

    /** @return array<string, mixed> cuánto es, el anticipo, hasta cuándo vale y dónde se abre */
    private static function told(Workspace $ws, string $currency, string $total, string $deposit, ?CarbonInterface $until, ?string $url): array
    {
        return array_filter(['total' => QuoteTexts::money($total, $currency), 'deposit' => BigDecimal::of($deposit)->isPositive() ? QuoteTexts::money($deposit, $currency) : null,
            'valid_until' => $until !== null ? QuoteTexts::day($until, QuoteDesk::timezoneOf($ws)) : null, 'url' => $url], fn (?string $v): bool => $v !== null);
    }

    /** Qué hace falta antes de mandarla, para la IA; con «La usa sola», nada. */
    private static function asks(string $mode): string
    {
        return match ($mode) {
            'customer' => ' Antes de mandarla, la persona la confirma con un botón.',
            'team' => ' La revisa una persona del equipo antes de mandarse: no digas el total ni prometas el enlace todavía.',
            default => '',
        };
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
