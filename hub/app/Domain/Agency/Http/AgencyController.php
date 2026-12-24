<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Earnings\EarningsDoor;
use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Portable\AgencyKits;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Queries\AgencyOverview;
use App\Domain\Agency\Rollout\TemplateShelf;
use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Agency\Support\SupportSessions;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\CreateWorkspace;
use App\Domain\Workspaces\Actions\InviteToWorkspace;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Panel de agencia (M22): todos los clientes de las cuentas de agencia de la persona. */
final class AgencyController
{
    use ResolvesAgency;

    /** GET agency/overview?partial=1 (0.84.0: con `partial`, los clientes sin calcular llegan con `pending` y la pantalla vuelve a preguntar) */
    public function overview(Request $request, AgencyOverview $overview): JsonResponse
    {
        $user = $this->agencyUser($request);
        $ids = $this->agencyAccountIds($user);
        $data = $overview->handle($ids, $request->boolean('partial'));
        foreach ($data['accounts'] as $i => $account) {
            $data['accounts'][$i]['can_manage'] = AgencyAccess::isOwner($user, substr((string) $account['id'], 4));
            // ¿Ve lo que gana con ellos? (0.94.0) Solo el sí o el no: las cifras van aparte, en `agency/earnings`.
            $data['accounts'][$i]['earnings'] = EarningsDoor::opens($user, substr((string) $account['id'], 4));
        }

        return response()->json($data);
    }

    /**
     * POST agency/clients — la agencia da de alta un cliente: un espacio de trabajo nuevo en su cuenta de agencia
     * (la agencia lo administra por su rol en la cuenta, sin quedar como miembro directo) y, si se da, la invitación
     * al dueño o administrador del cliente. Con `kit_id` (0.31.0, A3) le aplica un kit de la agencia: el agente y las
     * estrategias en borrador, sin prender nada (`kit` en la respuesta: lo que llegó y lo que hay que revisar).
     */
    public function createClient(Request $request, CreateWorkspace $create, InviteToWorkspace $invite, AgencyKits $kits, TemplateShelf $shelf): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate([
            'account_id' => ['required', 'string'],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'country' => ['required', Rule::in(['CO', 'MX', 'VE', 'PE', 'CL', 'EC', 'AR', 'US', 'ES', 'PA', 'CR', 'GT', 'DO'])],
            'currency' => ['required', Rule::in(['COP', 'MXN', 'USD', 'PEN', 'CLP', 'ARS', 'EUR', 'VES'])],
            'timezone' => ['required', 'timezone'],
            'industry' => ['nullable', 'string', 'max:40'],
            'invite_email' => ['nullable', 'email', 'max:190'],
            // 0.67.1: cualquier perfil del negocio; sin elegir, administrador (nunca un dueño por omisión).
            'invite_role' => ['nullable', Rule::enum(WorkspaceRole::class)],
            'kit_id' => ['nullable', 'string', 'max:40'],
        ]);
        $account = Account::findByPublicId($data['account_id']);
        if ($account === null || $account->type !== AccountType::Agency || ! in_array(AgencyAccess::role($user, $account->id), ['agency_owner', 'agency_member'], true)) {
            abort(404);
        }
        // «Cliente nuevo con un kit» (0.31.0, A3): el kit tiene que ser de la misma agencia; se revisa antes de crear nada.
        $kit = ! empty($data['kit_id']) ? AgencyStrategyController::findKit((string) $data['kit_id'], [$account->id]) : null;
        $country = (string) $data['country'];
        $workspace = $create->createInAccount($account, new WorkspaceData(
            name: (string) $data['name'],
            country: $country,
            timezone: (string) $data['timezone'],
            currency: (string) $data['currency'],
            locale: in_array($country, ['MX', 'VE'], true) ? 'es-'.$country : 'es-CO',
            industry: isset($data['industry']) && $data['industry'] !== '' ? (string) $data['industry'] : null,
        ), null, $user);
        $url = null;
        if (! empty($data['invite_email'])) {
            $url = $invite->handle($workspace, $user, (string) $data['invite_email'], WorkspaceRole::tryFrom((string) ($data['invite_role'] ?? '')) ?? WorkspaceRole::Admin)->url;
        }

        $applied = $kit !== null ? $kits->apply($workspace, $kit, $user) : null;
        if ($kit !== null && $applied !== null) {
            $shelf->kitGiven($kit, $workspace, $applied['pieces']); // así también le llegan después las mejoras del kit (0.94.0)
            unset($applied['pieces']);
        }

        return response()->json(['workspace_id' => $workspace->publicId(), 'name' => $workspace->name, 'invite_url' => $url, 'kit' => $applied], 201);
    }

    /** POST agency/clients/{client}/enter — abre una sesión de soporte auditada si no es miembro directo. */
    public function enter(Request $request, string $client, SupportSessions $sessions): JsonResponse
    {
        $user = $this->agencyUser($request);
        $workspace = $this->clientWorkspace($user, $client);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $session = null;
        if (AgencyAccess::viaAgency($user, $workspace)) {
            $session = $sessions->start($user, $workspace, (string) ($data['reason'] ?? ''), $request->ip());
        }

        return response()->json(['workspace_id' => $workspace->publicId(), 'support_session' => $session?->publicId()]);
    }

    /** GET agency/clients/{client}/items?kind=flow — lo que se puede guardar como plantilla. */
    public function items(Request $request, string $client, CurrentWorkspace $current): JsonResponse
    {
        $user = $this->agencyUser($request);
        $workspace = $this->clientWorkspace($user, $client);
        $kind = (string) $request->validate(['kind' => ['required', Rule::in(PortableExporter::KINDS)]])['kind'];

        $items = $current->run($workspace, fn () => match ($kind) {
            // El agente es uno por cliente: lo publicado (0.31.0, A3).
            'agent' => collect([['id' => 'agent', 'name' => self::agentName($workspace->id), 'detail' => AgentSettings::current($workspace->id)->enabled ? 'on' : 'off']]),
            'flow' => Flow::query()->orderBy('name')->limit(500)->get()->map(fn (Flow $f) => ['id' => $f->publicId(), 'name' => $f->name, 'detail' => $f->status]),
            'segment' => Segment::query()->where('kind', Segment::KIND_DYNAMIC)->where('is_system', false)->orderBy('name')->limit(500)->get()
                ->map(fn (Segment $s) => ['id' => $s->publicId(), 'name' => $s->name, 'detail' => $s->folder]),
            'widget' => OnsiteWidget::query()->orderBy('name')->limit(500)->get()->map(fn (OnsiteWidget $w) => ['id' => $w->publicId(), 'name' => $w->name, 'detail' => $w->kind]),
            'template' => Template::query()->inLibrary()->where('status', '!=', 'archived')->orderBy('name')->limit(500)->get()
                ->map(fn (Template $t) => ['id' => Template::ID_PREFIX.'_'.$t->id, 'name' => $t->name, 'detail' => $t->channel]),
            default => Campaign::query()->orderByDesc('created_at')->limit(500)->get()->map(fn (Campaign $c) => ['id' => $c->publicId(), 'name' => $c->name, 'detail' => $c->channel]),
        });

        return response()->json(['items' => $items->values()]);
    }

    private static function agentName(string $workspaceId): string
    {
        $persona = trim((string) (AgentConfig::published($workspaceId)->settings->persona_name ?? ''));

        return $persona !== '' ? $persona : __('Agente con IA');
    }
}
