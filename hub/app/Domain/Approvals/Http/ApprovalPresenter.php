<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Http;

use App\Domain\Approvals\ApprovalGate;
use App\Domain\Approvals\Facts\SeenWords;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\ApprovalLink;
use App\Domain\Approvals\Support\ApprovalPeople;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Approvals\Support\CurrentApproval;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;

/** Las aprobaciones para el panel (0.94.0). Lo que se aprueba lo dice en palabras `SeenWords`, lo mismo que en la página del enlace. */
final class ApprovalPresenter
{
    /**
     * Cómo va la aprobación de cada campaña: para la lista, el calendario y la revisión.
     *
     * @param  list<Campaign>  $campaigns
     * @return array<string, array<string, mixed>> por `campaigns.id`; sin nada si no tiene
     */
    public static function states(Workspace $workspace, array $campaigns): array
    {
        return array_map(fn (ApprovalItem $item): array => self::state($workspace, $item), CurrentApproval::many(array_map(fn (Campaign $c): string => (string) $c->id, $campaigns)));
    }

    /**
     * Para la ficha y el asistente: cómo va, y qué le toca a quien la mira antes de programarla. `ask`: hay que pedirla. `sign`: al programarla
     * queda aprobada por esa persona. null: nada. Es lo mismo que diría `ApprovalGate::check`. `approval_why`: la regla del negocio en
     * palabras y a quién pedírsela, cuando nadie la ha pedido.
     *
     * @return array{approval: array<string, mixed>|null, approval_need: string|null, approval_why: string|null}
     */
    public static function detail(Workspace $workspace, Campaign $campaign, ?string $userId): array
    {
        $item = CurrentApproval::many([(string) $campaign->id])[(string) $campaign->id] ?? null;
        $free = $campaign->status !== Campaign::DRAFT || ($item === null ? ! ApprovalRule::required($workspace) : $item->status === ApprovalItem::APPROVED);
        $need = $free ? null : ($userId !== null && ApprovalRule::answers($workspace, $item?->request, $userId) ? 'sign' : 'ask');

        return [
            'approval' => $item === null ? null : self::state($workspace, $item),
            'approval_need' => $need,
            'approval_why' => $item === null && $need === 'ask' ? ApprovalGate::reason($workspace, null) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function state(Workspace $workspace, ApprovalItem $item): array
    {
        $approved = $item->status === ApprovalItem::APPROVED;

        return [
            'id' => $item->publicId(),
            'request' => $item->request?->publicId(),
            'status' => $item->status,
            'who' => Approver::first($item->answered_name ?? $item->request?->approver_name),
            'channel' => $item->request?->channel,
            'on_approve' => $item->request?->on_approve,
            'asked_at' => $item->created_at?->toIso8601String(),
            'due_at' => $item->due_at?->toIso8601String(),
            'answered_at' => $item->answered_at?->toIso8601String(),
            'comment' => $item->status === ApprovalItem::CHANGES ? $item->comment : null,
            // Qué le falta, con las mismas palabras que diría al programarla.
            'message' => $approved ? null : ApprovalGate::reason($workspace, $item),
            'outcome' => $approved ? $item->outcome : null,
            'outcome_note' => $approved ? $item->outcome_note : null,
        ];
    }

    /**
     * Un pedido completo: para quien aprueba en la app y para quien la pidió.
     *
     * @param  bool  $manages  puede ver y repetir el enlace
     * @return array<string, mixed>
     */
    public static function request(Workspace $workspace, ApprovalRequest $request, User $user, bool $manages): array
    {
        $items = $request->items->values();
        $waiting = $items->where('status', ApprovalItem::WAITING);
        $previous = ApprovalItem::query()->whereIn('id', $items->pluck('previous_id')->filter()->all())->get()->keyBy('id');

        return [
            'id' => $request->publicId(),
            'channel' => $request->channel,
            'on_approve' => $request->on_approve,
            'person' => $request->approver_name,
            'who' => Approver::first($request->approver_name),
            'to_me' => $request->approver_id === $user->id,
            'can_answer' => $waiting->isNotEmpty() && ApprovalRule::answers($workspace, $request, $user->id),
            'asked_by' => $request->requested_by === null ? null : User::query()->whereKey($request->requested_by)->value('name'),
            'asked_at' => $request->created_at?->toIso8601String(),
            'sent_at' => $request->sent_at?->toIso8601String(),
            'can_email' => PlatformMail::available(),
            'share' => $manages && $waiting->isNotEmpty() ? self::share($workspace, $request) : null,
            'items' => $items->map(fn (ApprovalItem $i): array => self::copy($i, $previous->get((string) $i->previous_id)))->all(),
        ];
    }

    /**
     * Con qué se le manda: el enlace y el mensaje listo para el WhatsApp de quien la pide.
     *
     * @return array{link: string, contact: string|null, text: string, whatsapp: string|null}
     */
    private static function share(Workspace $workspace, ApprovalRequest $request): array
    {
        $link = ApprovalLink::url($workspace, $request);
        $items = $request->items->where('status', ApprovalItem::WAITING)->values();
        $first = $items->first();
        $business = PlatformMail::fromName($workspace);
        $name = Approver::first($request->approver_name);
        $text = SeenWords::sentence($items->count() === 1 && $first !== null
            ? __('Hola, :name. Te dejé lista una campaña de :business para que la apruebes: :line. La ves y respondes aquí, sin crear una cuenta: :link', ['name' => $name, 'business' => $business, 'line' => SeenWords::line($first->seen), 'link' => $link])
            : __('Hola, :name. Te dejé listas :count campañas de :business para que las apruebes. Las ves y respondes aquí, sin crear una cuenta: :link', ['name' => $name, 'business' => $business, 'count' => $items->count(), 'link' => $link]));
        $phone = $request->channel === ApprovalRequest::WHATSAPP ? (string) $request->approver_contact : '';

        return ['link' => $link, 'contact' => $phone !== '' ? Phone::display($phone) : $request->approver_contact, 'text' => $text,
            'whatsapp' => $phone !== '' ? 'https://wa.me/'.preg_replace('/\D+/', '', $phone).'?text='.rawurlencode($text) : null];
    }

    /**
     * Una campaña con todo lo que se ve de ella: el mensaje, los datos y qué cambió desde la última vez.
     *
     * @return array<string, mixed>
     */
    public static function copy(ApprovalItem $item, ?ApprovalItem $previous = null): array
    {
        $seen = $item->seen;
        $campaign = $item->campaign;
        $open = $item->status === ApprovalItem::WAITING;

        return [
            'id' => $item->publicId(),
            'campaign' => $campaign === null ? null : ['id' => $campaign->publicId(), 'name' => $campaign->name, 'status' => $campaign->status],
            'title' => $seen['title'],
            'channel' => $seen['channel'],
            'facts' => SeenWords::facts($seen, $open ? CarbonImmutable::now() : null),
            'versions' => SeenWords::messages($seen),
            'changes' => $previous === null ? [] : SeenWords::changes($previous->seen, $seen),
            'fingerprint' => $open ? $item->fingerprint : null,
            // Sin fecha empieza a salir apenas la aprueben.
            'dated' => $seen['when']['mode'] !== 'now',
        ] + self::answer($item);
    }

    /**
     * Quién respondió, cuándo, desde dónde y qué pasó.
     *
     * @return array<string, mixed>
     */
    public static function answer(ApprovalItem $item): array
    {
        return [
            'status' => $item->status,
            'due_at' => $item->due_at?->toIso8601String(),
            'answered_at' => $item->answered_at?->toIso8601String(),
            'answered_name' => $item->answered_name,
            'answered_from' => $item->answered_from,
            'comment' => $item->comment,
            'outcome' => $item->outcome,
            'outcome_note' => $item->outcome_note,
            'changed' => match (true) {
                isset($item->changed['parts']) && $item->changed['parts'] !== [] => SeenWords::parts((array) $item->changed['parts']),
                isset($item->changed['grew']) => __('cuántas personas son'),
                default => null,
            },
            'closed_at' => $item->closed_at?->toIso8601String(),
        ];
    }

    /**
     * La regla del negocio y quiénes aprueban.
     *
     * @return array<string, mixed>
     */
    public static function rule(Workspace $workspace, User $user, bool $manages): array
    {
        $team = ApprovalPeople::team($workspace);
        $owners = ApprovalPeople::owners($team);
        $approvers = ApprovalRule::approvers($workspace, $team);
        $chosen = ApprovalRule::chosen($workspace, $team);
        $guest = ApprovalRule::guest($workspace);

        return [
            'required' => ApprovalRule::required($workspace),
            'can_manage' => $manages,
            'can_approve' => in_array($user->id, $approvers, true),
            'approvers' => ApprovalRule::names($workspace),
            'people' => ! $manages ? [] : array_map(fn (array $m): array => self::person($m) + ['approves' => in_array($m['id'], $chosen, true), 'always' => in_array($m['id'], $owners, true)], $team),
            'guest' => $guest === null || ! $manages ? null : self::guest($guest),
        ];
    }

    /**
     * @param  array{public_id: string, name: string, email: string, role: string, agency: bool, ...}  $member
     * @return array{id: string, name: string, email: string, role: string, agency: bool}
     */
    public static function person(array $member): array
    {
        return ['id' => $member['public_id'], 'name' => $member['name'], 'email' => $member['email'], 'role' => $member['role'], 'agency' => $member['agency']];
    }

    /**
     * @param  array{name: string, channel: string, contact: string}  $guest
     * @return array{name: string, channel: string, contact: string}
     */
    public static function guest(array $guest): array
    {
        return ['contact' => $guest['channel'] === ApprovalRequest::WHATSAPP ? Phone::display($guest['contact']) : $guest['contact']] + $guest;
    }
}
