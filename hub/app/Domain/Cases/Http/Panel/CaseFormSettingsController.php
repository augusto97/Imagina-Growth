<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Panel;

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Cases\Actions\PrepareCaseTemplate;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseFormPreview;
use App\Domain\Cases\Support\CaseNews;
use App\Domain\HelpPage\Support\HelpLinks;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * El formulario público de peticiones, quejas y reclamos, en el panel (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): prenderlo, sus textos, su
 * enlace, cómo queda antes de guardar y por dónde le llegan las novedades al cliente. Los tipos, los plazos y quién los atiende son los
 * ajustes de los casos (`CaseSettings`).
 */
final class CaseFormSettingsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /** GET cases/form */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.manageInbox');

        return response()->json(self::present($this->current->get()));
    }

    /** PATCH cases/form {on?, title?, intro?, index?, chat?}: solo lo que cambia */
    public function update(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(CaseForm::rules());
        $workspace = $this->current->get();
        CaseForm::save($workspace, $data);
        $this->audit->handle('support_case.form_updated', null, array_intersect_key($data, ['on' => 1, 'index' => 1, 'chat' => 1]) + ['fields' => array_keys($data)], $workspace->id);

        return response()->json(self::present($workspace));
    }

    /**
     * POST cases/form/preview: el formulario y la página de un caso de ejemplo con lo que está sin guardar, por media hora. Los sirve el hub
     * aunque el negocio tenga dominio propio: ese no se deja mostrar dentro del panel.
     */
    public function preview(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $data = $request->validate(CaseForm::rules());
        $workspace = $this->current->get();
        $token = CaseFormPreview::put($workspace, array_replace(CaseForm::for($workspace), $data));
        $page = rtrim((string) config('app.url'), '/').'/p/'.BookingSettings::publicKey($workspace).'/pqr';

        return response()->json(['url' => $page.'?vista='.$token, 'sample_url' => $page.'/ejemplo?vista='.$token]);
    }

    /** POST cases/form/template: manda «Novedad de tu caso» a aprobar y la deja elegida */
    public function template(Request $request, PrepareCaseTemplate $prepare): JsonResponse
    {
        Gate::authorize('ws.manageInbox');
        $workspace = $this->current->get();
        $id = $request->user()?->getAuthIdentifier();
        $prepare->handle($workspace, is_string($id) ? $id : null);

        return response()->json(['news' => CaseNews::for($workspace->refresh())]);
    }

    /** @return array<string, mixed> */
    private static function present(Workspace $workspace): array
    {
        $url = CaseForm::url($workspace);
        $qr = (new Writer(new ImageRenderer(new RendererStyle(240, 1), new SvgImageBackEnd)))->writeString($url);

        return [
            'settings' => CaseForm::for($workspace),
            'default_title' => CaseForm::countryName($workspace),
            'limits' => ['title' => CaseForm::MAX_TITLE, 'intro' => CaseForm::MAX_INTRO],
            'kinds' => CaseForm::kinds($workspace),
            'url' => $url,
            'lost_url' => CaseForm::lostUrl($workspace),
            'qr' => 'data:image/svg+xml;base64,'.base64_encode($qr),
            'authority' => CaseForm::authority($workspace),
            'chat' => self::chat(),
            'site' => HelpLinks::inStore($workspace),
            'news' => CaseNews::for($workspace),
        ];
    }

    /** @return array{live: bool, plugin: string, old_sites: list<string>} si el chat de la web está prendido y qué sitios no muestran el enlace todavía */
    private static function chat(): array
    {
        $old = Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->get()
            ->filter(fn (Site $site): bool => PluginRelease::older((string) $site->getAttribute('plugin_version'), PluginRelease::CASES_LINK));

        return [
            'live' => OnsiteWidget::query()->where('kind', 'web_chat')->where('status', 'active')->exists(),
            'plugin' => PluginRelease::CASES_LINK,
            'old_sites' => array_values($old->map(fn (Site $site): string => (string) ($site->getAttribute('name') ?: $site->getAttribute('host')))->all()),
        ];
    }
}
