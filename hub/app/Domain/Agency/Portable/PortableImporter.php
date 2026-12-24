<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Campaigns\Audience\AudienceQuery;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Pace\Pace;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\AuditSubjects;
use App\Support\Html\EmailHtmlSanitizer;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Text\PendingMarks;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Crea en un espacio de trabajo lo que describe una definición portable
 * (ver {@see PortableExporter}). Todo llega en borrador: los flujos sin
 * publicar, las campañas sin fecha, los widgets sin sitio y el agente en el
 * borrador de su estudio ({@see PortableAgent}), sin publicar ni prender. Los segmentos del
 * sistema se enlazan por `system_key`, los demás por nombre o se crean; las
 * plantillas idénticas se reutilizan y las demás se copian. Las marcas de lo propio («[teléfono]», {@see OwnData}) se llenan con lo de este
 * negocio; lo que no se sabe queda en `pending` y no se publica solo (0.94.0).
 */
final class PortableImporter
{
    /** @var array<string, mixed> */
    private array $bundle = [];

    /** @var array<string, string|null> clave del paquete → ULID en el destino */
    private array $resolved = [];

    /** @var list<string> */
    private array $warnings = [];

    private ?User $user = null;

    private OwnData $own;

    /** Lo que llegó sin con qué llenarlo. */
    private OwnValues $missing;

    /** @var list<array{kind: string, id: string}> los mensajes y grupos que se crearon para esta pieza */
    private array $created = [];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly SaveSegment $saveSegment,
        private readonly SaveFlow $saveFlow,
        private readonly RecordAuditLog $audit,
        private readonly PortableAgent $portableAgent,
    ) {}

    /**
     * @param  array<string, mixed>  $bundle
     * @return array{kind: string, id: string, name: string, warnings: list<string>, pending: array<string, int>}
     */
    public function import(Workspace $workspace, array $bundle, User $user, ?string $name = null): array
    {
        if (($bundle['format'] ?? null) !== PortableExporter::FORMAT || ! in_array($bundle['kind'] ?? null, PortableExporter::KINDS, true)) {
            throw ValidationException::withMessages(['payload' => __('La plantilla no tiene un formato válido.')]);
        }
        $this->begin($workspace, $bundle, $user);
        $bundle = $this->bundle;
        $this->warnings = array_values(array_filter((array) ($bundle['warnings'] ?? []), 'is_string'));
        $kind = (string) $bundle['kind'];
        $item = $kind === 'template' ? (array) ($bundle['item'] ?? []) : (array) $this->own->fill((array) ($bundle['item'] ?? []), $this->missing);
        if ($name !== null && trim($name) !== '') {
            $item['name'] = trim($name);
        }

        /** @var array{id: string, name: string} $created */
        $created = $this->current->run($workspace, fn (): array => DB::transaction(fn (): array => match ($kind) {
            'template' => $this->createTemplate($item),
            'segment' => $this->createSegment($item),
            'flow' => $this->createFlow($item),
            'widget' => $this->createWidget($item),
            'agent' => $this->createAgent($workspace, $item, $name !== null && trim($name) !== '' ? trim($name) : (string) ($bundle['name'] ?? __('Agente con IA'))),
            default => $this->createCampaign($item),
        }));
        $this->audit->handle('agency.template_applied', null, ['kind' => $kind, 'id' => $created['id'], AuditSubjects::NAME => $created['name']], $workspace->id, null, $user->id);
        if ($this->missing->missing !== []) {
            $this->warnings[] = __('Falta completar :what: era del negocio de origen y no viaja. Busca los corchetes y escribe lo de este cliente.', ['what' => PendingMarks::words($this->missing->missing)]);
        }

        return ['kind' => $kind, 'id' => $created['id'], 'name' => $created['name'], 'warnings' => array_values(array_unique($this->warnings)), 'pending' => $this->missing->missing];
    }

    /**
     * Prepara un paquete para este negocio: con qué se llenan sus marcas y a qué apuntan sus referencias (`resolve`). Quien llama fija el
     * contexto y abre la transacción (`Agency\Rollout`).
     *
     * @param  array<string, mixed>  $bundle
     */
    public function begin(Workspace $workspace, array $bundle, User $user): void
    {
        $this->bundle = PortableCleaner::clean($bundle);
        $this->resolved = [];
        $this->warnings = [];
        $this->user = $user;
        $this->own = OwnData::of($workspace);
        $this->missing = new OwnValues;
        $this->created = [];
    }

    /** Las referencias de un valor del paquete preparado con `begin`, como los IDs de este negocio. */
    public function resolve(mixed $value): mixed
    {
        return $this->replace($value);
    }

    /** @return array{created: list<array{kind: string, id: string}>, missing: array<string, int>} qué se creó y qué llegó sin con qué llenarlo */
    public function left(): array
    {
        return ['created' => $this->created, 'missing' => $this->missing->missing];
    }

    /** @return list<string> lo que conviene revisar de lo resuelto */
    public function warnings(): array
    {
        return array_values(array_unique($this->warnings));
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createAgent(Workspace $workspace, array $item, string $name): array
    {
        $result = $this->portableAgent->import($workspace, $item, $this->requireUser(), $name);
        $this->warnings = [...$this->warnings, ...$result['warnings']];

        return ['id' => $result['id'], 'name' => $result['name']];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createTemplate(array $item): array
    {
        $template = $this->copyTemplate($item, reuse: false);

        return ['id' => Template::ID_PREFIX.'_'.$template->id, 'name' => $template->name];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createSegment(array $item): array
    {
        $segment = $this->saveSegment->handle(null, [
            'name' => $this->uniqueSegmentName((string) ($item['name'] ?? __('Grupo de clientes'))),
            'description' => $item['description'] ?? null,
            'folder' => $item['folder'] ?? null,
            'definition' => (array) $this->replace($item['definition'] ?? []),
        ], $this->requireUser());

        return ['id' => $segment->publicId(), 'name' => $segment->name];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createFlow(array $item): array
    {
        $data = [
            'name' => (string) ($item['name'] ?? __('Automatización')),
            'description' => $item['description'] ?? null,
            'template_key' => $item['template_key'] ?? null,
            'trigger' => (array) $this->replace($item['trigger'] ?? ['type' => 'manual']),
            'reentry_policy' => (array) ($item['reentry_policy'] ?? ['mode' => 'once']),
            'holdout_pct' => (int) ($item['holdout_pct'] ?? 0),
            'graph' => PortableGraph::clean((array) $this->replace($item['graph'] ?? SaveFlow::emptyGraph()), $this->warnings),
        ];
        if (is_array($item['goal'] ?? null)) {
            $data['goal'] = $this->replace($item['goal']);
        }
        try {
            $result = $this->saveFlow->handle(null, $data, $this->requireUser()->id);
        } catch (InvalidFlow|ValidationException) {
            // El disparador o la meta apuntan a algo que no hay en el destino.
            $this->warnings[] = __('No se pudo copiar cuándo empieza la automatización o cuál es su meta: queda para iniciarla a mano hasta que lo elijas.');
            $data['trigger'] = ['type' => 'manual'];
            unset($data['goal']);
            $result = $this->saveFlow->handle(null, $data, $this->requireUser()->id);
        }

        return ['id' => $result['flow']->publicId(), 'name' => $result['flow']->name];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createWidget(array $item): array
    {
        $kind = (string) ($item['kind'] ?? '');
        if (! in_array($kind, OnsiteWidget::KINDS, true)) {
            throw ValidationException::withMessages(['payload' => __('Tipo de widget desconocido.')]);
        }
        $widget = OnsiteWidget::query()->create([
            'workspace_id' => $this->current->id(),
            'site_id' => null,
            'name' => mb_substr((string) ($item['name'] ?? __('Widget')), 0, 160),
            'kind' => $kind,
            'status' => 'draft',
            'priority' => (int) ($item['priority'] ?? 100),
            'targeting' => $this->replace($item['targeting'] ?? null) ?: null,
            'design' => $this->replace($item['design'] ?? null) ?: null,
            'content' => $this->replace($item['content'] ?? null) ?: null,
            'variants' => $this->replace($item['variants'] ?? null) ?: null,
            'consent_config' => $this->replace($item['consent_config'] ?? null) ?: null,
            'coupon_config' => $this->replace($item['coupon_config'] ?? null) ?: null,
            'created_by' => $this->requireUser()->id,
        ]);
        if (is_array($item['quiz'] ?? null)) {
            Quiz::query()->create([
                'workspace_id' => $this->current->id(),
                'widget_id' => $widget->id,
                'questions' => (array) $this->replace($item['quiz']['questions'] ?? []),
                'outcomes' => (array) $this->replace($item['quiz']['outcomes'] ?? []),
            ]);
        }

        return ['id' => $widget->publicId(), 'name' => $widget->name];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{id: string, name: string}
     */
    private function createCampaign(array $item): array
    {
        $channel = (string) ($item['channel'] ?? '');
        if (! in_array($channel, Campaign::CHANNELS, true)) {
            throw ValidationException::withMessages(['payload' => __('Canal de campaña desconocido.')]);
        }
        try {
            $audience = AudienceQuery::normalize((array) $this->replace($item['audience'] ?? []));
        } catch (InvalidArgumentException) {
            $audience = AudienceQuery::normalize([]);
            $this->warnings[] = __('La audiencia de la campaña no se pudo copiar: elígela de nuevo.');
        }
        $template = $this->replace($item['template_id'] ?? null);
        $mode = (string) ($item['send_mode'] ?? 'now');
        $campaign = Campaign::query()->create([
            'workspace_id' => $this->current->id(),
            'name' => mb_substr((string) ($item['name'] ?? __('Campaña')), 0, 160),
            'channel' => $channel,
            'status' => Campaign::DRAFT,
            'audience' => $audience,
            'template_id' => is_string($template) ? $template : null,
            'variants' => $this->replace($item['variants'] ?? null) ?: null,
            'ab_config' => $this->replace($item['ab_config'] ?? null) ?: null,
            'holdout_pct' => max(0, min(50, (int) ($item['holdout_pct'] ?? 0))),
            'send_mode' => in_array($mode, Campaign::SEND_MODES, true) && $mode !== 'scheduled' ? $mode : 'now',
            'send_at' => null,
            'pace' => Pace::from(is_array($item['pace'] ?? null) ? $item['pace'] : null)?->toArray(),
            'created_by' => $this->requireUser()->id,
        ]);

        return ['id' => $campaign->publicId(), 'name' => $campaign->name];
    }

    /** Cambia las referencias portables por los IDs del destino (o las quita). */
    private function replace(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (isset($value['$ref'], $value['key']) && is_string($value['$ref']) && is_string($value['key'])) {
            $ulid = $value['$ref'] === 'template' ? $this->template($value['key']) : $this->segment($value['key']);
            if ($ulid === null) {
                return null;
            }

            return ($value['form'] ?? 'public') === 'raw' ? $ulid : ($value['$ref'] === 'template' ? Template::ID_PREFIX : Segment::ID_PREFIX).'_'.$ulid;
        }
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $k => $v) {
            $new = $this->replace($v);
            if ($isList && $new === null && $v !== null) {
                continue;
            }
            $out[$k] = $new;
        }

        return $isList ? array_values($out) : $out;
    }

    private function template(string $key): ?string
    {
        if (array_key_exists('t:'.$key, $this->resolved)) {
            return $this->resolved['t:'.$key];
        }
        $def = $this->bundle['templates'][$key] ?? null;

        return $this->resolved['t:'.$key] = is_array($def) ? $this->copyTemplate($def, reuse: true)->id : null;
    }

    /** @param array<string, mixed> $def */
    private function copyTemplate(array $def, bool $reuse): Template
    {
        $channel = (string) ($def['channel'] ?? '');
        if (! in_array($channel, Template::CHANNELS, true)) {
            throw ValidationException::withMessages(['payload' => __('Canal de plantilla desconocido.')]);
        }
        if (($def['library'] ?? false) === true && is_string($def['library_key'] ?? null) && ($shelf = $this->fromLibrary($channel, $def['library_key'])) !== null) {
            return $shelf;
        }
        $def = (array) $this->own->fill($def, $this->missing);
        $fields = [
            'channel' => $channel,
            'name' => mb_substr((string) ($def['name'] ?? __('Plantilla')), 0, 160),
            'category' => in_array($def['category'] ?? null, Template::CATEGORIES, true) ? $def['category'] : 'marketing',
            'subject' => $def['subject'] ?? null,
            'preheader' => $def['preheader'] ?? null,
            // Un paquete viene de otro espacio de trabajo: el correo entra limpio (0.67.0, seguridad E1).
            'body_mjml' => is_string($def['body_mjml'] ?? null) ? EmailHtmlSanitizer::clean($def['body_mjml']) : null,
            'body_html' => is_string($def['body_html'] ?? null) ? EmailHtmlSanitizer::clean($def['body_html']) : null,
            'body_text' => $def['body_text'] ?? null,
            'sms_allow_multipart' => (bool) ($def['sms_allow_multipart'] ?? false),
        ];
        if ($reuse) {
            $same = Template::query()->inLibrary()->where('status', '!=', 'archived');
            foreach ($fields as $column => $v) {
                $v === null ? $same->whereNull($column) : $same->where($column, $v);
            }
            $existing = $same->first();
            if ($existing !== null) {
                return $existing;
            }
        }
        $status = in_array($def['status'] ?? null, ['draft', 'ready'], true) ? $def['status'] : 'draft';

        $template = Template::query()->create($fields + [
            'workspace_id' => $this->current->id(),
            'editor_state' => is_string($def['editor_state'] ?? null) ? EmailHtmlSanitizer::editorState($def['editor_state']) : null,
            'variables' => is_array($def['variables'] ?? null) ? $def['variables'] : null,
            'wa_compose' => $channel === 'whatsapp' && is_array($def['wa_compose'] ?? null) ? $def['wa_compose'] : null,
            'library_key' => $def['library_key'] ?? null,
            'wa_template_id' => null, // la aprobada en Meta es de la cuenta de origen
            'status' => $channel === 'whatsapp' ? 'draft' : $status,
            'created_by' => $this->requireUser()->id,
        ]);
        $this->created[] = ['kind' => 'template', 'id' => $template->id];

        return $template;
    }

    /** Una de la biblioteca que nadie tocó en el origen: la de este negocio, y si no la tiene, la suya, con el texto para su oficio. */
    private function fromLibrary(string $channel, string $key): ?Template
    {
        if ((TemplateLibrary::entry($key)['channel'] ?? null) !== $channel) {
            return null;
        }
        $id = TemplateRef::resolve((string) $this->current->id(), $channel, null, $key);
        $has = $id !== null ? Template::query()->find($id) : null;
        if ($has !== null) {
            return $has;
        }
        $installed = TemplateLibrary::install($this->current->get(), $key, createdBy: $this->requireUser()->id);
        if ($installed->wasRecentlyCreated) {
            $this->created[] = ['kind' => 'template', 'id' => $installed->id];
        }

        return $installed;
    }

    private function segment(string $key): ?string
    {
        if (array_key_exists('s:'.$key, $this->resolved)) {
            return $this->resolved['s:'.$key];
        }
        $this->resolved['s:'.$key] = null; // evita ciclos
        $def = $this->bundle['segments'][$key] ?? null;
        if (! is_array($def)) {
            return null;
        }
        $name = (string) ($def['name'] ?? '');
        if (is_string($def['system_key'] ?? null)) {
            $id = Segment::query()->where('system_key', $def['system_key'])->value('id');
            if (! is_string($id)) {
                $this->warnings[] = __('El grupo de clientes del sistema «:name» no existe en el destino.', ['name' => $name]);
            }

            return $this->resolved['s:'.$key] = is_string($id) ? $id : null;
        }
        if (($def['kind'] ?? null) === Segment::KIND_STATIC || ! is_array($def['definition'] ?? null)) {
            $id = Segment::query()->where('name', $name)->where('kind', Segment::KIND_STATIC)->value('id');
            if (! is_string($id)) {
                $this->warnings[] = __('El grupo de clientes «:name» no existe en el destino: se quitó de la plantilla.', ['name' => $name]);
            }

            return $this->resolved['s:'.$key] = is_string($id) ? $id : null;
        }
        $def = (array) $this->own->fill($def, $this->missing);
        $name = (string) ($def['name'] ?? '');
        $definition = (array) $this->replace($def['definition']);
        $same = Segment::query()->where('name', $name)->where('kind', Segment::KIND_DYNAMIC)->get()
            ->first(fn (Segment $s) => json_encode($s->definition) === json_encode($definition));
        if ($same !== null) {
            return $this->resolved['s:'.$key] = $same->id;
        }
        try {
            $segment = $this->saveSegment->handle(null, [
                'name' => $this->uniqueSegmentName($name),
                'description' => $def['description'] ?? null,
                'folder' => $def['folder'] ?? null,
                'definition' => $definition,
            ], $this->requireUser());
        } catch (ValidationException) {
            $this->warnings[] = __('El grupo de clientes «:name» no se pudo crear en el destino.', ['name' => $name]);

            return null;
        }
        $this->created[] = ['kind' => 'segment', 'id' => $segment->id];

        return $this->resolved['s:'.$key] = $segment->id;
    }

    private function uniqueSegmentName(string $name): string
    {
        $name = mb_substr(trim($name) !== '' ? trim($name) : __('Grupo de clientes'), 0, 140);
        if (! Segment::query()->where('name', $name)->exists()) {
            return $name;
        }
        for ($i = 2; $i < 50; $i++) {
            $candidate = $name.' ('.$i.')';
            if (! Segment::query()->where('name', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $name.' ('.now()->format('YmdHis').')';
    }

    private function requireUser(): User
    {
        return $this->user ?? throw new InvalidArgumentException('Falta el usuario.');
    }
}
