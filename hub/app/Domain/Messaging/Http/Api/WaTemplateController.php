<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Calls\Support\CallingAccount;
use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Forms\Exceptions\ChatFormFailed;
use App\Domain\Messaging\Forms\Support\TemplateForms;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\HeaderSampleFailed;
use App\Domain\Messaging\Support\WaTemplateBuilder;
use App\Domain\Quotes\Models\QuoteCalculator;
use App\Domain\Services\Leads\Models\LeadQualificationSet;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Queries\TemplateUsage;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Plantillas de WhatsApp de cada número (M07/M08): se crean y editan desde la
 * app y se envían a revisión de Meta. Una plantilla de utilidad con palabras de
 * marketing pide confirmación explícita (cumplimiento.md §5.1: disfrazar marketing
 * de utilidad está prohibido). El botón «Llamar por WhatsApp» y el permiso para llamar (0.36.0) solo en un número con
 * las llamadas de WhatsApp activas.
 */
final class WaTemplateController
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** GET /api/w/{ws}/wa-templates?account=cha_… */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');
        $query = WaTemplate::query()->orderBy('name');
        if ($request->filled('account')) {
            $account = ChannelAccount::findByPublicId((string) $request->query('account')) ?? abort(404);
            $query->where('channel_account_id', $account->id);
        }

        $rows = $query->get();
        $usage = self::usage(array_values($rows->map(fn (WaTemplate $t): string => (string) $t->id)->all()));

        return response()->json(['data' => $rows->map(fn (WaTemplate $t) => self::present($t) + ['usage' => $usage[(string) $t->id] ?? null])->values()]);
    }

    /**
     * En cuántas automatizaciones y campañas se usa cada una (0.78.0): cambiarla aquí la saca de servicio mientras Meta la revisa.
     *
     * @param  list<string>  $ids
     * @return array<string, array{flows: int, campaigns: int}>
     */
    private static function usage(array $ids): array
    {
        $linked = Template::query()->whereIn('wa_template_id', $ids)->where('status', '!=', 'archived')->get(['id', 'workspace_id', 'library_key', 'wa_template_id']);
        $each = $linked->isEmpty() ? [] : TemplateUsage::for((string) $linked->firstOrFail()->workspace_id, $linked->map(fn (Template $t) => ['id' => (string) $t->id, 'library_key' => $t->library_key])->values()->all());
        $out = [];
        foreach ($linked as $t) {
            $sum = $out[(string) $t->wa_template_id] ?? ['flows' => 0, 'campaigns' => 0];
            $own = $each[(string) $t->id] ?? ['flows' => 0, 'campaigns' => 0];
            $out[(string) $t->wa_template_id] = ['flows' => $sum['flows'] + $own['flows'], 'campaigns' => $sum['campaigns'] + $own['campaigns']];
        }

        return $out;
    }

    /** POST /api/w/{ws}/wa-templates */
    public function store(Request $request, MetaCloudDriver $meta): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $this->validated($request, true);
        $account = ChannelAccount::findByPublicId($data['account']) ?? abort(404);
        abort_unless($account->provider === 'meta_cloud' && $account->isConnected(), 422, __('Las plantillas son de un número de WhatsApp oficial activo.'));
        if (WaTemplate::query()->where('channel_account_id', $account->id)->where('name', $data['name'])->where('language', $data['language'])->exists()) {
            throw ValidationException::withMessages(['name' => __('Ya hay una plantilla con ese nombre e idioma en este número.')]);
        }
        [$data, $form] = $this->withForm($account, $data);
        $components = WaTemplateBuilder::components($data);
        $this->guardCategory($data, $components);
        CallingAccount::guardTemplate($account, $components);
        $template = new WaTemplate([
            'channel_account_id' => $account->id, 'name' => $data['name'], 'language' => $data['language'],
            'category' => $data['category'], 'status' => 'PENDING', 'components' => $components, 'form' => $form,
        ]);
        try {
            [$metaId, $status] = $meta->submitTemplate($account, $template);
        } catch (HeaderSampleFailed $e) {
            throw ValidationException::withMessages(['header.example' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['name' => __('Meta no aceptó la plantilla: :msg', ['msg' => $e->getMessage()])]);
        }
        $template->fill(['meta_template_id' => $metaId, 'status' => $status, 'synced_at' => now()])->save();
        $this->audit->handle('wa_template.submitted', $template, ['name' => $template->name, 'category' => $template->category], $template->workspace_id);

        return response()->json(['data' => self::present($template)], 201);
    }

    /** PUT /api/w/{ws}/wa-templates/{id} — edita y vuelve a revisión. */
    public function update(Request $request, string $template, MetaCloudDriver $meta): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = WaTemplate::findByPublicId($template) ?? abort(404);
        $account = ChannelAccount::query()->findOrFail($model->channel_account_id);
        abort_unless(in_array($model->category, WaTemplate::WRITABLE, true), 422, __('El texto de esta plantilla lo pone Meta y no se puede cambiar.'));
        $data = $this->validated($request, false) + ['category' => $model->category];
        [$data, $form] = $this->withForm($account, $data);
        $components = WaTemplateBuilder::components($data);
        $this->guardCategory($data, $components);
        CallingAccount::guardTemplate($account, $components);
        try {
            $meta->editTemplate($account, $model, $components);
        } catch (HeaderSampleFailed $e) {
            throw ValidationException::withMessages(['header.example' => $e->getMessage()]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['body.text' => __('Meta no aceptó el cambio: :msg', ['msg' => $e->getMessage()])]);
        }
        $model->forceFill(['components' => $components, 'form' => $form, 'status' => 'PENDING', 'rejected_reason' => null, 'synced_at' => now()])->save();
        $this->audit->handle('wa_template.edited', $model, ['name' => $model->name], $model->workspace_id);

        return response()->json(['data' => self::present($model)]);
    }

    /**
     * DELETE /api/w/{ws}/wa-templates/{id} — la borra en Meta y aquí (0.80.0). Si Meta no la borró, sigue aquí con el motivo;
     * con el número desconectado solo se puede quitar de aquí (`meta` false) y la pantalla lo dice.
     */
    public function destroy(string $template, MetaCloudDriver $meta): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = WaTemplate::findByPublicId($template) ?? abort(404);
        $account = $this->reaches($model);
        if ($account !== null) {
            try {
                $meta->deleteTemplate($account, $model);
            } catch (RuntimeException $e) {
                throw ValidationException::withMessages(['template' => __('Meta no borró la plantilla: :msg', ['msg' => $e->getMessage()])]);
            }
            if ($model->meta_template_id !== null) {
                // La misma plantilla en los otros números de esa cuenta de Meta: tampoco existe ya.
                WaTemplate::withoutWorkspaceScope()->where('meta_template_id', $model->meta_template_id)->whereKeyNot($model->id)->get()
                    ->each(fn (WaTemplate $twin) => $twin->forceFill(['status' => 'DELETED', 'synced_at' => now()])->save());
            }
        }
        $this->audit->handle('wa_template.deleted', $model, ['name' => $model->name, 'meta' => $account !== null], $model->workspace_id);
        $model->delete();

        return response()->json(['ok' => true, 'meta' => $account !== null]);
    }

    /**
     * El formulario del botón «Abrir un formulario» (0.81.0), publicado en ese número.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function withForm(ChannelAccount $account, array $data): array
    {
        try {
            return app(TemplateForms::class)->prepare(Workspace::query()->findOrFail($account->workspace_id), $account, $data);
        } catch (ChatFormFailed $e) {
            throw ValidationException::withMessages(['buttons' => $e->getMessage()]);
        }
    }

    /** El número conectado con el que se puede tocar esa plantilla en Meta: el suyo u otro de la misma cuenta. */
    private function reaches(WaTemplate $template): ?ChannelAccount
    {
        $ids = $template->meta_template_id !== null
            ? WaTemplate::query()->where('meta_template_id', $template->meta_template_id)->pluck('channel_account_id')->all() : [$template->channel_account_id];
        $accounts = ChannelAccount::query()->where('provider', 'meta_cloud')->whereIn('id', $ids)->orderBy('id')->get()->filter(fn (ChannelAccount $a): bool => $a->isConnected());

        return $accounts->firstWhere('id', $template->channel_account_id) ?? $accounts->first();
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate(array_filter([
            'account' => $creating ? ['required', 'string'] : null,
            'name' => $creating ? ['required', 'string', 'max:512', 'regex:/^[a-z0-9_]+$/'] : null,
            'language' => $creating ? ['required', Rule::in(['es', 'es_CO', 'es_MX', 'es_AR', 'es_ES', 'en', 'en_US', 'pt_BR'])] : null,
            'category' => $creating ? ['required', Rule::in(WaTemplate::WRITABLE)] : null,
            'header' => ['nullable', 'array'],
            'header.format' => ['nullable', Rule::in(['NONE', 'TEXT', 'IMAGE', 'VIDEO', 'DOCUMENT'])],
            'header.text' => ['nullable', 'string', 'max:60'],
            'header.example' => ['nullable', 'string', 'max:500'],
            'body' => ['required', 'array'],
            'body.text' => ['required', 'string', 'max:1024'],
            'body.examples' => ['nullable', 'array', 'max:20'],
            'body.examples.*' => ['nullable', 'string', 'max:200'],
            'footer' => ['nullable', 'array'],
            'footer.text' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:10'],
            'buttons.*.type' => ['required', Rule::in(['URL', 'QUICK_REPLY', 'PHONE_NUMBER', 'COPY_CODE', 'VOICE_CALL', 'FLOW'])],
            'buttons.*.form' => ['nullable', 'array'],
            'buttons.*.form.kind' => ['nullable', Rule::in(TemplateForms::KINDS)],
            'buttons.*.form.source' => ['nullable', 'string', 'max:40'],
            'buttons.*.text' => ['nullable', 'string', 'max:25'],
            'buttons.*.url' => ['nullable', 'url', 'max:2000'],
            'buttons.*.tracked' => ['nullable', 'boolean'],
            'buttons.*.phone' => ['nullable', 'string', 'max:20'],
            'buttons.*.example' => ['nullable', 'string', 'max:20'],
            'buttons.*.ttl_days' => ['nullable', 'integer', 'min:'.WaTemplateBuilder::VOICE_CALL_DAYS[0], 'max:'.WaTemplateBuilder::VOICE_CALL_DAYS[1]],
            'call_permission' => ['nullable', 'boolean'],
            'acknowledge_category_warning' => ['nullable', 'boolean'],
        ]), ['category.in' => self::codesByMeta()]);
    }

    /** Los códigos de verificación llevan el texto fijo de Meta: uno propio lo rechaza siempre (0.94.0). */
    private static function codesByMeta(): string
    {
        return (string) __('El texto de los códigos de verificación lo pone Meta y no se escribe aquí. Elige «Marketing» o «Utilidad».');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array<string, mixed>>  $components
     */
    private function guardCategory(array $data, array $components): void
    {
        $words = WaTemplateBuilder::marketingWords((string) $data['category'], $components);
        if ($words !== [] && empty($data['acknowledge_category_warning'])) {
            throw ValidationException::withMessages(['category' => __('Esta plantilla parece de marketing (:words). Disfrazar marketing de utilidad está prohibido por Meta y puede bloquear el número. Confirma que es una plantilla de utilidad o cámbiala a marketing.', ['words' => implode(', ', $words)])]);
        }
    }

    /** @return array<string, mixed> */
    public static function present(WaTemplate $t): array
    {
        return [
            'id' => $t->publicId(),
            'account_id' => ChannelAccount::ID_PREFIX.'_'.$t->channel_account_id,
            'name' => $t->name,
            'language' => $t->language,
            'category' => $t->category,
            'status' => $t->status,
            'quality' => $t->quality,
            'components' => $t->components,
            'form' => is_array($t->form) ? ['kind' => $t->form['kind'], 'source' => PrefixedId::encode($t->form['kind'] === 'quote' ? QuoteCalculator::ID_PREFIX : LeadQualificationSet::ID_PREFIX, (string) $t->form['source_id'])] : null,
            'rejected_reason' => $t->rejected_reason,
            // En palabras y con qué cambiar (0.84.0): el panel nunca muestra el código de Meta.
            'rejected_text' => $t->rejected_reason !== null ? WhatsAppApproval::reason((string) $t->rejected_reason) : null,
            'rejected_advice' => $t->rejected_reason !== null ? WhatsAppApproval::advice((string) $t->rejected_reason) : null,
            'synced_at' => $t->synced_at?->toIso8601String(),
        ];
    }
}
