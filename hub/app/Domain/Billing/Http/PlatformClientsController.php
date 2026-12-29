<?php

declare(strict_types=1);

namespace App\Domain\Billing\Http;

use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlatformAccounts;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Workspaces\Actions\ChangeAgencyTeam;
use App\Domain\Workspaces\Actions\ChangeMemberRole;
use App\Domain\Workspaces\Actions\CreateClientAccount;
use App\Domain\Workspaces\Actions\CreateWorkspace;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Mail\InvitationMail;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Notifications\SecurityNotice;
use App\Domain\Workspaces\Support\WorkspaceOwners;
use App\Support\Ids\PrefixedId;
use App\Support\Pii\Pii;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Clientes en el panel de la plataforma (solo superadmin): dar de alta una empresa con su espacio, su plan y la
 * invitación al dueño; ver su detalle (espacios, personas, invitaciones); editar sus datos; agregar espacios e
 * invitar personas. Todo queda en audit_logs.
 */
final class PlatformClientsController
{
    private const COUNTRIES = ['CO', 'MX', 'VE', 'PE', 'CL', 'EC', 'AR', 'US', 'ES', 'PA', 'CR', 'GT', 'DO'];

    private const CURRENCIES = ['COP', 'MXN', 'USD', 'PEN', 'CLP', 'ARS', 'EUR', 'VES'];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** POST /api/platform/accounts */
    public function store(Request $request, CreateClientAccount $create): JsonResponse
    {
        if ($request->input('plan_id') !== null && $request->input('plan_id') === PlanCatalog::noPlanId()) {
            $request->merge(['plan_id' => null]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'type' => ['required', Rule::in([AccountType::Direct->value, AccountType::Agency->value])],
            'country' => ['required', Rule::in(self::COUNTRIES)],
            'billing_email' => ['nullable', 'email', 'max:190'],
            'plan_id' => ['nullable', 'string', Rule::exists('plans', 'id')->whereNull('archived_at')],
            'owner_email' => ['required', 'email', 'max:190'],
            // 0.67.1: el perfil de la primera persona (antes siempre entraba como dueña).
            'role' => ['sometimes', 'nullable', Rule::in(array_map(fn (WorkspaceRole $r) => $r->value, CreateClientAccount::rolesFor(AccountType::tryFrom((string) $request->input('type')) ?? AccountType::Direct)))],
        ] + self::workspaceRules('workspace.'));

        $result = $create->handle(self::actor($request), $data, self::workspaceData($data['workspace']));

        return response()->json(['account' => $this->detail($result['account']), 'invite_url' => $result['invite_url']], 201);
    }

    /** GET /api/platform/accounts/{account} */
    public function show(string $account): JsonResponse
    {
        return response()->json(['account' => $this->detail($this->account($account))]);
    }

    /** PATCH /api/platform/accounts/{account}. De agencia a negocio, quienes entraban por la agencia dejan de entrar (0.87.0). */
    public function update(Request $request, string $account, ChangeAgencyTeam $team): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:190'],
            'billing_email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'country' => ['sometimes', Rule::in(self::COUNTRIES)],
            'type' => ['sometimes', Rule::in([AccountType::Direct->value, AccountType::Agency->value])],
        ]);
        DB::transaction(function () use ($model, $data, $team, $request): void {
            if ($model->type === AccountType::Agency && ($data['type'] ?? null) === AccountType::Direct->value) {
                $team->closeByPlatform($model, self::actor($request));
            }
            $model->fill($data)->save();
            $this->audit->handle('platform.client_updated', $model, ['fields' => array_keys($model->getChanges())], null, $model->id, self::actor($request)->id);
        });

        return response()->json(['account' => $this->detail($model)]);
    }

    /** POST /api/platform/accounts/{account}/workspaces */
    public function addWorkspace(Request $request, string $account, CreateWorkspace $create, InviteToWorkspace $invite): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate(self::workspaceRules('') + [
            'owner_email' => ['nullable', 'email', 'max:190'],
            'role' => ['sometimes', 'nullable', Rule::enum(WorkspaceRole::class)],
        ]);
        if (! empty($data['owner_email'])) {
            self::denyPlatformTeam($model, (string) $data['owner_email']);
        }
        $workspace = $create->createInAccount($model, self::workspaceData($data), null, self::actor($request));
        $url = null;
        if (! empty($data['owner_email'])) {
            $role = WorkspaceRole::tryFrom((string) ($data['role'] ?? '')) ?? WorkspaceRole::Admin;
            $url = $invite->handle($workspace, self::actor($request), (string) $data['owner_email'], $role)->url;
            self::noticeOwners($workspace, (string) $data['owner_email'], $role);
        }

        return response()->json(['account' => $this->detail($model), 'invite_url' => $url], 201);
    }

    /** POST /api/platform/accounts/{account}/invitations */
    public function invite(Request $request, string $account, InviteToWorkspace $invite): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate([
            'workspace_id' => ['required', 'string'],
            'email' => ['required', 'email', 'max:190'],
            'role' => ['required', Rule::in(array_map(fn (WorkspaceRole $r) => $r->value, WorkspaceRole::cases()))],
            'account_owner' => ['sometimes', 'boolean'],
        ]);
        $workspace = Workspace::findByPublicId($data['workspace_id']);
        abort_if($workspace === null || $workspace->account_id !== $model->id, 404);
        self::denyPlatformTeam($model, (string) $data['email']);
        $accountRole = ($data['account_owner'] ?? false) && $model->type === AccountType::Agency ? AccountRole::AgencyOwner : null;
        $issued = $invite->handle($workspace, self::actor($request), $data['email'], WorkspaceRole::from($data['role']), $accountRole);
        self::noticeOwners($workspace, (string) $data['email'], WorkspaceRole::from($data['role']));

        return response()->json(['account' => $this->detail($model), 'invite_url' => $issued->url], 201);
    }

    /**
     * PUT /api/platform/accounts/{account}/members/{user} {workspace_id, role}: cambia el perfil de una persona en un
     * negocio del cliente (0.67.1). La plataforma puede dejar un negocio sin dueño: lo crea sin dueño y lo cobra ella.
     */
    public function updateMember(Request $request, string $account, string $user, ChangeMemberRole $change): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate([
            'workspace_id' => ['required', 'string'],
            'role' => ['required', Rule::enum(WorkspaceRole::class)],
        ]);
        [$workspace, $member] = $this->member($model, (string) $data['workspace_id'], $user);
        $change->byPlatform($workspace, $member, WorkspaceRole::from((string) $data['role']), self::actor($request));

        return response()->json(['account' => $this->detail($model)]);
    }

    /** DELETE /api/platform/accounts/{account}/members/{user}?workspace_id= : saca a la persona de ese negocio (0.67.1). */
    public function removeMember(Request $request, string $account, string $user, ChangeMemberRole $change): JsonResponse
    {
        $model = $this->account($account);
        $data = $request->validate(['workspace_id' => ['required', 'string']]);
        [$workspace, $member] = $this->member($model, (string) $data['workspace_id'], $user);
        $change->byPlatform($workspace, $member, null, self::actor($request));

        return response()->json(['account' => $this->detail($model)]);
    }

    /** DELETE /api/platform/accounts/{account}/invitations/{invitation}: anula una invitación pendiente (0.67.1). */
    public function revokeInvitation(Request $request, string $account, string $invitation): JsonResponse
    {
        $model = $this->account($account);
        $found = Invitation::withoutWorkspaceScope()->whereKey(PrefixedId::decode(Invitation::ID_PREFIX, $invitation) ?? '')->first();
        $workspace = $found !== null ? Workspace::query()->find($found->workspace_id) : null;
        abort_if($found === null || $workspace === null || $workspace->account_id !== $model->id || $found->accepted_at !== null, 404);
        $found->delete();
        $this->audit->handle('member.invitation_revoked', $found, ['email' => Pii::maskEmail($found->email), 'role' => $found->role->value, 'by' => 'platform'], $workspace->id, $model->id, self::actor($request)->id);

        return response()->json(['account' => $this->detail($model)]);
    }

    /** @return array{0: Workspace, 1: User} */
    private function member(Account $account, string $workspaceId, string $userId): array
    {
        $workspace = Workspace::findByPublicId($workspaceId);
        $member = User::findByPublicId($userId);
        abort_if($workspace === null || $member === null || $workspace->account_id !== $account->id, 404);
        abort_unless($workspace->users()->whereKey($member->id)->exists(), 404);

        return [$workspace, $member];
    }

    /**
     * 0.67.0 (auditoría de seguridad A12): el equipo de la plataforma entra a los negocios de los clientes solo con
     * «Soporte» (motivo, tiempo y franja visibles), nunca como miembro permanente por una invitación. Se permite en las
     * cuentas propias de la plataforma.
     */
    private static function denyPlatformTeam(Account $account, string $email): void
    {
        $isTeam = User::query()->where('email', mb_strtolower(trim($email)))->where('is_platform_admin', true)->exists();
        if ($isTeam && ! PlatformAccounts::isOwn((string) $account->id)) {
            throw ValidationException::withMessages(['email' => __('Las personas del equipo de la plataforma entran a los negocios de los clientes solo con «Soporte». Invita al dueño o a alguien del equipo del cliente.')]);
        }
    }

    /** 0.67.0 (A12): a los dueños del negocio les llega un correo con cada invitación que hace la plataforma. */
    private static function noticeOwners(Workspace $workspace, string $email, WorkspaceRole $role): void
    {
        $owners = WorkspaceOwners::users($workspace);
        if ($owners->isEmpty()) {
            return;
        }
        Notification::send($owners, new SecurityNotice('platform_invitation', [
            'email' => Pii::maskEmail(mb_strtolower(trim($email))),
            'workspace' => InvitationMail::plain($workspace->name, 60),
            'role' => __('roles.'.$role->value),
        ]));
    }

    /** @return array<string, mixed> */
    private function detail(Account $account): array
    {
        $workspaces = Workspace::query()->where('account_id', $account->id)->orderBy('name')->get();
        $wsIds = $workspaces->pluck('id');
        $sites = DB::table('sites')->whereIn('workspace_id', $wsIds)->selectRaw('workspace_id, COUNT(*) AS n')->groupBy('workspace_id')->pluck('n', 'workspace_id');
        $members = DB::table('workspace_user')->join('users', 'users.id', '=', 'workspace_user.user_id')
            ->whereIn('workspace_user.workspace_id', $wsIds)
            ->get(['workspace_user.workspace_id', 'workspace_user.role', 'users.id', 'users.name', 'users.email', 'users.is_platform_admin', 'users.two_factor_exempt_until', 'users.two_factor_confirmed_at'])
            ->groupBy('workspace_id');
        $accountUsers = DB::table('account_user')->join('users', 'users.id', '=', 'account_user.user_id')
            ->where('account_user.account_id', $account->id)->get(['account_user.role', 'users.id', 'users.name', 'users.email', 'users.is_platform_admin', 'users.two_factor_confirmed_at']);
        $invitations = Invitation::withoutWorkspaceScope()->whereIn('workspace_id', $wsIds)->whereNull('accepted_at')
            ->where('expires_at', '>', now())->get()->groupBy('workspace_id');
        $billing = DB::table('accounts')->where('id', $account->id)->first(['billing_status', 'grace_ends_at', 'trial_ends_at', 'billing_manual_at', 'billing_manual_until', 'billing_manual_reason', 'billing_manual_by']);

        return [
            'id' => $account->publicId(),
            'name' => $account->name,
            'type' => $account->type->value,
            'legal_name' => $account->legal_name,
            'country' => $account->country,
            'billing_email' => $account->billing_email,
            'plan_id' => $account->plan_id,
            'billing_status' => (string) ($billing->billing_status ?? 'active'),
            'grace_ends_at' => isset($billing->grace_ends_at) ? CarbonImmutable::parse((string) $billing->grace_ends_at)->toIso8601String() : null,
            'trial_ends_at' => isset($billing->trial_ends_at) ? CarbonImmutable::parse((string) $billing->trial_ends_at)->toIso8601String() : null,
            'by_hand' => $billing === null ? null : BillingStatus::byHandArray($billing, $billing->billing_manual_by !== null ? User::query()->whereKey($billing->billing_manual_by)->value('name') : null),
            'created_at' => $account->created_at?->toIso8601String(),
            'account_users' => $accountUsers->map(fn ($u) => ['id' => User::ID_PREFIX.'_'.$u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'can_reset_two_factor' => self::canResetTwoFactor($u)])->values()->all(),
            'workspaces' => $workspaces->map(fn (Workspace $ws) => [
                'id' => $ws->publicId(),
                'name' => $ws->name,
                'country' => $ws->country,
                'currency' => $ws->currency,
                'usage_status' => $ws->getAttribute('usage_status'),
                'usage_grace_ends_at' => $ws->usage_grace_ends_at?->toIso8601String(),
                'sites' => (int) ($sites[$ws->id] ?? 0),
                'created_at' => $ws->created_at?->toIso8601String(),
                'members' => $members->get($ws->id, collect())->map(fn ($m) => [
                    'id' => User::ID_PREFIX.'_'.$m->id,
                    'name' => $m->name,
                    'email' => $m->email,
                    'role' => $m->role,
                    // 0.44.1: cuenta para el revisor (sin 2FA hasta esa fecha); nunca para quien administra la plataforma.
                    'review_until' => self::reviewUntil($m),
                    'can_review' => ! (bool) $m->is_platform_admin,
                    // 0.68.0: «Entrar como esta persona» (nunca como otra persona que administra la plataforma).
                    'can_impersonate' => ! (bool) $m->is_platform_admin,
                    'can_reset_two_factor' => self::canResetTwoFactor($m),
                ])->values()->all(),
                'invitations' => $invitations->get($ws->id, collect())->map(fn (Invitation $i) => [
                    'id' => $i->publicId(),
                    'email' => $i->email, 'role' => $i->role->value, 'expires_at' => $i->expires_at?->toIso8601String(),
                ])->values()->all(),
            ])->all(),
        ];
    }

    /** 0.81.0: «Restablecer verificación» solo a quien la tiene activa y no administra la plataforma (`ResetTwoFactor`). */
    private static function canResetTwoFactor(object $member): bool
    {
        return ! (bool) ($member->is_platform_admin ?? false) && ($member->two_factor_confirmed_at ?? null) !== null;
    }

    private static function reviewUntil(object $member): ?string
    {
        $raw = $member->two_factor_exempt_until ?? null;
        if ((bool) ($member->is_platform_admin ?? false) || ! is_string($raw) || $raw === '') {
            return null;
        }
        $until = CarbonImmutable::parse($raw, 'UTC');

        return $until->isFuture() ? $until->toIso8601String() : null;
    }

    /** @return array<string, list<mixed>> */
    private static function workspaceRules(string $prefix): array
    {
        return [
            $prefix.'name' => ['required', 'string', 'min:2', 'max:120'],
            $prefix.'country' => ['required', Rule::in(self::COUNTRIES)],
            $prefix.'currency' => ['required', Rule::in(self::CURRENCIES)],
            $prefix.'timezone' => ['required', 'timezone'],
            $prefix.'industry' => ['nullable', 'string', 'max:40'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    private static function workspaceData(array $data): WorkspaceData
    {
        $country = (string) $data['country'];

        return new WorkspaceData(
            name: (string) $data['name'],
            country: $country,
            timezone: (string) $data['timezone'],
            currency: (string) $data['currency'],
            locale: in_array($country, ['MX', 'VE'], true) ? 'es-'.$country : 'es-CO',
            industry: isset($data['industry']) && $data['industry'] !== '' ? (string) $data['industry'] : null,
        );
    }

    private function account(string $publicId): Account
    {
        return Account::findByPublicId($publicId) ?? abort(404);
    }

    private static function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
