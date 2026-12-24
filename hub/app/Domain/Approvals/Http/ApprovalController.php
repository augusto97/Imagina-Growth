<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Http;

use App\Domain\Approvals\Actions\AnswerApproval;
use App\Domain\Approvals\Actions\CancelApproval;
use App\Domain\Approvals\Actions\RequestApproval;
use App\Domain\Approvals\Actions\ResendApproval;
use App\Domain\Approvals\Models\ApprovalItem;
use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Approvals\Support\AnsweredFrom;
use App\Domain\Approvals\Support\ApprovalPeople;
use App\Domain\Approvals\Support\ApprovalRule;
use App\Domain\Approvals\Support\ApprovalTimes;
use App\Domain\Approvals\Support\Approver;
use App\Domain\Campaigns\Actions\ReviewCampaign;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Pedir y dar la aprobación de una campaña en el panel (0.94.0, docs/diseno/para-la-agencia.md §3). La pide y la anula quien maneja las
 * campañas (`manageMarketing`); la responde la persona a la que se le pidió o, con «Toda campaña necesita aprobación», quien aprueba en el
 * negocio, sea cual sea su rol; cómo va y qué se aprobó lo ve quien ve los tableros.
 */
final class ApprovalController
{
    /** A cuántas personas sin cuenta se les pidió hace poco, para no volver a escribir su contacto. */
    private const RECENT = 5;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET approvals/options?campaigns[]=: a quién se le puede pedir y si cada campaña está lista para pedirla. */
    public function options(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['campaigns' => ['required', 'array', 'min:1', 'max:'.RequestApproval::MAX], 'campaigns.*' => ['string', 'max:40']]);
        $workspace = $this->current->get();
        $user = self::user($request);
        $required = ApprovalRule::required($workspace);
        $team = ApprovalPeople::team($workspace);
        $approvers = ApprovalRule::approvers($workspace, $team);
        $guest = ApprovalRule::guest($workspace);
        // Con la regla prendida, solo quien aprueba; si no queda nadie de ellos, cualquiera.
        $only = $required && ($approvers !== [] || $guest !== null);
        $now = CarbonImmutable::now();

        return response()->json([
            'required' => $required,
            'can_approve' => in_array($user->id, $approvers, true),
            'people' => array_values(array_map(ApprovalPresenter::person(...), array_filter($team, fn (array $m): bool => $m['id'] !== $user->id && (! $only || in_array($m['id'], $approvers, true))))),
            'guests' => $only ? ($guest === null ? [] : [ApprovalPresenter::guest($guest)]) : self::recent($guest),
            'only_these' => $only,
            'can_email' => PlatformMail::available(),
            'campaigns' => array_map(function (Campaign $c) use ($workspace, $now): array {
                $problem = RequestApproval::problem($workspace, $c);
                $due = ApprovalTimes::due($c, $now);

                return ['id' => $c->publicId(), 'name' => $c->name, 'problem' => $problem, 'closes_at' => $problem === null ? $due->toIso8601String() : null, 'dated' => $c->send_mode !== 'now',
                    'reminder' => ApprovalTimes::remind($workspace, $due, $now) !== null,
                    'waits_meta' => $problem === null && in_array(WhatsAppApproval::PENDING, array_column(ReviewCampaign::templateIssues($c), 'code'), true)];
            }, $this->campaigns($data['campaigns'])),
        ]);
    }

    /** POST approvals {campaigns, to: {user} | {name, channel, contact}, on_approve} */
    public function store(Request $request, RequestApproval $ask): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'campaigns' => ['required', 'array', 'min:1', 'max:'.RequestApproval::MAX],
            'campaigns.*' => ['string', 'max:40'],
            'to' => ['required', 'array'],
            'to.user' => ['nullable', 'string', 'max:40'],
            'to.name' => ['required_without:to.user', 'nullable', 'string', 'max:'.Approver::NAME],
            'to.channel' => ['required_without:to.user', 'nullable', Rule::in([ApprovalRequest::EMAIL, ApprovalRequest::WHATSAPP])],
            'to.contact' => ['required_without:to.user', 'nullable', 'string', 'max:190'],
            'on_approve' => ['required', Rule::in([ApprovalRequest::SEND, ApprovalRequest::NOTIFY])],
        ], ['to.name.required_without' => __('Escribe el nombre de quien aprueba.'), 'to.contact.required_without' => __('Escribe su WhatsApp o su correo.')]);
        $workspace = $this->current->get();
        $user = self::user($request);
        $approval = $ask->handle($workspace, $this->campaigns($data['campaigns']), $this->person($workspace, $data['to']), $data['on_approve'], $user->id);

        return response()->json(ApprovalPresenter::request($workspace, $approval, $user, true), 201);
    }

    /** GET approvals/{approval}: lo que ve quien aprueba en la app, y quien la pidió para repetir el enlace. */
    public function show(Request $request, string $approval): JsonResponse
    {
        $user = self::user($request);
        $workspace = $this->current->get();
        $model = $this->find($approval);
        $manages = Gate::allows('ws.manageMarketing');
        abort_unless($manages || ApprovalRule::answers($workspace, $model, $user->id), 403);

        return response()->json(ApprovalPresenter::request($workspace, $model, $user, $manages));
    }

    /** POST approvals/{approval}/answer {approve: {aqi: huella}} | {change: aqi, seen, comment} */
    public function answer(Request $request, string $approval, AnswerApproval $answer): JsonResponse
    {
        $user = self::user($request);
        $workspace = $this->current->get();
        $model = $this->find($approval);
        abort_unless(ApprovalRule::answers($workspace, $model, $user->id), 403);
        $data = $request->validate([
            'approve' => ['required_without:change', 'array', 'max:'.RequestApproval::MAX],
            'approve.*' => ['string', 'size:64'],
            'change' => ['nullable', 'string', 'max:40'],
            'seen' => ['required_with:change', 'nullable', 'string', 'size:64'],
            'comment' => ['required_with:change', 'nullable', 'string', 'min:2', 'max:1000'],
        ], ['comment.required_with' => __('Escribe qué quieres cambiar.'), 'comment.min' => __('Escribe qué quieres cambiar.')]);
        $byId = $model->items->keyBy(fn (ApprovalItem $i): string => $i->publicId());
        if (isset($data['change'])) {
            $item = $byId->get($data['change']) ?? abort(404);
            $results = [$item->id => $answer->askChange($workspace, $item, (string) $data['seen'], trim((string) $data['comment']), (string) $user->name, $user->id, AnsweredFrom::of($request))];
        } else {
            $seen = [];
            foreach ($data['approve'] ?? [] as $id => $fingerprint) {
                $seen[($byId->get((string) $id) ?? abort(404))->id] = (string) $fingerprint;
            }
            $results = $answer->approve($workspace, $model, $seen, (string) $user->name, $user->id, AnsweredFrom::of($request));
        }

        return response()->json(['results' => collect($results)->mapWithKeys(fn (string $r, string $id): array => [(string) $model->items->firstWhere('id', $id)?->publicId() => $r])->all()]
            + ApprovalPresenter::request($workspace, $this->find($approval), $user, Gate::allows('ws.manageMarketing')));
    }

    /** POST approvals/{approval}/resend: el mismo enlace, otra vez. */
    public function resend(Request $request, string $approval, ResendApproval $resend): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $user = self::user($request);
        $model = $this->find($approval);
        $resend->handle($this->current->get(), $model, $user->id);

        return response()->json(ApprovalPresenter::request($this->current->get(), $model, $user, true));
    }

    /** POST approvals/{approval}/cancel {campaign?}: ya no hace falta que responda. */
    public function cancel(Request $request, string $approval, CancelApproval $cancel): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['campaign' => ['nullable', 'string', 'max:40']]);
        $campaign = isset($data['campaign']) ? $this->campaigns([$data['campaign']])[0] : null;
        $cancel->handle($this->current->get(), $this->find($approval), $campaign === null ? null : (string) $campaign->id, self::user($request)->id);

        return response()->json(['ok' => true]);
    }

    /** GET campaigns/{campaign}/approvals: quién la aprobó, cuándo y qué se le pidió antes. Lo que vio cada quien se abre aparte. */
    public function history(string $campaign): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = $this->campaigns([$campaign])[0];
        $columns = ['id', 'request_id', 'campaign_id', 'status', 'live', 'due_at', 'answered_at', 'answered_name', 'answered_from', 'comment', 'outcome', 'outcome_note', 'changed', 'closed_at', 'created_at'];
        $items = ApprovalItem::query()->with('request')->where('campaign_id', $model->id)->orderByDesc('created_at')->orderByDesc('id')->limit(50)->get($columns);
        $names = User::query()->whereIn('id', $items->map(fn (ApprovalItem $i): ?string => $i->request?->requested_by)->filter()->unique()->all())->pluck('name', 'id');

        return response()->json(['data' => $items->map(fn (ApprovalItem $i): array => [
            'id' => $i->publicId(), 'request' => $i->request?->publicId(), 'live' => $i->live, 'channel' => $i->request?->channel, 'person' => $i->request?->approver_name,
            'asked_by' => $names[$i->request->requested_by ?? ''] ?? null, 'asked_at' => $i->created_at?->toIso8601String(),
        ] + ApprovalPresenter::answer($i))->values()]);
    }

    /** GET approvals/copies/{item}: exactamente lo que vio. */
    public function copy(string $item): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $model = ApprovalItem::findByPublicId($item) ?? abort(404);

        return response()->json(['person' => $model->request?->approver_name, 'who' => Approver::first($model->answered_name ?? $model->request?->approver_name), 'asked_at' => $model->created_at?->toIso8601String()]
            + ApprovalPresenter::copy($model, $model->previous_id === null ? null : ApprovalItem::query()->find($model->previous_id)));
    }

    /** @param array<string, mixed> $to */
    private function person(Workspace $workspace, array $to): Approver
    {
        if (! is_string($to['user'] ?? null) || $to['user'] === '') {
            return Approver::guest($workspace, (string) $to['name'], (string) $to['channel'], (string) $to['contact']);
        }
        foreach (ApprovalPeople::team($workspace) as $member) {
            if ($member['public_id'] === $to['user']) {
                return new Approver(ApprovalRequest::APP, $member['name'], userId: $member['id']);
            }
        }
        throw ValidationException::withMessages(['to.user' => __('Esa persona ya no está en el equipo. Elige a otra.')]);
    }

    /**
     * Las personas sin cuenta a las que se les pidió hace poco, y la de la regla.
     *
     * @param  array{name: string, channel: string, contact: string}|null  $guest
     * @return list<array{name: string, channel: string, contact: string}>
     */
    private static function recent(?array $guest): array
    {
        $found = $guest === null ? [] : [$guest['contact'] => $guest];
        foreach (ApprovalRequest::query()->whereIn('channel', [ApprovalRequest::EMAIL, ApprovalRequest::WHATSAPP])->orderByDesc('created_at')->limit(40)->get(['id', 'channel', 'approver_name', 'approver_contact']) as $request) {
            if ($request->approver_contact !== null && $request->approver_name !== null && count($found) < self::RECENT) {
                $found[$request->approver_contact] ??= ['name' => $request->approver_name, 'channel' => $request->channel, 'contact' => $request->approver_contact];
            }
        }

        return array_values(array_map(ApprovalPresenter::guest(...), $found));
    }

    /**
     * @param  array<mixed>  $ids
     * @return non-empty-list<Campaign>
     */
    private function campaigns(array $ids): array
    {
        $found = [];
        foreach (array_unique(array_map(strval(...), $ids)) as $id) {
            $found[] = Campaign::findByPublicId($id) ?? abort(404);
        }

        return $found === [] ? abort(404) : $found;
    }

    private function find(string $publicId): ApprovalRequest
    {
        $request = ApprovalRequest::findByPublicId($publicId) ?? abort(404);

        return $request->load('items.campaign', 'items.request');
    }

    private static function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }
}
