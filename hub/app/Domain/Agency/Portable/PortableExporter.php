<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Watches\WatchCopy;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * Convierte un flujo, segmento, widget, plantilla, campaña o el agente con IA
 * en una definición portable (M22 «Plantillas maestras»): sin IDs del espacio
 * de trabajo de origen, sin contactos ni datos personales. El agente lo arma
 * {@see PortableAgent} (lo publicado; `publicId` no se usa).
 *
 * - Las plantillas de correo o SMS que usa se incrustan (`templates`).
 * - Los segmentos se referencian por `system_key` (los del sistema), por nombre
 *   (los estáticos: sus miembros son contactos y no viajan) o se incrustan con
 *   su definición (los dinámicos).
 * - Cualquier otro ID (flujos, campañas, sitios, productos internos…) se quita y
 *   queda una advertencia para revisarlo en el destino.
 * - Lo propio del negocio (0.94.0, `docs/diseno/para-la-agencia.md` §2) sale como una marca que se entiende, «[teléfono]», y en el destino se
 *   llena con lo suyo ({@see OwnData}): su nombre, sitio, enlaces, teléfonos, precios, horarios, equipo, imágenes y color. El valor de un
 *   cupón, los puntos y el saldo tampoco viajan ({@see OwnAmounts}).
 * - Un mensaje de la biblioteca que nadie tocó viaja por su clave (`library`): cada negocio usa el suyo, con el texto para su oficio.
 *
 * Formato: {format, own, kind, name, description, item, templates, segments, warnings}.
 * Cada referencia queda como `{"$ref": "template"|"segment", "key": "t1", "form": "public"|"raw"}`.
 */
final class PortableExporter
{
    public const FORMAT = 'igr.portable/1';

    public const KINDS = ['flow', 'segment', 'widget', 'template', 'campaign', 'agent'];

    private const PREFIXED = '/^([a-z]{1,5})_([0-9A-HJKMNP-TV-Z]{26})$/';

    private const EMAIL = '/^[^@\s]+@[^@\s]+\.[A-Za-z]{2,}$/';

    /** @var array<string, array<string, mixed>> */
    private array $templates = [];

    /** @var array<string, array<string, mixed>> */
    private array $segments = [];

    /** @var array<string, string> ULID → clave del paquete */
    private array $keys = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, array<string, mixed>> clave del paquete → el mensaje como está en el cliente */
    private array $rawTemplates = [];

    private Workspace $source;

    public function __construct(private readonly CurrentWorkspace $current, private readonly PortableAgent $portableAgent) {}

    /**
     * @return array{format: string, own: int, kind: string, name: string, description: string|null, item: array<string, mixed>, templates: array<string, array<string, mixed>>, segments: array<string, array<string, mixed>>, warnings: list<string>}
     */
    public function export(Workspace $workspace, string $kind, string $publicId): array
    {
        return $this->trace($workspace, $kind, $publicId)['bundle'];
    }

    /**
     * La pieza que viaja y, al lado, la misma como está en el cliente (0.94.0): con las dos se sabe dónde va cada parte de una mejora sin
     * tocar lo suyo (`Agency\Rollout`). `ids` dice qué mensaje o grupo es cada clave del paquete. Con `$draft`, el agente como está en su
     * estudio y no como lo publicó (lo demás ya sale con su borrador). `$was`: cómo se llamaba antes ese negocio ({@see OwnData::of}).
     *
     * @param  array{names?: list<string>, addresses?: list<string>, hosts?: list<string>, colors?: list<string>}  $was
     * @return array{bundle: array{format: string, own: int, kind: string, name: string, description: string|null, item: array<string, mixed>, templates: array<string, array<string, mixed>>, segments: array<string, array<string, mixed>>, warnings: list<string>}, raw: array<string, mixed>, templates: array<string, array<string, mixed>>, ids: array<string, string>, who: array{names: list<string>, addresses: list<string>, hosts: list<string>, colors: list<string>}}
     */
    public function trace(Workspace $workspace, string $kind, string $publicId, bool $draft = false, array $was = []): array
    {
        $this->templates = $this->segments = $this->keys = $this->rawTemplates = [];
        $this->warnings = [];
        $this->source = $workspace;

        /** @var array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} $data */
        $data = $this->current->run($workspace, fn (): array => match ($kind) {
            'flow' => $this->flow($publicId),
            'segment' => $this->segment($publicId),
            'widget' => $this->widget($publicId),
            'template' => $this->template($publicId),
            'campaign' => $this->campaign($publicId),
            'agent' => $this->agent($workspace, $draft),
            default => throw ValidationException::withMessages(['kind' => __('Tipo de plantilla desconocido.')]),
        });
        $own = OwnData::of($workspace, $was)->withDiscounts(...OwnAmounts::discounts([$data['raw'], $this->rawTemplates]));

        return [
            'bundle' => [
                'format' => self::FORMAT,
                'own' => OwnData::RULES,
                'kind' => $kind,
                'name' => (string) $own->neutral($data['name']),
                'description' => $data['description'] === null ? null : (string) $own->neutral($data['description']),
                'item' => (array) $own->neutral($data['item']),
                'templates' => (array) $own->neutral($this->templates),
                'segments' => (array) $own->neutral($this->segments),
                'warnings' => array_values(array_unique($this->warnings)),
            ],
            'raw' => $data['raw'],
            'templates' => $this->rawTemplates,
            'ids' => array_flip(array_diff($this->keys, ['self'])),
            'who' => $own->who(),
        ];
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function agent(Workspace $workspace, bool $draft): array
    {
        $data = $this->portableAgent->export($workspace, $draft);
        $this->warnings = [...$this->warnings, ...$data['warnings']];

        return ['name' => $data['name'], 'description' => $data['description'], 'raw' => $data['raw'], 'item' => $data['item']];
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function flow(string $publicId): array
    {
        $flow = Flow::findByPublicId($publicId) ?? $this->missing();
        $version = $flow->draftVersion() ?? $flow->currentVersion();
        $flow->forceFill($flow->editing()); // el borrador completo, no los ajustes publicados con los pasos nuevos (0.78.0)
        if ($flow->exclusions) {
            $this->warnings[] = __('Las exclusiones entre automatizaciones no se copian: elígelas de nuevo en el destino.');
        }
        $raw = [
            'name' => $flow->name,
            'description' => $flow->description,
            'template_key' => $flow->template_key,
            'trigger' => (array) $flow->trigger,
            'goal' => $flow->goal === null ? null : (array) $flow->goal,
            'reentry_policy' => (array) $flow->reentry_policy,
            'holdout_pct' => (int) $flow->holdout_pct,
            'graph' => $this->withMessages((array) ($version->graph ?? [])),
        ];

        return ['name' => $flow->name, 'description' => $flow->description, 'raw' => $raw, 'item' => [
            'trigger' => $this->walk(WatchCopy::portable($raw['trigger'], $this->warnings), 'trigger'),
            'goal' => $raw['goal'] === null ? null : $this->walk($raw['goal'], 'goal'),
            // Primero lo que se sabe decir en palabras; lo demás que sea de este negocio lo quita `walk`.
            'graph' => $this->walk(PortableGraph::clean($raw['graph'], $this->warnings), 'graph'),
        ] + $raw];
    }

    /**
     * Los pasos que dicen su mensaje solo por la clave de la biblioteca, con el que hoy enviarían: así viaja si lo cambiaron.
     *
     * @param  array<mixed>  $graph
     * @return array<mixed>
     */
    private function withMessages(array $graph): array
    {
        foreach ((array) ($graph['nodes'] ?? []) as $i => $node) {
            $type = is_array($node) ? (string) ($node['type'] ?? '') : '';
            $config = is_array($node['config'] ?? null) ? $node['config'] : [];
            if (! in_array($type, NodeTypes::TEMPLATE_SENDS, true) || ! empty($config['template_id']) || ! is_string($config['template_key'] ?? null)) {
                continue;
            }
            $id = Template::query()->inLibrary()->where('channel', NodeTypes::channelOf($type))->where('library_key', $config['template_key'])->where('status', '!=', 'archived')
                ->orderByDesc('updated_at')->value('id');
            if (is_string($id)) {
                $graph['nodes'][$i]['config']['template_id'] = TemplateRef::encode($id);
            }
        }

        return $graph;
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function segment(string $publicId): array
    {
        $segment = Segment::findByPublicId($publicId) ?? $this->missing();
        if (! $segment->isDynamic()) {
            throw ValidationException::withMessages(['id' => __('Las listas fijas de personas no se copian: sus miembros son contactos.')]);
        }
        $this->keys[$segment->id] = 'self';
        $raw = [
            'name' => $segment->name,
            'description' => $segment->description,
            'folder' => $segment->folder,
            'definition' => (array) $segment->definition,
        ];

        return ['name' => $segment->name, 'description' => $segment->description, 'raw' => $raw, 'item' => [
            'definition' => $this->scrub($this->walk($raw['definition'], 'definition'), 'definition'),
        ] + $raw];
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function widget(string $publicId): array
    {
        $widget = OnsiteWidget::findByPublicId($publicId) ?? $this->missing();
        $quiz = $widget->quiz;
        if ($widget->coupon_config) {
            $this->warnings[] = __('Revisa la configuración del cupón del widget en el destino.');
        }
        if ($widget->kind === 'wa_widget' && trim((string) ($widget->content['wa']['number'] ?? '')) !== '') {
            // El número es del cliente de origen (0.31.0): en el destino se usa el suyo (`OwnAmounts`).
            $this->warnings[] = __('El número de WhatsApp del botón no se copia: al prenderlo se usa el del cliente.');
        }
        if (($widget->targeting['pages'] ?? []) !== [] && ($widget->targeting['pages'] ?? null) !== ['include' => [], 'exclude' => []]) {
            $this->warnings[] = __('Las páginas donde sale no se copian: son del sitio de origen. Elígelas en el destino.');
        }
        $raw = [
            'name' => $widget->name,
            'kind' => $widget->kind,
            'priority' => $widget->priority,
            'targeting' => (array) $widget->targeting,
            'design' => (array) $widget->design,
            'content' => (array) $widget->content,
            'variants' => (array) $widget->variants,
            'consent_config' => (array) $widget->consent_config,
            'coupon_config' => (array) $widget->coupon_config,
            'quiz' => $quiz === null ? null : ['questions' => (array) $quiz->questions, 'outcomes' => (array) $quiz->outcomes],
        ];
        $item = $raw;
        foreach (['targeting', 'design', 'content', 'variants', 'consent_config', 'coupon_config', 'quiz'] as $part) {
            $item[$part] = $raw[$part] === null ? null : $this->walk($raw[$part], $part);
        }

        return ['name' => $widget->name, 'description' => null, 'raw' => $raw, 'item' => OwnAmounts::widget($item)];
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function template(string $publicId): array
    {
        $id = PrefixedId::decode(Template::ID_PREFIX, $publicId) ?? $this->missing();
        $template = Template::query()->find($id) ?? $this->missing();
        $data = $this->templateData($template);

        return ['name' => $template->name, 'description' => null, 'raw' => $data, 'item' => $data];
    }

    /** @return array{name: string, description: string|null, raw: array<string, mixed>, item: array<string, mixed>} */
    private function campaign(string $publicId): array
    {
        $campaign = Campaign::findByPublicId($publicId) ?? $this->missing();
        $variants = (array) $campaign->variants;
        foreach ($variants as $i => $variant) {
            if (is_array($variant) && is_string($variant['template_id'] ?? null) && PrefixedId::isUlid($variant['template_id'])) {
                $variants[$i]['template_id'] = $this->templateRef($variant['template_id'], 'raw');
            }
        }
        $raw = [
            'name' => $campaign->name,
            'channel' => $campaign->channel,
            'audience' => (array) $campaign->audience,
            'template_id' => is_string($campaign->template_id) ? $campaign->template_id : null,
            'variants' => (array) $campaign->variants,
            'ab_config' => (array) $campaign->ab_config,
            'holdout_pct' => (int) $campaign->holdout_pct,
            'send_mode' => $campaign->send_mode === 'scheduled' ? 'now' : $campaign->send_mode,
            'pace' => $campaign->pace, // el ritmo (0.93.0) no nombra nada del negocio: va tal cual
        ];

        return ['name' => $campaign->name, 'description' => null, 'raw' => $raw, 'item' => [
            'audience' => $this->scrub($this->walk($raw['audience'], 'audience'), 'audience'),
            'template_id' => $raw['template_id'] !== null ? $this->templateRef($raw['template_id'], 'raw') : null,
            'variants' => $this->walk($variants, 'variants'),
            'ab_config' => $this->walk($raw['ab_config'], 'ab_config'),
        ] + $raw];
    }

    /**
     * Recorre un JSON y cambia los IDs del espacio de trabajo por referencias
     * portables o los quita.
     */
    private function walk(mixed $value, string $path, ?string $key = null): mixed
    {
        if (is_array($value)) {
            if (isset($value['$ref'])) {
                return $value; // ya es una referencia portable
            }
            $isList = array_is_list($value);
            $out = [];
            foreach ($value as $k => $v) {
                $walked = $this->walk($v, $path.'.'.$k, is_string($k) ? $k : $key);
                if ($isList && $walked === null && $v !== null) {
                    continue; // un ID quitado de una lista
                }
                $out[$k] = $walked;
            }

            return $isList ? array_values($out) : $out;
        }
        if (! is_string($value)) {
            return $value;
        }
        if (preg_match(self::PREFIXED, $value, $m) === 1) {
            return match ($m[1]) {
                Template::ID_PREFIX => $this->templateRef($m[2], 'public') ?? $this->drop($path),
                Segment::ID_PREFIX => $this->segmentRef($m[2]) ?? $this->drop($path),
                default => $this->drop($path),
            };
        }
        if (PrefixedId::isUlid($value)) {
            return $key === 'template_id' ? ($this->templateRef($value, 'raw') ?? $this->drop($path)) : $this->drop($path);
        }

        return $value;
    }

    /** @return array{"$ref": string, key: string, form: string}|null */
    private function templateRef(string $ulid, string $form): ?array
    {
        if (! isset($this->keys[$ulid])) {
            $template = Template::query()->find($ulid);
            if ($template === null) {
                return null;
            }
            $key = 't'.(count($this->templates) + 1);
            $this->keys[$ulid] = $key;
            $this->templates[$key] = $this->rawTemplates[$key] = $this->templateData($template);
        }

        return ['$ref' => 'template', 'key' => $this->keys[$ulid], 'form' => $form];
    }

    /** @return array<string, mixed> */
    private function templateData(Template $template): array
    {
        $library = $this->fromLibrary($template);
        if ($template->channel === 'whatsapp') {
            $this->warnings[] = __('La plantilla de WhatsApp «:name» debe enlazarse a una plantilla aprobada por Meta en el destino.', ['name' => $template->name]);
        }

        return [
            'channel' => $template->channel,
            'name' => $template->name,
            'category' => $template->category,
            'subject' => $template->subject,
            'preheader' => $template->preheader,
            'body_mjml' => $template->body_mjml,
            'body_html' => $template->body_html,
            'body_text' => $template->body_text,
            'editor_state' => $template->editor_state,
            'variables' => $template->variables,
            'wa_compose' => $template->channel === 'whatsapp' ? SubmitWhatsAppTemplate::compose($template) : null,
            'sms_allow_multipart' => (bool) $template->sms_allow_multipart,
            'library_key' => $template->library_key,
            'library' => $library,
            'status' => $template->status === 'archived' ? 'draft' : $template->status,
        ];
    }

    /** @var array<string, array<string, mixed>|null> la de la biblioteca como la instalaría este negocio */
    private array $shelf = [];

    /** ¿Es una de la biblioteca que nadie cambió? El destino ya tiene la suya, con el texto para su oficio y su color. */
    private function fromLibrary(Template $template): bool
    {
        $key = $template->library_key;
        if ($key === null || TemplateLibrary::entry($key) === null) {
            return false;
        }
        // Un correo o un SMS sin tocar desde que se instaló: puede ser el texto de una versión anterior de la biblioteca.
        if ($template->channel !== 'whatsapp' && $template->created_at !== null && $template->updated_at !== null && $template->created_at->equalTo($template->updated_at)) {
            return true;
        }
        $shelf = $this->shelf[$this->source->id.$key] ??= NewMessages::attributes($this->source, $key);
        foreach (['subject', 'preheader', 'body_html', 'body_text'] as $field) {
            if ((string) $template->getAttribute($field) !== (string) ($shelf[$field] ?? '')) {
                return false;
            }
        }

        return $template->channel !== 'whatsapp' || $template->wa_compose === null
            || SubmitWhatsAppTemplate::compose($template) == SubmitWhatsAppTemplate::compose(new Template(['channel' => 'whatsapp', 'library_key' => $key]));
    }

    /** @return array{"$ref": string, key: string, form: string}|null */
    private function segmentRef(string $ulid): ?array
    {
        if (($this->keys[$ulid] ?? null) === 'self') {
            return null;
        }
        if (! isset($this->keys[$ulid])) {
            $segment = Segment::query()->find($ulid);
            if ($segment === null) {
                return null;
            }
            $key = 's'.(count($this->segments) + 1);
            $this->keys[$ulid] = $key;
            $this->segments[$key] = ['name' => $segment->name, 'kind' => $segment->kind, 'system_key' => $segment->system_key];
            if (! $segment->is_system && $segment->isDynamic()) {
                $this->segments[$key] += [
                    'description' => $segment->description,
                    'folder' => $segment->folder,
                    'definition' => $this->scrub($this->walk((array) $segment->definition, 'segments.'.$key), 'segments.'.$key),
                ];
            } elseif (! $segment->isDynamic()) {
                $this->warnings[] = __('La lista fija «:name» solo se enlaza si en el destino hay una con el mismo nombre.', ['name' => $segment->name]);
            }
        }

        return ['$ref' => 'segment', 'key' => $this->keys[$ulid], 'form' => 'public'];
    }

    /**
     * Quita las condiciones o reglas que llevan un correo (no viajan datos
     * personales) y avisa de los productos o categorías, que son del sitio de origen.
     */
    private function scrub(mixed $value, string $path): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $k => $v) {
            if (is_string($v) && preg_match(self::EMAIL, $v) === 1) {
                $this->warnings[] = __('Se quitó una condición con un correo: no se copian datos personales.');

                return null;
            }
            if (in_array($k, ['ids', 'product_ids', 'category_ids'], true) && is_array($v) && $v !== []) {
                $this->warnings[] = __('Revisa los productos o categorías de las condiciones: son del sitio de origen.');
            }
        }
        $isList = array_is_list($value);
        $out = [];
        foreach ($value as $k => $v) {
            $clean = $this->scrub($v, $path.'.'.$k);
            if ($isList && $clean === null && $v !== null) {
                continue;
            }
            $out[$k] = $clean;
        }

        return $isList ? array_values($out) : $out;
    }

    private function drop(string $path): null
    {
        $this->warnings[] = __('Se quitó algo que es del negocio de origen (una persona, un servicio, un producto…): elígelo de nuevo en el destino.');

        return null;
    }

    private function missing(): never
    {
        abort(404);
    }
}
