<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Http;

use App\Domain\Capture\Forms\FormAnswers;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Queries\ContactChats;
use App\Domain\Payments\Support\PaymentLinks;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Close\CardExtras;
use App\Domain\Services\Leads\Close\LostHint;
use App\Domain\Services\Leads\Close\LostReasons;
use App\Domain\Services\Leads\Jobs\WinLeadFromOrder;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Models\LeadTask;
use App\Domain\Services\Leads\Qualification\Qualification;
use App\Domain\Services\Leads\Support\LeadFacts;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\PastSale;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\Decimal;
use App\Support\Tenancy\CurrentWorkspace;

/** Forma de un lead para la SPA. Cifras y textos salen del lead; nada se calcula en el navegador. */
final class LeadPresenter
{
    /**
     * @param  iterable<int, Lead>  $leads
     * @return list<array<string, mixed>>
     */
    public static function rows(Workspace $workspace, iterable $leads): array
    {
        $list = collect($leads);
        $contacts = Contact::query()->whereIn('id', $list->pluck('contact_id')->unique()->values()->all())->get()->keyBy('id');
        $users = User::query()->whereIn('id', $list->pluck('owner_id')->filter()->unique()->values()->all())->get(['id', 'name'])->keyBy('id');
        // K2 (0.27.0): la tarjeta dice el último mensaje del chat y lleva «Abrir chat», con los permisos de la bandeja.
        $chats = app(ContactChats::class)->forViewer($list->pluck('contact_id')->map(fn ($id) => (string) $id)->unique()->values()->all(), 1);
        $orders = self::previousOrders($list->all());
        $paid = LeadMoney::paid($workspace->id, array_values($list->map(fn (Lead $l) => $l->id)->all()));
        // 0.92.0: lo que le falta a su etapa y en qué va, para todas a la vez.
        $extras = CardExtras::for($workspace, $list, $contacts);

        return array_values($list->map(fn (Lead $l) => self::row($workspace, $l, $contacts->get($l->contact_id), $l->owner_id !== null ? $users->get($l->owner_id) : null, $paid[$l->id] ?? null)
            + ['previous_order' => $orders[$l->id] ?? null, 'chat' => $chats[(string) $l->contact_id] ?? null] + ($extras[$l->id] ?? []))->all());
    }

    /**
     * El pedido con el que ya se había ganado un lead que salió de ganado (0.84.0), si sigue siendo una venta: al volver, la pantalla
     * pregunta si es esa misma. Una consulta para todos.
     *
     * @param  array<int, Lead>  $leads
     * @return array<string, array{number: string|null, amount: string}>
     */
    private static function previousOrders(array $leads): array
    {
        $ids = [];
        foreach ($leads as $l) {
            if ($l->won_at === null && isset($l->last_win['order'])) {
                $ids[$l->id] = $l->last_win['order'];
            }
        }
        $orders = $ids === [] ? collect() : Order::query()->whereIn('id', array_values(array_unique($ids)))->get(['id', 'number', 'status', 'paid_at', 'contact_id', 'total_ws'])
            ->filter(fn (Order $o) => WinLeadFromOrder::isSale($o))->keyBy('id');

        return array_filter(array_map(fn (string $id): ?array => $orders->has($id) ? ['number' => $orders[$id]->number !== null ? (string) $orders[$id]->number : null, 'amount' => Decimal::of((string) ($orders[$id]->total_ws ?? '0'))] : null, $ids));
    }

    /**
     * @param  string|null  $paid  lo que ha pagado por los cobros que cuentan en él (`LeadMoney::paid`)
     * @return array<string, mixed>
     */
    public static function row(Workspace $workspace, Lead $l, ?Contact $contact, ?User $owner, ?string $paid): array
    {
        $name = $contact?->displayName() ?? '';

        return [
            'id' => $l->publicId(),
            'stage' => $l->stage,
            'pipeline_id' => $l->pipeline_id !== null ? 'lpl_'.$l->pipeline_id : null,
            'contact' => $contact !== null ? [
                'id' => $contact->publicId(),
                'name' => $name !== '' ? $name : null,
                'city' => is_string($contact->getAttribute('city')) ? $contact->getAttribute('city') : null,
            ] : null,
            'service' => $l->service,
            'value' => $l->value_ws,
            // 0.85.0: lo pagado y si lo ganó un pago: entonces en las ventas cuenta lo pagado, no el valor.
            'paid' => $paid,
            'won_by_payment' => (bool) $l->won_by_payment,
            'currency' => $workspace->currency,
            'owner' => $owner !== null ? ['id' => $owner->publicId(), 'name' => $owner->name] : null,
            'score' => $l->score,
            'temperature' => $l->temperature,
            'origin' => $l->origin,
            'channel' => is_string($l->source['channel'] ?? null) ? $l->source['channel'] : null,
            'channel_label' => LeadFacts::channelLabel(is_string($l->source['channel'] ?? null) ? $l->source['channel'] : null),
            'next_step' => $l->next_step,
            'next_step_at' => $l->next_step_at?->toIso8601String(),
            'stage_changed_at' => $l->stage_changed_at?->toIso8601String(),
            'first_response_at' => $l->first_response_at?->toIso8601String(),
            'last_activity_at' => $l->last_activity_at?->toIso8601String(),
            'won_at' => $l->won_at?->toIso8601String(),
            'lost_at' => $l->lost_at?->toIso8601String(),
            // 0.92.0: el motivo de la lista del negocio (su nombre va en `lost_label`) y, aparte, lo que se escribió.
            'lost_reason_key' => $l->lost_reason_key,
            'lost_reason' => $l->lost_reason,
            // 0.84.0: lo ganó un pedido de la tienda, que cuenta solo.
            'won_order' => $l->won_order_id !== null,
            'created_at' => $l->created_at?->toIso8601String(),
        ];
    }

    /**
     * El lead del contacto en el panel lateral del chat de la bandeja: etapa, temperatura y la
     * ficha que llenó la IA con sus frases de origen. `can_open`: si quien mira puede abrir el lead.
     *
     * @return array<string, mixed>
     */
    public static function panel(Lead $l, bool $canOpen): array
    {
        $pipeline = Pipelines::for($l);
        $stage = $pipeline->stage($l->stage);
        $owner = $l->owner_id !== null ? User::query()->find($l->owner_id, ['id', 'name']) : null;
        $asks = CardExtras::asks(app(CurrentWorkspace::class)->get(), $l, null);

        return [
            // 0.92.0: lo que le falta a su etapa, para completarlo desde el chat, y el motivo que se leyó por si se pierde.
            'asks' => $asks,
            'missing' => array_column($asks['fields'] ?? [], 'label'),
            'lost_hint' => LostHint::for($l, LostReasons::for($l->workspace_id)),
            'id' => $l->publicId(),
            'stage' => $l->stage,
            'stage_label' => $stage['label'] ?? $l->stage,
            'service' => $l->service,
            'score' => $l->score,
            'temperature' => $l->temperature,
            'owner' => $owner !== null ? ['id' => $owner->publicId(), 'name' => $owner->name] : null,
            'brief' => LeadBrief::present($l->brief),
            'brief_updated_at' => $l->brief_updated_at?->toIso8601String(),
            'qualification' => Qualification::present($l->qualification),
            'can_open' => $canOpen,
            // 0.41.0: las etapas para moverlo desde el chat (Ganado y Perdido piden el valor o el motivo).
            'stages' => array_values(array_map(fn (array $s) => ['key' => (string) $s['key'], 'label' => (string) $s['label'], 'kind' => (string) $s['kind']], $pipeline->stages)),
            'value' => $l->value_ws,
            'paid' => PastSale::paidByLinks($l),
            'won_by_payment' => (bool) $l->won_by_payment,
            'won_at' => $l->won_at?->toIso8601String(),
            'won_order' => $l->won_order_id !== null,
            'previous_order' => self::previousOrders([$l])[$l->id] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    public static function detail(Workspace $workspace, Lead $l): array
    {
        $contact = Contact::query()->find($l->contact_id);
        $owner = $l->owner_id !== null ? User::query()->find($l->owner_id, ['id', 'name']) : null;
        $activities = LeadActivity::query()->where('lead_id', $l->id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get();
        $actors = User::query()->whereIn('id', $activities->pluck('actor')->filter(fn ($a) => ! in_array($a, ['system', 'ai', 'user', 'api'], true))->unique()->values()->all())->get(['id', 'name'])->keyBy('id');
        $source = (array) ($l->source ?? []);
        $asks = CardExtras::asks($workspace, $l, $contact);
        $reasons = LostReasons::for($workspace->id);

        return self::row($workspace, $l, $contact, $owner, PastSale::paidByLinks($l)) + [
            // 0.92.0: lo que le falta a su etapa, para completarlo aquí; por qué se perdió, o el motivo que se leyó por si se pierde.
            'asks' => $asks,
            'missing' => array_column($asks['fields'] ?? [], 'label'),
            'lost_label' => $reasons->label($l->lost_reason_key),
            'lost_hint' => LostHint::for($l, $reasons),
            'previous_order' => self::previousOrders([$l])[$l->id] ?? null,
            // K2 (0.27.0): «Abrir chat» y los últimos mensajes en el panel del lead (null sin la bandeja).
            'chat' => app(ContactChats::class)->forViewer([(string) $l->contact_id])[(string) $l->contact_id] ?? null,
            'pipeline_stages' => Pipelines::for($l)->stages,
            // Cobros (0.51.0): «Cobrar» un pago o un anticipo con Mercado Pago o Wompi y los enlaces de la persona.
            'charges' => $contact !== null ? PaymentLinks::panel($contact) : null,
            'email' => $contact?->email,
            'phone' => $contact?->phone,
            'source' => array_intersect_key($source, array_flip(['channel', 'utm_source', 'utm_medium', 'utm_campaign', 'page', 'form_name', 'referrer_host'])) + [
                'has_gclid' => isset($source['gclid']) || isset($source['gbraid']) || isset($source['wbraid']),
                'has_fbclid' => isset($source['fbclid']),
                'is_test' => ($source['test'] ?? null) === '1', // 0.69.5: de la herramienta de pruebas de Meta
                'is_recovered' => ($source['recovered'] ?? null) === '1', // 0.80.0: Meta no lo entregó y se trajo después
            ],
            // Lo que respondió en los formularios del sitio, de los anuncios y de las páginas de captura (0.75.0).
            'form_answers' => FormAnswers::forLead($l),
            'score_reasons' => array_map(fn (array $r) => [
                'signal' => (string) ($r['signal'] ?? ''),
                'points' => (int) ($r['points'] ?? 0),
                'at' => $r['at'] ?? null,
                'detail' => $r['detail'] ?? null,
                'reason' => $r['reason'] ?? null,
            ], $l->score_reasons ?? []),
            'brief' => LeadBrief::present($l->brief),
            'brief_updated_at' => $l->brief_updated_at?->toIso8601String(),
            'qualification' => Qualification::present($l->qualification),
            'tasks' => LeadTask::query()->where('lead_id', $l->id)->orderByRaw("status = 'done'")->orderBy('due_at')->limit(20)->get()
                ->map(fn (LeadTask $t) => LeadTaskController::present($t))->values()->all(),
            'offline_conversion_at' => $l->offline_conversion_at?->toIso8601String(),
            'external_crm_id' => $l->external_crm_id,
            'activities' => $activities->map(function (LeadActivity $a) use ($actors): array {
                $data = array_diff_key((array) ($a->data ?? []), ['before' => true]); // cómo estaba, para «Deshacer»
                if ($a->kind === 'note' && is_string($data['body'] ?? null)) {
                    try {
                        $data['body'] = decrypt($data['body']);
                    } catch (\Throwable) {
                        $data['body'] = null;
                    }
                }
                $actor = $actors->get($a->actor);

                return [
                    'id' => $a->id,
                    'kind' => $a->kind,
                    'actor' => in_array($a->actor, ['system', 'ai', 'api'], true) ? $a->actor : 'user',
                    'actor_name' => $actor?->name,
                    'data' => $data,
                    'at' => $a->created_at->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }
}
