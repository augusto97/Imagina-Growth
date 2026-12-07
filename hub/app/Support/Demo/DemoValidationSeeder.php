<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Commerce\Models\Cart;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\AgentLessons;
use App\Domain\Messaging\Channels\Drivers\DemoDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Onboarding\Actions\UpdateOnboarding;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Sites\Models\Site;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

/**
 * Lo que la demo necesita para la prueba de uso con clientes (docs/validacion-clientes.md §5 y §10,
 * `igr:seed-demo --validacion`), encima de la tienda o del negocio de servicios de siempre:
 *
 * 1. Tres chats que esperan a una persona: el agente los pasó con su resumen hace poco y la ventana de 24 h sigue
 *    abierta, así se pueden responder.
 * 2. El agente prendido con su ficha (el horario no dice nada del domingo) y la pregunta «¿A qué hora abren los
 *    domingos?» esperando en «Por revisar».
 * 3. Ventas del mes pasado y de este: de la IA (carritos que armó en el chat), del equipo (un enlace que mandó desde la
 *    bandeja) y de una automatización; en servicios, leads ganados que llegaron por WhatsApp.
 * 4. La estrategia de la tarea apagada: la recuperación de carritos (no se crea) o el recordatorio de citas.
 * 5. Una persona con nombre fijo para buscar (`PERSON`), con sus compras o su lead y su chat de WhatsApp.
 *
 * El WhatsApp es el de demostración (`DemoDriver`): responder desde la bandeja no envía nada a nadie. Determinista e
 * idempotente: si la pregunta del domingo ya está, no agrega nada. Nunca en producción (lo revisa el comando).
 */
final class DemoValidationSeeder
{
    public const QUESTION = '¿A qué hora abren los domingos?';

    /** La persona de la tarea 5, por tipo de negocio. */
    public const PERSON = ['store' => ['Valentina', 'Ríos'], 'services' => ['Camilo', 'Herrera']];

    /** Ventas que se atribuyen en el mes pasado y en lo que va de este. */
    private const SALES = ['last' => ['ai' => 6, 'team' => 3, 'flow' => 8], 'this' => ['ai' => 3, 'team' => 1, 'flow' => 4]];

    /**
     * Texto de las plantillas de WhatsApp de los flujos de la Fase 2, que la biblioteca no trae (cada negocio enlaza la
     * suya aprobada en Meta): [categoría, texto con las variables de las plantillas].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const WA_TEXTS = [
        'wa_welcome_coupon' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, gracias por unirte a {{ tienda.nombre }}. Tu cupón de bienvenida es {{ cupon.codigo }}: úsalo en tu primera compra."],
        'wa_abandoned_cart_1' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, dejaste productos en tu carrito de {{ tienda.nombre }}. Los guardamos para ti: termina tu compra aquí {{ carrito.url_restaurar }}"],
        'wa_abandoned_cart_coupon' => ['marketing', "{{ contacto.nombre | default: 'Hola' }}, tu carrito de {{ tienda.nombre }} sigue esperando y ahora con {{ cupon.descuento }} de descuento con el cupón {{ cupon.codigo }}. Vence pronto: {{ carrito.url_restaurar }}"],
        'wa_abandoned_checkout' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, vimos que no terminaste tu pago en {{ tienda.nombre }}. ¿Te ayudamos con algo? Puedes retomarlo aquí: {{ carrito.url_restaurar }}"],
        'wa_payment_pending_1' => ['utility', "Hola {{ contacto.nombre | default: 'hola' }}, tu pedido #{{ pedido.numero }} de {{ tienda.nombre }} está esperando el pago. Puedes pagarlo aquí: {{ pedido.url_pago }}"],
        'wa_payment_pending_2' => ['utility', "{{ contacto.nombre | default: 'Hola' }}, tu pedido #{{ pedido.numero }} sigue reservado, pero se libera pronto si no recibimos el pago: {{ pedido.url_pago }}"],
        'wa_cod_confirm' => ['utility', "Hola {{ contacto.nombre | default: 'hola' }}, recibimos tu pedido #{{ pedido.numero }} de {{ tienda.nombre }} con pago contra entrega. ¿Nos confirmas para despacharlo?"],
        'wa_second_purchase' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, ¿cómo te fue con tu compra en {{ tienda.nombre }}? Tenemos algo que combina con lo que llevaste: {{ tienda.url }}"],
        'wa_replenishment' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, ya debe estar por acabarse {{ producto.nombre | default: 'tu producto' }}. Pídelo de nuevo aquí: {{ producto.url }}"],
        'wa_winback_coupon' => ['marketing', "{{ contacto.nombre | default: 'Hola' }}, te extrañamos en {{ tienda.nombre }}. Vuelve con {{ cupon.descuento }} de descuento usando el cupón {{ cupon.codigo }}."],
        'wa_birthday' => ['marketing', "¡Feliz cumpleaños, {{ contacto.nombre | default: 'amigo' }}! En {{ tienda.nombre }} te regalamos el cupón {{ cupon.codigo }} para celebrarlo."],
        'wa_vip_welcome' => ['marketing', "{{ contacto.nombre | default: 'Hola' }}, ahora eres cliente VIP de {{ tienda.nombre }}. Desde hoy tienes beneficios especiales en tus compras."],
        'wa_points_expiring' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, tienes {{ contacto.puntos }} puntos en {{ tienda.nombre }} que vencen pronto. Úsalos en tu próxima compra: {{ tienda.url }}"],
        'wa_referral_invite' => ['marketing', "{{ contacto.nombre | default: 'Hola' }}, invita a tus amigos a {{ tienda.nombre }}: ellos reciben un descuento y tú ganas un premio. Comparte tu enlace: {{ enlaces.referido }}"],
        'wa_lead_reply' => ['utility', "Hola {{ contacto.nombre | default: 'hola' }}, gracias por escribirnos a {{ tienda.nombre }}. Recibimos tu solicitud de {{ lead.servicio | default: 'información' }} y te respondemos en breve."],
        'wa_renewal_reminder' => ['utility', "Hola {{ contacto.nombre | default: 'hola' }}, tu {{ lead.servicio | default: 'servicio' }} con {{ tienda.nombre }} está por vencer. ¿Quieres renovarlo? Respóndenos por aquí."],
        'wa_lead_followup' => ['marketing', "Hola {{ contacto.nombre | default: 'hola' }}, te escribimos de {{ tienda.nombre }} para saber si sigues interesado en {{ lead.servicio | default: 'lo que nos preguntaste' }}. ¿Te ayudamos?"],
    ];

    private Randomizer $rng;

    private string $ownerId = '';

    private int $seq = 0;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /**
     * @param  'store'|'services'  $kind
     * @return array{created: bool, handoffs: int, chats: int, sales: int, question: bool, person: ?string}
     */
    public function handle(Workspace $workspace, string $kind, int $seed = 2026, ?CarbonImmutable $now = null): array
    {
        $this->rng = new Randomizer(new Mt19937($seed));
        $now ??= CarbonImmutable::now((string) ($workspace->timezone ?: 'America/Bogota'));
        $person = implode(' ', self::PERSON[$kind]);

        return $this->current->run($workspace, function () use ($workspace, $kind, $now, $person): array {
            if (AgentQuestion::query()->where('question_hash', AgentLessons::hash(self::QUESTION))->exists()) {
                $renamed = Contact::query()->where('email_bidx', BlindIndex::email($workspace->id, self::email(self::PERSON[$kind])))->exists();

                return ['created' => false, 'handoffs' => 0, 'chats' => 0, 'sales' => 0, 'question' => true, 'person' => $renamed ? $person : null];
            }

            return DB::transaction(fn (): array => $this->seed($workspace, $kind, $now, $person));
        });
    }

    /**
     * @param  'store'|'services'  $kind
     * @return array{created: bool, handoffs: int, chats: int, sales: int, question: bool, person: ?string}
     */
    private function seed(Workspace $workspace, string $kind, CarbonImmutable $now, string $person): array
    {
        $this->ownerId = (string) $workspace->users()->orderBy('users.created_at')->value('users.id');
        $wa = $this->whatsapp($workspace);
        $this->templates($workspace, $wa);
        $this->agent($workspace, $kind);
        if ($this->ownerId !== '') {
            // La prueba empieza en el Inicio: la cuenta ya está configurada y la bienvenida, vista.
            $onboarding = app(UpdateOnboarding::class);
            $onboarding->handle($workspace, ['business_type' => $kind, 'action' => 'complete'], $this->ownerId);
            $onboarding->welcome($workspace, $this->ownerId, true);
        }
        $this->question($workspace);
        $used = [];
        $counts = ['handoffs' => 0, 'chats' => 0, 'sales' => 0, 'person' => false];
        if ($kind === 'store') {
            $this->store($workspace, $wa, $now, $used, $counts);
        } else {
            // Tarea 4: «Activa el recordatorio de citas» (en la demo de servicios viene encendido).
            BookingSettings::save($workspace, ['reminder_hours' => []]);
            $this->services($workspace, $wa, $now, $used, $counts);
        }

        // Sin nadie con dos compras (o sin un lead de WhatsApp) no hay a quién buscar en la tarea 5.
        return ['created' => true, 'question' => true, 'person' => $counts['person'] ? $person : null] + $counts;
    }

    /** El WhatsApp de la demo: el que ya tenga el espacio de trabajo pasa a ser el de demostración, activo. */
    private function whatsapp(Workspace $workspace): ChannelAccount
    {
        $account = ChannelAccount::query()->where('channel', 'whatsapp')->orderByDesc('is_default')->orderBy('created_at')->first();
        $values = ['provider' => DemoDriver::PROVIDER, 'status' => 'active', 'display_name' => 'WhatsApp (demostración)', 'identity' => '+57 300 123 4567', 'config' => []];
        if ($account instanceof ChannelAccount) {
            $account->forceFill($values)->save();

            return $account;
        }

        return ChannelAccount::query()->create(['workspace_id' => $workspace->id, 'channel' => 'whatsapp', 'is_default' => true,
            'external_id' => 'demo-'.Str::lower((string) Str::ulid())] + $values);
    }

    /**
     * Las plantillas de WhatsApp que usan los flujos de la biblioteca, instaladas y aprobadas en el número de
     * demostración, como en una cuenta con su número oficial y las plantillas ya aprobadas por Meta: así las
     * estrategias se prenden con un clic (tarea 4: los carritos abandonados). El proveedor de demostración no tiene
     * plantillas de Meta, así que al enviar se componen como texto (igual que con un número no oficial).
     */
    private function templates(Workspace $workspace, ChannelAccount $wa): void
    {
        $keys = [];
        foreach ([...FlowLibrary::all(), ...FlowLibrary::extras()] as $flow) {
            $graph = $flow['graph'] ?? null;
            $keys = [...$keys, ...FlowBlock::channelsOf(is_array($graph) ? $graph : [])['wa_keys']];
        }
        $language = WhatsAppLibrary::language($workspace->country);
        foreach (array_values(array_unique($keys)) as $key) {
            $entry = TemplateLibrary::entry($key);
            if ($entry !== null && $entry['channel'] === 'whatsapp') {
                $template = TemplateLibrary::install($workspace, $key, null, $this->ownerId !== '' ? $this->ownerId : null);
            } elseif (isset(self::WA_TEXTS[$key])) {
                // Las de los flujos de la Fase 2 no traen texto en la biblioteca: cada negocio enlaza la que aprobó en Meta.
                [$category, $text] = self::WA_TEXTS[$key];
                $entry = ['key' => $key, 'category' => $category];
                $template = Template::query()->where('library_key', $key)->where('status', '!=', 'archived')->first()
                    ?? Template::query()->create(['workspace_id' => $workspace->id, 'channel' => 'whatsapp', 'name' => $key, 'category' => $category,
                        'library_key' => $key, 'status' => 'draft', 'body_text' => $text, 'created_by' => $this->ownerId !== '' ? $this->ownerId : null]);
            } else {
                continue;
            }
            $compiled = WhatsAppLibrary::compile($entry, (string) $template->body_text);
            $approved = WaTemplate::query()->firstOrNew(['channel_account_id' => $wa->id, 'name' => $compiled['name'], 'language' => $language]);
            $approved->forceFill(['workspace_id' => $workspace->id, 'category' => $compiled['category'], 'status' => 'APPROVED',
                'components' => WhatsAppLibrary::components($compiled), 'synced_at' => now()])->save();
            $template->forceFill(['wa_template_id' => $approved->id, 'variables' => $compiled['variables']])->save();
        }
    }

    /** El agente prendido con su ficha. El horario no dice nada del domingo: es lo que pregunta (tarea 2). */
    private function agent(Workspace $workspace, string $kind): void
    {
        $name = (string) $workspace->name;
        $profile = $kind === 'store' ? [
            'about' => "{$name} vende pintura, impermeabilizantes y herramientas para pintar, con asesoría para elegir el producto y el color.",
            'offer' => 'Pinturas para interiores y exteriores, esmaltes, impermeabilizantes, rodillos, brochas y cintas de las marcas más conocidas.',
            'shipping' => 'Enviamos a toda Colombia. A las ciudades principales llega en 2 a 4 días hábiles y el envío es gratis desde $150.000.',
            'payment_methods' => 'PSE, tarjeta, Nequi, transferencia y pago contra entrega en las ciudades principales.',
            'hours' => 'Atendemos de lunes a viernes de 8:00 a. m. a 6:00 p. m. y los sábados de 9:00 a. m. a 1:00 p. m.',
            'returns' => 'Cambiamos el producto que llegue dañado si nos escribes dentro de los 5 días siguientes a la entrega.',
        ] : [
            'about' => "{$name} atiende con cita previa. ".(string) data_get($workspace->settings, 'business_profile.address', ''),
            'offer' => DB::table('booking_services')->where('workspace_id', $workspace->id)->where('active', true)->pluck('name')->implode(', ').'.',
            'hours' => 'De lunes a viernes de 8:00 a. m. a 12:00 m. y de 2:00 a 6:00 p. m., y los sábados de 8:00 a. m. a 12:00 m.',
            'payment_methods' => 'Efectivo, tarjeta, transferencia y Nequi.',
            'contact' => 'WhatsApp +57 300 123 4567.',
        ];
        $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->first() ?? new AgentSettings(['workspace_id' => $workspace->id]);
        $settings->forceFill([
            'enabled' => true, 'default_mode' => 'auto', 'persona_name' => 'Sofía', 'profile' => $profile, 'max_steps' => $settings->max_steps ?? 6,
            'policies' => $settings->policies ?? [], 'handoff_rules' => $settings->handoff_rules ?? AgentSettings::defaultHandoff(),
            'attention' => $settings->attention ?? AgentSettings::defaultAttention(), 'discount_rules' => $settings->discount_rules ?? ['enabled' => false],
            'draft' => null, 'updated_by' => $this->ownerId !== '' ? $this->ownerId : null,
        ])->save();
    }

    /** Tarea 2: lo que los clientes preguntan y el agente no sabe, esperando en «Por revisar». */
    private function question(Workspace $workspace): void
    {
        AgentQuestion::query()->create([
            'workspace_id' => $workspace->id, 'question' => self::QUESTION, 'kind' => 'unknown', 'target' => 'faq', 'status' => 'pending',
            'context' => [
                'why' => 'Tres clientes lo preguntaron esta semana y no lo sabía: les dijo que lo consultaba con el equipo.',
                'examples' => ['¿Abren los domingos?', '¿Hasta qué hora atienden el domingo?', 'Hola, ¿el domingo están abiertos?'],
            ],
            'refs' => ['gaps' => [], 'turns' => []], 'asks' => 3, 'origin' => 'rules', 'question_hash' => AgentLessons::hash(self::QUESTION),
        ]);
    }

    /**
     * @param  array<string, true>  $used
     * @param  array{handoffs: int, chats: int, sales: int, person: bool}  $counts
     */
    private function store(Workspace $workspace, ChannelAccount $wa, CarbonImmutable $now, array &$used, array &$counts): void
    {
        $site = Site::query()->orderBy('created_at')->first();
        $checkout = rtrim((string) ($site->url ?? 'https://demo.tienda.co'), '/').'/finalizar-compra/';
        [$lastFrom, $lastTo] = MoneyGenerated::month($workspace, $now->startOfMonth()->subDay());
        $orders = Order::query()->where('is_paid', true)->whereNotIn('status', ['cancelled', 'failed', 'refunded'])->whereNotNull('contact_id')
            ->whereNull('attributed_message_id')->whereNull('attributed_flow_id')->whereNull('attributed_campaign_id')
            ->where('paid_at', '>=', $lastFrom->utc())->where('paid_at', '<', $now->utc())->orderBy('paid_at')->orderBy('id')
            ->get(['id', 'number', 'contact_id', 'paid_at', 'total_ws']);
        $contacts = Contact::query()->whereIn('id', $orders->pluck('contact_id')->unique()->all())->get()->keyBy('id');
        $items = DB::table('order_items')->whereIn('order_id', $orders->pluck('id')->all())->orderBy('id')->get(['order_id', 'name', 'unit_price'])->groupBy('order_id');

        // Tarea 5: quien más ha comprado (con teléfono) es la persona que se busca, con su chat sobre el último pedido.
        // Se cuenta en los pedidos: `orders_count` lo llena un job en cola que puede no haber corrido todavía.
        $buyers = Order::query()->where('is_paid', true)->whereNotNull('contact_id')->groupBy('contact_id')->havingRaw('COUNT(*) >= 2')
            ->selectRaw('contact_id, COUNT(*) AS n')->orderByDesc('n')->orderBy('contact_id')->limit(50)->pluck('n', 'contact_id');
        $person = Contact::query()->whereIn('id', $buyers->keys()->all())->whereNotNull('phone_bidx')->whereNull('merged_into_id')->get()
            ->sortBy(fn (Contact $c) => [-(int) $buyers[$c->id], (string) $c->id])->first();
        if ($person instanceof Contact) {
            $counts['person'] = true;
            $this->rename($workspace, $person, self::PERSON['store']);
            $used[(string) $person->id] = true;
            $last = Order::query()->where('contact_id', $person->id)->orderByDesc('created_at')->first();
            $number = (string) ($last->number ?? '');
            $at = $now->subDay()->setTime(10, 12);
            $this->chat($wa, $person, $at, [
                ['in', "Hola, ¿cómo va mi pedido {$number}?", 0],
                ['ai', "¡Hola, Valentina! Tu pedido {$number} ya salió de la bodega y llega en 2 a 4 días hábiles. Te avisamos cuando lo entreguen.", 1],
                ['in', 'Perfecto, muchas gracias 🙌', 4],
                ['ai', 'Con gusto. Aquí estoy si necesitas algo más.', 5],
            ]);
            $counts['chats']++;
        }

        // Tarea 1: tres chats que la IA pasó a una persona hace poco.
        $waiting = [
            [35, 'discount', [['in', 'Buenas tardes. Necesito pintar la fachada de un edificio de 5 pisos, serían unos 40 galones de pintura para exteriores.', 0],
                ['in', '¿Me pueden dar un precio especial por cantidad?', 1],
                ['ai', '¡Hola, {first}! Qué buen proyecto. Para pedidos grandes, una persona del equipo te prepara el precio especial. Ya le pasé tu caso y te escribe en un momento.', 2]],
                'Pide un precio especial por unos 40 galones de pintura para exteriores (fachada de un edificio de 5 pisos). Quiere saber el descuento por cantidad y cuándo se lo entregan.'],
            [130, 'complaint', [['in', 'Hola, me llegó el pedido {order} pero uno de los galones venía golpeado y se está saliendo la pintura 😞', 0],
                ['ai', '¡Qué pena, {first}! Lamento mucho lo que pasó. Le paso tu caso a una persona del equipo para que te ayude con el cambio. ¿Me envías una foto del galón, por favor?', 1],
                ['in', 'Ya te la mando. ¿Me lo cambian?', 6]],
                'El pedido {order} llegó con un galón golpeado que se está saliendo. Pide el cambio; se le pidió una foto.'],
            [200, 'pide_humano', [['in', 'Necesito hablar con un asesor, por favor', 0],
                ['ai', 'Claro que sí, {first}. Ya te comunico con alguien del equipo. ¿Me cuentas en qué te podemos ayudar mientras tanto?', 1],
                ['in', 'Quiero saber qué pintura sirve para un baño con mucha humedad, porque la que tengo se está pelando', 3]],
                'Pide hablar con un asesor. Necesita una pintura para un baño con mucha humedad: la que tiene se está pelando.'],
        ];
        foreach ($waiting as [$minutes, $reason, $lines, $summary]) {
            $contact = $this->nextContact($contacts, $used);
            if ($contact === null) {
                break;
            }
            $order = (string) ($orders->firstWhere('contact_id', $contact->id)->number ?? '');
            $fill = fn (string $text): string => strtr($text, ['{first}' => (string) $contact->first_name, '{order}' => $order]);
            $this->chat($wa, $contact, $now->subMinutes($minutes), array_map(fn (array $l) => [$l[0], $fill($l[1]), $l[2]], $lines), ['reason' => $reason, 'summary' => $fill($summary)]);
            $counts['handoffs']++;
        }

        // Hoy: lo que la IA resolvió sola, sin venta.
        $today = [
            ['¿Hacen envíos a Pasto?', '¡Hola, {first}! Sí, enviamos a toda Colombia. A Pasto llega en 3 a 5 días hábiles y el envío es gratis desde $150.000.'],
            ['¿El esmalte sirve para rejas de metal?', 'Sí, {first}. El esmalte sirve para metal y madera. Si la reja tiene óxido, aplica primero un anticorrosivo y después el esmalte.'],
            ['¿Puedo pagar contra entrega?', 'Sí, {first}. En las ciudades principales puedes pagar contra entrega. También recibimos PSE, tarjeta, Nequi y transferencia.'],
        ];
        foreach ($today as $i => [$ask, $reply]) {
            $contact = $this->nextContact($contacts, $used);
            if ($contact === null) {
                break;
            }
            $at = $now->subMinutes(60 * ($i + 1) + 20)->max($now->startOfDay()->addMinutes(5 + $i))->min($now->subMinutes(3));
            $this->chat($wa, $contact, $at, [['in', $ask, 0], ['ai', strtr($reply, ['{first}' => (string) $contact->first_name]), 1]]);
            $counts['chats']++;
        }

        // Tarea 3: ventas del mes pasado y de este, de la IA, del equipo y de una automatización.
        $flow = $this->salesFlow();
        $plan = [];
        foreach (self::SALES as $period => $quota) {
            $pool = $orders->filter(fn (Order $o) => $period === 'last' ? $o->paid_at < $lastTo->utc() : $o->paid_at >= $lastTo->utc())->values();
            foreach (['ai', 'team', 'flow'] as $by) {
                $plan[$period][$by] = $quota[$by];
            }
            foreach ($pool as $i => $order) {
                // Repartidas a lo largo del mes: la automatización, la IA y el equipo se turnan.
                $by = collect([['flow', 'ai', 'team'], ['ai', 'flow', 'team'], ['flow', 'team', 'ai']][$i % 3])->first(fn (string $k) => $plan[$period][$k] > 0 && ($k === 'flow' || ! isset($used[(string) $order->contact_id])));
                $contact = $contacts->get((string) $order->contact_id);
                if ($by === null || ! $contact instanceof Contact || $contact->phone === null || $order->paid_at === null) {
                    continue;
                }
                $plan[$period][$by]--;
                $item = $items->get($order->id)?->first();
                $product = (string) ($item->name ?? 'pintura para interiores');
                $price = '$'.number_format((float) ($item->unit_price ?? $order->total_ws), 0, ',', '.');
                $paid = CarbonImmutable::instance($order->paid_at)->setTimezone($now->getTimezone());
                if ($by === 'flow') {
                    $this->flowSale($wa, $flow, $contact, $order, $paid, $checkout);
                } elseif ($by === 'ai') {
                    $used[(string) $contact->id] = true;
                    $this->aiSale($workspace, $wa, $site, $contact, $order, $paid, $product, $price, $checkout);
                    $counts['chats']++;
                } else {
                    $used[(string) $contact->id] = true;
                    $this->teamSale($wa, $contact, $order, $paid, $product, $checkout);
                    $counts['chats']++;
                }
                $counts['sales']++;
            }
        }
    }

    /**
     * @param  array<string, true>  $used
     * @param  array{handoffs: int, chats: int, sales: int, person: bool}  $counts
     */
    private function services(Workspace $workspace, ChannelAccount $wa, CarbonImmutable $now, array &$used, array &$counts): void
    {
        $chatted = Conversation::query()->pluck('contact_id')->map(fn ($v) => (string) $v)->flip()->all();
        $open = Lead::query()->whereNotIn('stage', ['won', 'lost'])->whereNotNull('contact_id')->orderBy('created_at')->orderBy('id')->get();
        $contacts = Contact::query()->whereIn('id', $open->pluck('contact_id')->unique()->all())->get()->keyBy('id');

        // Tarea 5: un lead abierto que llegó por WhatsApp (con su chat) es la persona que se busca.
        $lead = $open->first(fn (Lead $l) => $l->origin === 'whatsapp' && isset($chatted[(string) $l->contact_id]));
        $person = $lead instanceof Lead ? $contacts->get((string) $lead->contact_id) : null;
        if ($person instanceof Contact) {
            $counts['person'] = true;
            $this->rename($workspace, $person, self::PERSON['services']);
            $used[(string) $person->id] = true;
        }

        $serviceOf = fn (Contact $c): string => mb_strtolower((string) ($open->firstWhere('contact_id', $c->id)->service ?? 'la cita'));
        $waiting = [
            [35, 'no_answer', [['in', 'Hola, quiero agendar {service}, pero solo puedo los sábados en la tarde. ¿Hay alguna opción?', 0],
                ['ai', '¡Hola, {first}! Los sábados atendemos solo en la mañana. Le paso tu caso a una persona del equipo para ver si hay una opción para ti; te escribe en un momento.', 1]],
                'Quiere {service} y solo puede los sábados en la tarde (los sábados se atiende en la mañana). Busca una excepción o la primera hora que le sirva.'],
            [130, 'no_answer', [['in', 'Buenas. Me hicieron {service} la semana pasada y quiero saber si la garantía cubre una revisión', 0],
                ['ai', 'Hola, {first}. Para revisar tu caso y la garantía te comunico con alguien del equipo. Ya le dejé tus datos.', 1],
                ['in', 'Listo, quedo atento', 4]],
                'Le hicieron {service} la semana pasada. Pregunta si la garantía cubre una revisión.'],
            [200, 'discount', [['in', '¿Me pueden dar un descuento si pago {service} de contado?', 0],
                ['ai', 'Buena pregunta, {first}. Los descuentos los aprueba el equipo: ya le pasé tu pregunta y te responden en un momento.', 1]],
                'Pide un descuento por pagar {service} de contado.'],
        ];
        foreach ($waiting as [$minutes, $reason, $lines, $summary]) {
            $contact = $this->nextContact($contacts, $used, $chatted);
            if ($contact === null) {
                break;
            }
            $fill = fn (string $text): string => strtr($text, ['{first}' => (string) $contact->first_name, '{service}' => $serviceOf($contact)]);
            $this->chat($wa, $contact, $now->subMinutes($minutes), array_map(fn (array $l) => [$l[0], $fill($l[1]), $l[2]], $lines), ['reason' => $reason, 'summary' => $fill($summary)]);
            $counts['handoffs']++;
        }

        $today = [
            ['Hola, ¿cuánto cuesta {service}?', '¡Hola, {first}! El valor de {service} depende de lo que necesites y lo vemos en la primera cita. ¿Quieres que te comparta los horarios de esta semana?'],
            ['¿Tienen parqueadero?', 'Sí, {first}. Hay parqueadero en el edificio; el primer piso es para visitantes.'],
            ['¿Atienden con cita o puedo llegar?', 'Atendemos con cita, {first}, así no tienes que esperar. Si quieres, te comparto los horarios de esta semana.'],
        ];
        foreach ($today as $i => [$ask, $reply]) {
            $contact = $this->nextContact($contacts, $used, $chatted);
            if ($contact === null) {
                break;
            }
            $fill = fn (string $text): string => strtr($text, ['{first}' => (string) $contact->first_name, '{service}' => $serviceOf($contact)]);
            $at = $now->subMinutes(60 * ($i + 1) + 20)->max($now->startOfDay()->addMinutes(5 + $i))->min($now->subMinutes(3));
            $this->chat($wa, $contact, $at, [['in', $fill($ask), 0], ['ai', $fill($reply), 1]]);
            $counts['chats']++;
        }

        // Tarea 3: leads ganados que llegaron por WhatsApp, el mes pasado y en este.
        [$lastFrom, $lastTo] = MoneyGenerated::month($workspace, $now->startOfMonth()->subDay());
        foreach ([[$lastFrom, $lastTo, 4], [$lastTo, $now, 2]] as [$from, $to, $want]) {
            $have = Lead::query()->where('origin', 'whatsapp')->where('stage', 'won')->where('won_at', '>=', $from->utc())->where('won_at', '<', $to->utc())->count();
            $candidates = Lead::query()->where('origin', 'whatsapp')->whereNotIn('stage', ['won', 'lost'])->whereNotIn('contact_id', array_keys($used))
                ->orderBy('created_at')->orderBy('id')->limit(max(0, $want - $have))->get();
            foreach ($candidates as $won) {
                $at = $this->between($from, $to->min($now->subHour()));
                $won->forceFill(['stage' => 'won', 'won_at' => $at->utc(), 'stage_changed_at' => $at->utc(), 'last_activity_at' => $at->utc()])->save();
                DB::table('lead_activities')->insert(['workspace_id' => $workspace->id, 'lead_id' => $won->id, 'kind' => 'stage', 'actor' => $this->ownerId,
                    'data' => json_encode(['to' => 'won'], JSON_UNESCAPED_UNICODE), 'created_at' => $at->utc()]);
                Contact::query()->whereKey($won->contact_id)->update(['lifecycle_stage' => 'customer']);
                $counts['sales']++;
            }
        }
    }

    /**
     * Un chat de WhatsApp: `in` es el cliente, `ai` el agente (con su turno) y `team` la persona dueña del espacio de
     * trabajo. Con `handoff`, la IA lo pasa a una persona en su último mensaje (con el resumen como nota).
     *
     * @param  list<array{0: string, 1: string, 2: int}>  $lines  quién, texto y minutos desde `$start`
     * @param  array{reason: string, summary: string}|null  $handoff
     * @param  bool  $waiting  con `handoff`: el chat queda esperando a una persona (si no, ya lo atendió y se cerró)
     * @return list<Message> los mensajes, en orden
     */
    private function chat(ChannelAccount $wa, Contact $contact, CarbonImmutable $start, array $lines, ?array $handoff = null, ?string $cartId = null, bool $waiting = true): array
    {
        $waiting = $waiting && $handoff !== null;
        $last = $start->addMinutes($lines[count($lines) - 1][2]);
        $firstOut = collect($lines)->first(fn (array $l) => $l[0] !== 'in');
        $lastIn = collect($lines)->last(fn (array $l) => $l[0] === 'in');
        $lastOut = collect($lines)->last(fn (array $l) => $l[0] !== 'in');
        $trailingIn = $lines[count($lines) - 1][0] === 'in';
        $conversation = Conversation::query()->create([
            'workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $wa->id,
            'status' => $waiting ? 'open' : 'closed', 'ai_mode' => $waiting ? 'off' : 'auto', 'ai_hold' => $waiting ? 'handoff' : null,
            'handoff_reason' => $waiting ? $handoff['reason'] : null, 'handoff_summary' => $waiting ? $handoff['summary'] : null,
            'opened_at' => $start->utc(), 'last_inbound_at' => $lastIn !== null ? $start->addMinutes($lastIn[2])->utc() : null,
            'last_outbound_at' => $lastOut !== null ? $start->addMinutes($lastOut[2])->utc() : null, 'last_message_at' => $last->utc(),
            'window_expires_at' => $lastIn !== null ? $start->addMinutes($lastIn[2])->addDay()->utc() : null,
            'first_response_seconds' => $firstOut !== null ? $firstOut[2] * 60 + 20 : null,
            'unread_count' => $waiting ? ($trailingIn ? 2 : 1) : 0,
            'awaiting_since' => $waiting ? $start->addMinutes($lastOut[2] ?? 0)->utc() : null,
            'resolved_at' => $waiting ? null : $last->addMinutes(30)->utc(),
        ]);
        $messages = [];
        $inbound = null;
        foreach ($lines as $i => [$who, $text, $minute]) {
            $at = $start->addMinutes($minute)->addSeconds($who === 'in' ? 0 : 20);
            $message = $this->message($conversation, $wa, $who === 'in' ? 'in' : 'out', $text, $at);
            $messages[] = $message;
            if ($who === 'in') {
                $inbound = $message;

                continue;
            }
            $this->event($conversation, 'message', $who === 'ai' ? 'ai' : $this->ownerId, ['message' => $message->publicId(), 'type' => 'text'], $at);
            if ($who === 'ai') {
                $isHandoff = $handoff !== null && $i === array_key_last(array_filter($lines, fn (array $l) => $l[0] === 'ai'));
                $turn = AgentTurn::query()->create([
                    'workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'inbound_message_id' => $inbound?->id,
                    'mode' => 'auto', 'is_test' => false, 'status' => $isHandoff ? 'handoff' : 'replied', 'handoff_reason' => $isHandoff ? $handoff['reason'] : null,
                    'reply_message_id' => $message->id, 'cart_id' => $cartId, 'tokens_in' => 0, 'tokens_out' => 0, 'tokens_cached' => 0, 'latency_ms' => 2400,
                ]);
                $turn->forceFill(['created_at' => $at->utc(), 'updated_at' => $at->utc()])->save();
                if ($isHandoff) {
                    $this->event($conversation, 'handoff', 'ai', ['reason' => $handoff['reason']], $at);
                    $note = ConversationNote::query()->create(['workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => null, 'body' => $handoff['summary']]);
                    $note->forceFill(['created_at' => $at->utc(), 'updated_at' => $at->utc()])->save();
                }
            }
        }

        return $messages;
    }

    private function message(Conversation $conversation, ChannelAccount $wa, string $direction, string $text, CarbonImmutable $at): Message
    {
        $message = new Message;
        $message->forceFill([
            'workspace_id' => $conversation->workspace_id, 'contact_id' => $conversation->contact_id, 'channel_account_id' => $wa->id, 'channel' => 'whatsapp',
            'provider' => $wa->provider, 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'conversation_id' => $conversation->id,
            'status' => $direction === 'in' ? 'received' : 'read', 'payload' => ['type' => 'text', 'text' => $text], 'queued_at' => $at->utc(),
            'sent_at' => $direction === 'out' ? $at->utc() : null, 'delivered_at' => $direction === 'out' ? $at->addSeconds(3)->utc() : null,
            'idempotency_key' => 'demo:val:'.$conversation->id.':'.(++$this->seq), 'created_at' => $at->utc(), 'updated_at' => $at->utc(),
        ])->save();

        return $message;
    }

    /** @param array<string, mixed> $data */
    private function event(Conversation $conversation, string $kind, string $actor, array $data, CarbonImmutable $at): void
    {
        ConversationEvent::record((string) $conversation->workspace_id, (string) $conversation->id, $kind, $actor, $data)->forceFill(['created_at' => $at->utc()])->save();
    }

    /** Venta de la IA: armó el carrito en el chat y la persona pagó (`MoneyGenerated`: el carrito del turno → el pedido). */
    private function aiSale(Workspace $workspace, ChannelAccount $wa, ?Site $site, Contact $contact, Order $order, CarbonImmutable $paid, string $product, string $price, string $checkout): void
    {
        $first = (string) $contact->first_name;
        $cart = new Cart;
        $cart->forceFill(['workspace_id' => $workspace->id, 'site_id' => $site?->id, 'token' => 'demo-'.Str::lower((string) Str::ulid()), 'contact_id' => $contact->id,
            'items' => [['name' => $product, 'qty' => 1]], 'items_count' => 1, 'subtotal' => (string) $order->total_ws, 'subtotal_ws' => (string) $order->total_ws, 'currency' => 'COP',
            'status' => 'converted', 'order_id' => $order->id, 'last_activity_at' => $paid->utc(), 'created_at' => $paid->subHours(2)->utc(), 'updated_at' => $paid->utc()])->save();
        $scripts = [
            [['in', "Hola, ¿tienen {$product}?", 0], ['ai', "¡Hola, {$first}! Sí, tenemos {$product} disponible a {$price}. ¿Te armo el carrito para que pagues en línea?", 1],
                ['in', 'Sí, por favor', 6], ['ai', "Listo, aquí lo tienes: {$checkout}. Puedes pagar con PSE, Nequi o tarjeta.", 7]],
            [['in', 'Buenas, necesito pintar un cuarto de 3 x 4 metros. ¿Qué me recomiendan?', 0],
                ['ai', "¡Hola, {$first}! Para un cuarto de ese tamaño, con dos manos, te alcanza un galón. Te recomiendo {$product} ({$price}). ¿Te lo agrego al carrito?", 1],
                ['in', 'Dale', 9], ['ai', "Aquí está tu carrito: {$checkout}. Si pagas hoy, sale mañana.", 10]],
        ];
        $this->chat($wa, $contact, $paid->subMinutes(95), $scripts[$this->rng->getInt(0, 1)], null, (string) $cart->id);
    }

    /** Venta del equipo: la IA lo pasó, alguien respondió con el enlace y la persona compró (`orders.attributed_message_id`). */
    private function teamSale(ChannelAccount $wa, Contact $contact, Order $order, CarbonImmutable $paid, string $product, string $checkout): void
    {
        $first = (string) $contact->first_name;
        $messages = $this->chat($wa, $contact, $paid->subMinutes(180), [
            ['in', 'Hola, quiero pintar la sala y el comedor pero no sé qué color elegir. ¿Me asesoran?', 0],
            ['ai', "¡Hola, {$first}! Con gusto. Te paso con una persona del equipo que te ayuda a elegir el color.", 1],
            ['team', "Hola, {$first}. Para la sala y el comedor te recomiendo un tono cálido claro en acabado mate; se ve muy bien con luz natural. Te dejo {$product} aquí: {$checkout}", 40],
            ['in', '¡Me encantó! Ya lo compré, gracias', 150],
        ], ['reason' => 'pide_humano', 'summary' => 'Quiere asesoría para elegir el color de la sala y el comedor.'], waiting: false);
        $order->forceFill(['attributed_message_id' => $messages[2]->id])->save();
    }

    /** Venta de una automatización: el mensaje de «Segunda compra» con clic antes del pedido. */
    private function flowSale(ChannelAccount $wa, Flow $flow, Contact $contact, Order $order, CarbonImmutable $paid, string $checkout): void
    {
        $clicked = $paid->subHours($this->rng->getInt(2, 30));
        $message = new Message;
        $message->forceFill([
            'workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id, 'channel_account_id' => $wa->id, 'channel' => 'whatsapp', 'provider' => $wa->provider,
            'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'source_id' => $flow->id, 'flow_id' => $flow->id, 'status' => 'read',
            'payload' => ['type' => 'text', 'text' => '¡Hola, '.(string) $contact->first_name.'! Gracias por tu compra. Para tu próximo proyecto tienes un 10 % de descuento: '.$checkout],
            'queued_at' => $clicked->subHour()->utc(), 'sent_at' => $clicked->subHour()->utc(), 'delivered_at' => $clicked->subHour()->utc(), 'clicked_at' => $clicked->utc(),
            'idempotency_key' => 'demo:val:flow:'.$order->id, 'created_at' => $clicked->subHour()->utc(), 'updated_at' => $clicked->utc(),
        ])->save();
        $order->forceFill(['attributed_message_id' => $message->id, 'attributed_flow_id' => $flow->id])->save();
    }

    /** La automatización «Segunda compra» encendida (sin ella, el dinero generado sería solo el de los chats). */
    private function salesFlow(): Flow
    {
        $owner = $this->ownerId !== '' ? $this->ownerId : null;
        try {
            return app(CreateFlowFromLibrary::class)->handle('second_purchase', true, $owner)['flow'];
        } catch (Throwable) {
            // Si no se puede prender (le falta un canal), queda publicada y sus ventas cuentan igual.
            return app(CreateFlowFromLibrary::class)->handle('second_purchase', false, $owner)['flow'];
        }
    }

    /** @param array{0: string, 1: string} $name */
    private static function email(array $name): string
    {
        return Str::lower(Str::ascii($name[0].'.'.$name[1])).'@correo.test';
    }

    /** @param array{0: string, 1: string} $name */
    private function rename(Workspace $workspace, Contact $contact, array $name): void
    {
        $email = self::email($name);
        $contact->forceFill(['first_name' => $name[0], 'last_name' => $name[1], 'email' => $email, 'email_bidx' => BlindIndex::email($workspace->id, $email),
            'name_prefix_bidx' => IdentityResolver::namePrefixes($workspace->id, $name[0].' '.$name[1])])->save();
    }

    /**
     * El siguiente contacto con teléfono que no tiene un chat de la demo de validación (ni de antes, si se pasan).
     *
     * @param  Collection<array-key, Contact>  $contacts
     * @param  array<string, true>  $used
     * @param  array<string, int>  $skip
     */
    private function nextContact(Collection $contacts, array &$used, array $skip = []): ?Contact
    {
        $contact = $contacts->first(fn (Contact $c) => $c->phone !== null && ! isset($used[(string) $c->id]) && ! isset($skip[(string) $c->id]));
        if ($contact instanceof Contact) {
            $used[(string) $contact->id] = true;
        }

        return $contact;
    }

    /** Una hora de negocio entre dos fechas (de 8:00 a 17:00, en la zona del espacio de trabajo). */
    private function between(CarbonImmutable $from, CarbonImmutable $to): CarbonImmutable
    {
        $days = max(0, (int) $from->diffInDays($to) - 1);
        $at = $from->addDays($this->rng->getInt(0, $days))->setTime($this->rng->getInt(8, 16), [0, 15, 30, 45][$this->rng->getInt(0, 3)]);

        return $at->greaterThanOrEqualTo($to) ? $to->subHour() : $at;
    }
}
