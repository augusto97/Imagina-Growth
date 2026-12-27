<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Orders;

use App\Domain\Commerce\Models\Order;
use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Support\TeamStepsIn;
use App\Domain\Inbox\Support\Undelivered;
use App\Domain\Intelligence\Ai\Agent\FollowUp\FollowUpPlan;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\OrderCheck;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\TeamPromises;
use App\Domain\Intelligence\Ai\Agent\Support\TeamQuestions;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Los pedidos de los que el agente quedó de avisar (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): qué prometió en un chat, lo que
 * lee de eso en cada turno, si ya hay una novedad, si alguien ya se la contó a la persona y en qué queda cada promesa.
 *
 * Las mismas tres reglas de `TeamQuestions`: la persona no recibe nada que la tienda no haya dicho, no lo recibe dos veces (`claim`
 * antes de enviar, `told` después y `settle` si el proceso se cayó en medio) y no se queda sin saber (lo que la IA no le puede decir
 * le queda a una persona, `HandOverOrderCheck`).
 */
final class OrderChecks
{
    public const TOOL = 'check_later';

    /** El motivo con el que el chat queda para una persona (`UpdateConversation::reasonLabel`). */
    public const REASON = 'promise_pending';

    /** Sin cumplir en el mismo chat. */
    public const MAX_PENDING = 3;

    /** Lo que se les deja a los flujos de la tienda para que avisen primero. */
    public const GRACE_MINUTES = 5;

    /** Un flujo con una espera más larga que esta no cuenta: la promesa es de ahora. */
    private const FLOW_HOURS = 2;

    /** Cuánto recuerda el agente en el chat lo que ya le dejó al equipo. */
    private const REMEMBER_HOURS = 48;

    /** El reloj de la tienda puede ir un poco atrasado. */
    private const CLOCK_MINUTES = 5;

    private const TELL = '/\b(?:te|le|les)\s+(?:aviso|avisamos|avisare|confirmo|confirmamos|confirmare|cuento|contamos|contare|escribo|escribimos|escribire|digo|informo|informamos|notifico|notificamos)\b/';

    /** «… apenas salga», «… cuando entre», «… cualquier novedad»: vuelve cuando algo cambie. */
    private const WHEN_IT_CHANGES = '/\b(?:apenas|cuando|en cuanto|tan pronto|una vez|novedad|novedades|si (?:cambia|sale|llega|entra|hay))\b/';

    /** «Te mantengo al tanto.» */
    private const KEEP_POSTED = '/\b(?:te|le|les)\s+(?:mantengo|mantenemos|mantendre)\s+(?:al tanto|informad[oa]s?)\b/';

    /** «Cuando quieras te cuento más», «si me mandas el número te aviso»: le toca a la persona, no es una promesa. */
    private const CUSTOMER_ACTS = '/\b(?:si|cuando|apenas|en cuanto|una vez|tan pronto)\s+(?:(?:me|nos|lo|la|los|las|te)\s+)*(?:quieras|quieres|gustes|desees|deseas|prefieras|prefieres|tengas|tienes|hagas|haces|pagues|pagas|realices'
        .'|envies|envias|mandes|mandas|escribas|escribes|elijas|eliges|confirmes|confirmas|recibas|recibes|decidas|decides|puedas|puedes|digas|dices|compartas|compartes|pases|pasas|necesites|necesitas|quiera|desee|tenga|reciba|necesite)\b[^,.;!]*/';

    /** Eso no lo cambia la tienda: lo contesta alguien del negocio (`ask_team`). */
    private const SOMEONE_ANSWERS = '/\b(?:respuesta|respondan|contesten|(?:me|nos) (?:confirmen|digan|informen|den))\b|\b(?:confirm|consult|pregunt|verific|averigu|valid|revis)\w*\b[^,.;]{0,40}\b(?:equipo|companer|encargad|asesor|sede|bodega|jefe|jefa|duen)/';

    /** Lo de los pedidos en el turno: si puede quedar de avisar, de qué quedó y qué se sabe ya. Lo llama `SalesAgent` antes de armar las herramientas. */
    public static function prepare(AgentRun $run, string $mode, bool $followUp): void
    {
        $c = $run->conversation;
        // El chat de la web no: quien deja la página ya no lo lee. Tampoco un correo que no comprueba de quién es (0.96.0). Tampoco una sugerencia: la manda una persona, que promete por su cuenta.
        if ($c === null || $run->isTest || $followUp || $run->channel() === Channel::Web || ! $run->knowsWho()) {
            return;
        }
        $run->checksOrders = $mode === 'auto' && $run->site?->can(SiteCapabilities::ORDERS) === true && (string) $run->contact?->phone !== '';
        $rows = self::inChat($c->id)->whereIn('status', ['pending', 'team', 'expired'])->where('created_at', '>=', now()->subHours(self::REMEMBER_HOURS))->orderBy('id')->get();
        if ($rows->isEmpty()) {
            return;
        }
        if ($rows->contains(fn (OrderCheck $o) => $o->reply_turn_id !== null)) {
            self::settle($c->id);
            $rows = $rows->fresh()->whereIn('status', ['pending', 'team', 'expired'])->values();
        }
        $run->orderChecks = array_values(self::notAnswered($c, $rows)->all());
        $telling = array_map(fn (OrderNews $n) => $n->check?->id, $run->news->orders ?? []);
        foreach (self::newsOf($run->workspace, $run->orderChecks) as $id => $news) {
            // Que ya no esté en la tienda lo revisa una persona: no es algo que la IA le pueda contar.
            if ($news->kind !== OrderNews::GONE && ! in_array($id, $telling, true) && self::said($news) !== true) {
                $run->orderNews[] = $news;
            }
        }
    }

    /**
     * Lo que ya le quedó a una persona y ella escribió después: ya lo atendió.
     *
     * @param  Collection<int, OrderCheck>  $rows
     * @return Collection<int, OrderCheck>
     */
    private static function notAnswered(Conversation $c, Collection $rows): Collection
    {
        if ($rows->every(fn (OrderCheck $o) => $o->status === 'pending')) {
            return $rows;
        }
        $wrote = TeamStepsIn::byPeople(Message::query()->where('conversation_id', $c->id)->where('direction', 'out'))->orderByDesc('id')->first(['id', 'created_at'])?->created_at;

        return $rows->reject(fn (OrderCheck $o) => $o->status !== 'pending' && $wrote !== null && $o->updated_at !== null && $o->updated_at->lessThanOrEqualTo($wrote))->values();
    }

    /** @return Builder<OrderCheck> */
    private static function inChat(string $conversationId): Builder
    {
        return OrderCheck::query()->where('conversation_id', $conversationId);
    }

    /** ¿La persona espera que le avisemos de un pedido? El seguimiento automático y el cierre por inactividad esperan. */
    public static function waiting(string $conversationId): bool
    {
        return self::inChat($conversationId)->where('status', 'pending')->exists();
    }

    /**
     * Lo que lee el agente en el contexto del turno.
     *
     * @return list<string>
     */
    public static function lines(AgentRun $run): array
    {
        $out = [];
        $news = [];
        foreach ($run->orderNews as $n) {
            $news[(string) $n->check?->id] = $n;
        }
        $telling = array_map(fn (OrderNews $n) => $n->check?->id, $run->news->orders ?? []);
        foreach ($run->orderChecks as $check) {
            $number = $check->order_number;
            if (in_array($check->id, $telling, true)) {
                continue; // va en la nota con la que vuelve al chat
            }
            $out[] = match (true) {
                isset($news[$check->id]) => "Quedaste de avisarle a la persona de su pedido {$number} y ya hay novedad. ".$news[$check->id]->facts()
                    .' Todavía no lo sabe: díselo en este mensaje con tus palabras, además de contestar lo que acaba de escribir. No quedes de avisarle otra vez de lo mismo.',
                $check->status === 'pending' => "Quedaste de avisarle a la persona de su pedido {$number} ".self::waits($check->waiting_for).'. Todavía no hay novedad y le escribes tú apenas la haya. '
                    .'Si vuelve a preguntar, consúltalo otra vez con get_order_status y contéstale con lo de ese momento. No le prometas un día ni una hora.',
                default => "Del pedido {$number} ya le dijiste a la persona que alguien del equipo lo revisa y le escribe: no quedes tú de avisarle. Si pregunta, consúltalo con get_order_status y dile cómo va.",
            };
        }

        return $out;
    }

    private static function waits(string $waitingFor): string
    {
        return match ($waitingFor) {
            'shipment' => 'cuando salga o llegue',
            'payment' => 'cuando entre el pago',
            default => 'cuando cambie',
        };
    }

    /**
     * Las novedades como hechos del turno: la guía, el estado y el enlace los dijo la tienda.
     *
     * @return list<array{name: string, input: array<string, mixed>, output: array<string, mixed>, error: null}>
     */
    public static function facts(AgentRun $run): array
    {
        return array_map(self::fact(...), $run->orderNews);
    }

    /** @return array{name: string, input: array<string, mixed>, output: array<string, mixed>, error: null} */
    public static function fact(OrderNews $news): array
    {
        return ['name' => 'order_update', 'input' => ['order_number' => $news->order->number], 'output' => ['news' => $news->facts(), 'message' => $news->text()] + $news->order->toArray(), 'error' => null];
    }

    /** ¿La tienda dice que ese pedido está pagado? Es la otra excepción a «ningún pago dado por bueno» (`PaymentClaims`). */
    public static function confirmsPayment(AgentRun $run): bool
    {
        return collect(self::owed($run))->contains(fn (OrderNews $n) => $n->order->paid);
    }

    /** @return list<OrderNews> lo que hay que contarle en este mensaje */
    private static function owed(AgentRun $run): array
    {
        return [...$run->orderNews, ...($run->news->orders ?? [])];
    }

    /**
     * Las novedades que este mensaje tenía que darle a la persona y no le da.
     *
     * @return list<OrderNews>
     */
    public static function untold(AgentRun $run, string $reply): array
    {
        return array_values(array_filter(self::owed($run), fn (OrderNews $n) => $n->check !== null && ! $n->saidIn($reply)));
    }

    /**
     * Lo que se le pide corregir si se le pasó.
     *
     * @param  non-empty-list<OrderNews>  $news
     */
    public static function untoldCorrection(array $news): string
    {
        return 'Falta contarle a la persona la novedad de su pedido, que quedaste de avisarle: '.implode(' ', array_map(fn (OrderNews $n) => $n->facts(), $news))
            .' Escribe el mensaje otra vez y díselo con tus palabras, sin agregarle datos ni prometer un día o una hora.';
    }

    /** Volvió para contarle una novedad y lo que escribió no habla de ella. */
    public static function missesNews(AgentRun $run, string $reply): bool
    {
        $news = $run->news->orders ?? [];

        return $news !== [] && ! collect($news)->contains(fn (OrderNews $n) => self::tells($n, $reply));
    }

    /** A quien se le pidió contarla le basta con hablar de ese pedido en algo que no sea una promesa. */
    private static function tells(OrderNews $news, string $reply): bool
    {
        return $news->saidIn($reply) || $news->mentionedIn(trim(str_replace(TeamPromises::said($reply), '', $reply)));
    }

    /**
     * El agente consultó un pedido (`get_order_status`): queda cómo está, para saber si puede quedar de avisar y qué cambió desde la
     * última vez. Si el hub iba atrasado y de ese pedido ya había quedado de avisar, esto es la novedad.
     *
     * @param  array<string, mixed>  $data  lo que contestó la tienda
     * @param  array<string, mixed>|null  $shipment  su envío en el hub (`ShipmentFacts`)
     */
    public static function saw(AgentRun $run, Site $site, string $number, array $data, ?array $shipment): void
    {
        if (! $run->checksOrders && $run->orderChecks === []) {
            return;
        }
        $state = OrderState::fromStore($run->workspace, $site, $number, $data, self::hubOrder($site->id, $run->contact?->id, $number), $shipment);
        $run->ordersSeen = [...array_filter($run->ordersSeen, fn (OrderState $o) => $o->number !== $number), $state];
        $check = self::known($run, $number);
        $kind = $check !== null ? $state->news($check->waiting_for, $check->seen) : null;
        if ($kind !== null && $kind !== OrderNews::GONE && ! collect($run->orderNews)->contains(fn (OrderNews $n) => $n->check?->id === $check?->id)) {
            $news = new OrderNews($kind, $state, CarbonImmutable::now(), $check);
            if (self::said($news) !== true) {
                $run->orderNews[] = $news;
            }
        }
    }

    private static function known(AgentRun $run, string $number): ?OrderCheck
    {
        return collect($run->orderChecks)->last(fn (OrderCheck $o) => $o->order_number === $number && $o->site_id === $run->site?->id);
    }

    public static function seen(AgentRun $run, string $number): ?OrderState
    {
        return collect($run->ordersSeen)->first(fn (OrderState $o) => $o->number === $number);
    }

    /** ¿Ya quedó de avisarle de ese pedido, en este turno o antes? */
    public static function promised(AgentRun $run, string $number): bool
    {
        return self::known($run, $number)?->status === 'pending' || collect($run->orderPromises)->contains(fn (array $p) => $p['order']->number === $number);
    }

    /** ¿De ese pedido ya quedó pendiente una persona del equipo? */
    public static function withTheTeam(AgentRun $run, string $number): bool
    {
        return in_array(self::known($run, $number)?->status, ['team', 'expired'], true);
    }

    public static function full(AgentRun $run): bool
    {
        $new = count(array_filter($run->orderPromises, fn (array $p) => self::known($run, $p['order']->number)?->status !== 'pending'));

        return $new + count(array_filter($run->orderChecks, fn (OrderCheck $o) => $o->status === 'pending')) >= self::MAX_PENDING;
    }

    /** @param string $waitingFor shipment | payment | status */
    public static function promise(AgentRun $run, OrderState $order, string $waitingFor): void
    {
        foreach ($run->orderPromises as $i => $p) {
            if ($p['order']->number === $order->number) {
                $run->orderPromises[$i]['waiting_for'] = $p['waiting_for'] === $waitingFor ? $waitingFor : 'status';

                return;
            }
        }
        $run->orderPromises[] = ['order' => $order, 'waiting_for' => $waitingFor];
    }

    /**
     * La respuesta sin lo que promete de un pedido, si alguien lo va a cumplir. Lo que quede («lo de la garantía lo confirmo con el
     * equipo») tiene que estar preguntado (`TeamQuestions::loosePromise`).
     */
    public static function rest(AgentRun $run, string $reply): string
    {
        if ($run->orderPromises === [] && $run->orderChecks === [] && self::adoptable($run) === []) {
            return $reply;
        }

        return trim(implode('', array_filter(TeamPromises::split($reply), fn (string $s) => ! self::aboutOrders($s))));
    }

    /** ¿Esta frase queda de avisar cuando algo cambie en la tienda? */
    private static function aboutOrders(string $sentence): bool
    {
        $plain = Str::lower(Str::ascii($sentence));
        if (str_contains($plain, '?') || preg_match(self::SOMEONE_ANSWERS, $plain) === 1) {
            return false;
        }
        $plain = (string) preg_replace(self::CUSTOMER_ACTS, '', $plain);

        return preg_match(self::KEEP_POSTED, $plain) === 1 || (preg_match(self::TELL, $plain) === 1 && preg_match(self::WHEN_IT_CHANGES, $plain) === 1);
    }

    /** @return list<OrderState> los pedidos que consultó en este turno y de los que podría quedar de avisar */
    private static function adoptable(AgentRun $run): array
    {
        return $run->checksOrders && $run->news === null
            ? array_values(array_filter($run->ordersSeen, fn (OrderState $o) => $o->already('status') === null && ! self::promised($run, $o->number) && ! self::withTheTeam($run, $o->number))) : [];
    }

    /**
     * Las promesas del turno quedan guardadas antes de enviarlas: si el proceso se cae en medio, la persona igual recibe la novedad.
     * Si escribió «te aviso apenas salga» sin usar la herramienta, ya lo prometió: vale igual con los pedidos que consultó.
     */
    public static function schedule(AgentRun $run, AgentTurn $turn, string $reply): void
    {
        $c = $run->conversation;
        if ($c === null || $run->site === null) {
            return;
        }
        $said = implode(' ', array_filter(TeamPromises::split($reply), self::aboutOrders(...)));
        $orders = $said !== '' ? self::adoptable($run) : [];
        $named = array_filter($orders, fn (OrderState $o) => $o->named($said)); // «del 10684 te aviso apenas salga»
        foreach ($named !== [] ? $named : $orders as $order) {
            $waiting = self::waitingIn($said) ?? self::waitingIn($reply) ?? 'status';
            self::promise($run, $order, $order->already($waiting) === null ? $waiting : 'status');
        }
        foreach ($run->orderPromises as ['order' => $order, 'waiting_for' => $waiting]) {
            $check = self::inChat($c->id)->where('site_id', $run->site->id)->where('order_number', $order->number)->where('status', 'pending')->first();
            if ($check !== null) {
                if ($check->waiting_for !== $waiting) {
                    $check->forceFill(['waiting_for' => 'status'])->save();
                }

                continue;
            }
            $now = CarbonImmutable::now();
            OrderCheck::query()->create([
                'workspace_id' => $c->workspace_id, 'conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'turn_id' => $turn->id, 'site_id' => $run->site->id,
                'order_id' => self::hubOrder($run->site->id, $c->contact_id, $order->number)?->id, 'order_number' => $order->number, 'waiting_for' => $waiting, 'seen' => $order->seen(),
                'next_at' => OrderCheckTimes::look(0, $now, $c->window_expires_at, FollowUpPlan::timezone($run->workspace, $run->contact)), 'status' => 'pending',
            ]);
            ConversationEvent::record($c->workspace_id, $c->id, 'order_check', 'ai', ['number' => $order->number, 'waiting_for' => $waiting]);
        }
    }

    /** Qué quedó de avisarle, por las palabras que usó. */
    private static function waitingIn(string $text): ?string
    {
        $plain = Str::lower(Str::ascii($text));
        $payment = preg_match('/\b(?:pago|pagos|transferencia|abono|consignacion)\b/', $plain) === 1;
        $shipment = preg_match('/\b(?:sal(?:e|ga|ido|io)|despach\w+|envi\w+|guia|lleg\w+|entreg\w+|reparto|transportadora|camino)\b/', $plain) === 1;

        return $payment === $shipment ? ($payment ? 'status' : null) : ($payment ? 'payment' : 'shipment');
    }

    /** El pedido en el hub: por el número que ve la persona entre los suyos o, sin un plugin de numeración, por el ID de la tienda. */
    public static function hubOrder(string $siteId, ?string $contactId, string $number): ?Order
    {
        $own = $contactId === null ? null : Order::query()->where('contact_id', $contactId)->where('site_id', $siteId)->where('number', $number)->first();

        return $own ?? Order::query()->where('site_id', $siteId)->where('external_id', $number)->where(fn (Builder $q) => $q->whereNull('number')->orWhere('number', $number))->first();
    }

    /**
     * Lo que ya se sabe de esos pedidos y no se sabía al prometerlo: lo que el plugin mandó al hub o lo que contestó la tienda la última
     * vez que se le preguntó. En dos consultas, sin importar cuántos sean.
     *
     * @param  iterable<OrderCheck>  $checks  de un mismo espacio de trabajo
     * @return array<string, OrderNews> por el id de la promesa
     */
    public static function newsOf(Workspace $workspace, iterable $checks): array
    {
        $checks = collect($checks);
        if ($checks->isEmpty()) {
            return [];
        }
        $sites = Site::query()->whereKey($checks->pluck('site_id')->unique()->values()->all())->get()->keyBy('id');
        $orders = self::ordersOf($checks);
        $shipments = $orders === [] ? collect() : OrderShipment::query()->whereIn('order_id', array_values(array_unique(array_map(fn (Order $o) => $o->id, $orders))))
            ->orderBy('updated_at')->orderBy('id')->get()->groupBy('order_id');
        $out = [];
        foreach ($checks as $check) {
            $site = $sites->get($check->site_id);
            $order = $orders[$check->id] ?? null;
            $news = ($site !== null && $order !== null ? self::hubNews($workspace, $site, $check, $order, $shipments->get($order->id, collect())) : null) ?? self::storeNews($check);
            if ($news !== null) {
                $out[$check->id] = $news;
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, OrderCheck>  $checks
     * @return array<string, Order> por el id de la promesa
     */
    private static function ordersOf(Collection $checks): array
    {
        $byId = Order::query()->whereKey($checks->pluck('order_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        // Un pedido recién hecho pudo llegar al hub después de prometer.
        $late = $checks->whereNull('order_id')->whereNotNull('contact_id');
        $new = $late->isEmpty() ? collect() : Order::query()->whereIn('contact_id', $late->pluck('contact_id')->unique()->values()->all())->whereIn('number', $late->pluck('order_number')->unique()->values()->all())->get();
        $out = [];
        foreach ($checks as $check) {
            $order = $check->order_id !== null ? $byId->get($check->order_id)
                : $new->first(fn (Order $o) => $o->site_id === $check->site_id && $o->contact_id === $check->contact_id && $o->number === $check->order_number);
            if ($order instanceof Order) {
                $out[$check->id] = $order;
            }
        }

        return $out;
    }

    /** @param Collection<int, OrderShipment> $shipments */
    private static function hubNews(Workspace $workspace, Site $site, OrderCheck $check, Order $order, Collection $shipments): ?OrderNews
    {
        $since = CarbonImmutable::instance($check->created_at);
        // Lo que el hub tenía de antes ya se miró al prometer: la tienda contestó en vivo.
        $fresh = $order->projected_at !== null && $order->projected_at->greaterThanOrEqualTo($since)
            && ($order->updated_at === null || $order->updated_at->greaterThanOrEqualTo($since->subMinutes(self::CLOCK_MINUTES)));
        $moved = $shipments->filter(fn (OrderShipment $s) => $s->updated_at !== null && $s->updated_at->greaterThanOrEqualTo($since));
        if (! $fresh && $moved->isEmpty()) {
            return null;
        }
        $state = OrderState::fromHub($workspace, $site, $check->order_number, $check->seen, $fresh ? $order : null, $moved);
        $kind = $state->news($check->waiting_for, $check->seen);
        $at = collect([$fresh ? $order->projected_at : null, $moved->max('updated_at')])->filter()->max();

        return $kind !== null ? new OrderNews($kind, $state, CarbonImmutable::parse($at), $check) : null;
    }

    private static function storeNews(OrderCheck $check): ?OrderNews
    {
        $news = $check->news;

        return is_array($news) && isset($news['kind'], $news['order'], $news['at']) ? new OrderNews((string) $news['kind'], OrderState::fromArray((array) $news['order']), CarbonImmutable::parse((string) $news['at']), $check) : null;
    }

    /**
     * ¿Ya se lo contaron desde que se prometió? Un flujo del envío de ese pedido, otra respuesta o una persona del equipo. No cuentan un
     * correo ni un aviso del navegador: quedó de escribirle por aquí. Tampoco lo que dijo otro asistente: el negocio no se lo ha contado.
     *
     * @return bool|null null si algo que le escribimos después de saberse habla de ese pedido sin que quede claro: lo decide el agente, que lo lee
     */
    public static function said(OrderNews $news): ?bool
    {
        $check = $news->check;
        if ($check === null) {
            return false;
        }
        $messages = Undelivered::said(Message::query()->where('direction', 'out')->where('source_type', '!=', OtherAssistant::SOURCE)->where('created_at', '>=', $check->created_at))
            ->where(fn (Builder $q) => $q->where('conversation_id', $check->conversation_id)->when($check->contact_id !== null, fn (Builder $w) => $w->orWhere('contact_id', $check->contact_id)))
            ->whereNotIn('channel', [Channel::Email->value, Channel::Push->value])
            ->where(fn (Builder $q) => $q->whereNull('idempotency_key')->orWhere('idempotency_key', '!=', 'agent:'.$check->turn_id))
            ->orderByDesc('id')->limit(40)->get();
        $maybe = false;
        $runs = [];
        foreach ($messages as $m) {
            $text = SharedContent::describe((array) $m->payload);
            if ($m->source_type === 'flow' && preg_match('/^run:([0-9A-Z]{26}):/i', (string) $m->idempotency_key, $found) === 1) {
                $runs[] = $found[1];
            }
            $other = ! $news->names($text) && self::namesAnother($check, $text);
            if (! $other && $news->saidIn($text)) {
                return true;
            }
            $maybe = $maybe || (! $other && $m->created_at !== null && $m->created_at->greaterThanOrEqualTo($news->at) && $news->mentionedIn($text));
        }
        if ($runs !== [] && FlowRun::query()->whereKey(array_values(array_unique($runs)))->get(['id', 'context'])->contains(fn (FlowRun $r) => self::tellsIt($r, $news))) {
            return true;
        }

        return $maybe ? null : false;
    }

    /** ¿Habla de otro de sus pedidos? «Tu pedido 10684 ya salió» no le cuenta nada del 10683. */
    private static function namesAnother(OrderCheck $check, string $text): bool
    {
        return preg_match('/(?:pedido|orden|compra)\s*(?:n[uú]mero|no\.?|n[°º.])?\s*#?\s*([0-9][0-9A-Za-z\-]*)/iu', $text, $m) === 1 && strcasecmp($m[1], $check->order_number) !== 0;
    }

    /** Un flujo está por escribirle esto mismo: él va primero. Si en dos horas no lo hizo, no se le espera más. */
    public static function flowWillTell(OrderNews $news): bool
    {
        $contact = $news->check?->contact_id;

        return $contact !== null && $news->at->greaterThan(now()->subHours(self::FLOW_HOURS)) && FlowRun::query()->where('contact_id', $contact)->whereIn('status', FlowRun::LIVE)->where('started_at', '>=', $news->check->created_at)
            ->where(fn (Builder $q) => $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', now()->addHours(self::FLOW_HOURS)))
            ->limit(20)->get(['id', 'context'])->contains(fn (FlowRun $r) => self::tellsIt($r, $news));
    }

    /** El recorrido de un flujo por esa etapa del envío de ese pedido (`shipment.status_changed`). */
    private static function tellsIt(FlowRun $run, OrderNews $news): bool
    {
        $context = (array) $run->context;
        $props = (array) ($context['props'] ?? []);

        return ($context['trigger'] ?? null) === 'shipment.status_changed' && in_array($news->order->number, [(string) ($props['number'] ?? ''), (string) ($props['order_id'] ?? '')], true)
            && in_array($news->kind, [OrderNews::GUIDE, OrderState::stage(is_string($props['status'] ?? null) ? $props['status'] : null)], true);
    }

    /**
     * Antes de enviar: las novedades que este mensaje le da quedan con el turno que las dice (`TeamQuestions::claim`).
     *
     * @return list<string> los ids de las promesas
     */
    public static function claim(AgentRun $run, AgentTurn $turn, string $reply): array
    {
        $ids = [];
        foreach (self::owed($run) as $n) {
            if ($n->check !== null && self::tells($n, $reply)) {
                $ids[] = $n->check->id;
            }
        }
        if ($ids !== []) {
            self::open($ids)->update(['reply_turn_id' => $turn->id]);
        }

        return $ids;
    }

    /** @param list<string> $ids  lo que devolvió `claim`: salió, o no salió y queda por decir */
    public static function told(array $ids, AgentTurn $turn, bool $sent): void
    {
        if ($ids !== []) {
            self::open($ids)->where('reply_turn_id', $turn->id)->update($sent ? ['status' => 'told', 'reason' => null] : ['reply_turn_id' => null]);
        }
        if (! $sent) {
            OrderCheck::query()->where('turn_id', $turn->id)->where('status', 'pending')->update(['status' => 'canceled']); // nunca lo leyó: no quedó de nada
        }
    }

    /**
     * @param  list<string>  $ids
     * @return Builder<OrderCheck>
     */
    private static function open(array $ids): Builder
    {
        return OrderCheck::query()->whereKey($ids)->whereIn('status', ['pending', 'team', 'expired']);
    }

    /**
     * En qué quedó una promesa. Solo si todavía estaba pendiente: el que llega segundo no la cambia.
     *
     * @param  string  $status  told | already_told | team | expired | canceled
     */
    public static function settleAs(OrderCheck $check, string $status, ?string $reason = null): bool
    {
        return OrderCheck::query()->whereKey($check->id)->where('status', 'pending')->update(['status' => $status, 'reason' => $reason]) === 1;
    }

    /** Un turno que se cayó después de enviar la novedad y antes de anotarla: ya la recibió. Si no alcanzó a salir, sigue por decir. */
    public static function settle(string $conversationId): void
    {
        foreach (self::inChat($conversationId)->whereIn('status', ['pending', 'team', 'expired'])->whereNotNull('reply_turn_id')->get() as $check) {
            $sent = Undelivered::said(Message::query()->whereIn('idempotency_key', ['agent:'.$check->reply_turn_id, 'agent:'.$check->reply_turn_id.':handoff']))->exists();
            $check->forceFill($sent ? ['status' => 'told', 'reason' => null] : ['reply_turn_id' => null])->save();
        }
    }

    /** La clave del mensaje que sale sin la IA: `news` con la novedad o `late` si no la hubo. */
    public static function key(OrderCheck $check, string $what): string
    {
        return 'agent:order:'.$check->id.':'.$what;
    }

    /**
     * Un mensaje de la IA que no le llegó a la persona (`Undelivered`): la novedad que llevaba le queda a quien atiende, que ya recibió el
     * aviso de que no salió. Si no salió porque alguien del equipo escribió primero, se mira otra vez si esa persona se la contó.
     */
    public static function undelivered(Conversation $c, Message $message): void
    {
        $key = (string) $message->idempotency_key;
        $fixed = preg_match('/^agent:order:([0-9A-Z]{26}):news$/i', $key, $m) === 1;
        if (! $fixed && preg_match('/^agent:([0-9A-Z]{26})(?::handoff)?$/i', $key, $m) !== 1) {
            return;
        }
        $first = $message->policy_reason === PolicyDecision::TEAM_FIRST;
        $changed = OrderCheck::query()->where($fixed ? 'id' : 'reply_turn_id', $m[1])->whereIn('status', ['pending', 'told'])
            ->update($first ? ['status' => 'pending', 'reason' => null, 'reply_turn_id' => null, 'telling_at' => null] : ['status' => 'team', 'reason' => 'channel', 'reply_turn_id' => null]);
        if ($changed > 0 && ! $first) {
            TeamQuestions::waits($c);
        }
    }

    /** Cierra lo que ya no tiene a quién decírsele. */
    public static function cancel(string $conversationId): void
    {
        self::inChat($conversationId)->where('status', 'pending')->update(['status' => 'canceled']);
    }

    /**
     * Lo que está listo para contarle a la persona de ese chat. Lo que un flujo o alguien del equipo ya le contó queda cerrado aquí.
     *
     * @return array{0: list<OrderNews>, 1: bool} las novedades, y si el agente puede contestar que ya se las dio
     */
    public static function ready(Workspace $workspace, string $conversationId): array
    {
        self::settle($conversationId);
        $out = [];
        $maybe = true;
        foreach (self::newsOf($workspace, self::inChat($conversationId)->where('status', 'pending')->orderBy('id')->get()) as $news) {
            $said = self::said($news);
            if ($said === true && $news->check !== null) {
                self::settleAs($news->check, 'already_told');

                continue;
            }
            $out[] = $news;
            $maybe = $maybe && $said === null;
        }

        return [$out, $out !== [] && $maybe];
    }
}
