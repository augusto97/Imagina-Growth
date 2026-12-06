<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Borrador y publicar (0.17.0, inteligencia.md §6.13): **la** puerta para leer la configuración del agente.
 *
 * - `published()`: lo que usa el agente en los chats reales (la fila de `ai_agent_settings` y los procedimientos con su
 *   contenido publicado).
 * - `draft()`: lo que se está editando en el estudio (lo publicado con el borrador encima, sin guardar: nunca llames
 *   `save()` sobre sus modelos). Sin borrador pendiente, es igual a lo publicado.
 * - `changes()`: la lista «Antes / Después» de lo que cambia al publicar. `publish()` lo aplica en una transacción y guarda
 *   la foto en `ai_agent_versions` (con la 0 de antes de la primera publicación); `discard()` lo descarta.
 *
 * Entra al borrador lo de `DRAFT_FIELDS` (instrucciones por secciones, la ficha y «Cómo atiende»: personalidad, atención,
 * avisos y traspasos, habilidades, seguimiento, descuento y pasos) y los procedimientos. Se guarda al instante, fuera del
 * borrador: encender o apagar el agente, su modo, cómo aprende, la biblioteca, las reglas aprendidas y lo que se aprueba
 * en «Por revisar» (preguntas y propuestas). La 0.18.0 construye sobre `snapshot()` y `AgentVersion` el historial, «Volver
 * a esta versión» y las simulaciones.
 */
final class AgentConfig
{
    /** Los campos de `ai_agent_settings` que se editan en borrador. `instructions` sigue a `instruction_sections`. */
    public const DRAFT_FIELDS = ['persona_name', 'avatar', 'personality', 'tone', 'scope', 'attention', 'handoff_rules', 'skills', 'follow_up',
        'discount_rules', 'max_steps', 'instruction_sections', 'instructions', 'profile'];

    /** Los grupos de «Cómo atiende» que se comparan uno por uno (las secciones, la ficha y los procedimientos van aparte). */
    private const SETTING_GROUPS = ['persona_name', 'avatar', 'personality', 'tone', 'scope', 'attention', 'handoff_rules', 'skills', 'follow_up',
        'discount_rules', 'max_steps'];

    /** Versión de la forma de `snapshot()`: súbela si cambia lo que guarda. */
    public const SNAPSHOT_SCHEMA = 1;

    public function __construct(private readonly RecordAuditLog $audit) {}

    public static function published(string $workspaceId): AgentConfigView
    {
        return new AgentConfigView(AgentSettings::current($workspaceId), AgentProcedure::activeFor($workspaceId), false);
    }

    public static function draft(string $workspaceId): AgentConfigView
    {
        return new AgentConfigView(self::overlay(AgentSettings::current($workspaceId)), AgentProcedure::activeDraftFor($workspaceId), true);
    }

    /** `draft` o `published` (lo que pide «Pruébalo» con «Probar lo publicado»). */
    public static function for(string $workspaceId, string $which): AgentConfigView
    {
        return $which === 'published' ? self::published($workspaceId) : self::draft($workspaceId);
    }

    /**
     * Lo publicado con el borrador encima, en una copia sin guardar.
     */
    public static function overlay(AgentSettings $published): AgentSettings
    {
        $copy = clone $published;
        foreach (self::draftFields($published) as $field => $value) {
            $copy->setAttribute($field, $value);
        }

        return $copy;
    }

    /**
     * Lo que guarda el borrador de los ajustes (campo → valor tal como se escribe en la fila).
     *
     * @return array<string, mixed>
     */
    public static function draftFields(AgentSettings $settings): array
    {
        $draft = $settings->getAttribute('draft');
        $fields = is_array($draft) && is_array($draft['settings'] ?? null) ? $draft['settings'] : [];

        return array_intersect_key($fields, array_flip(self::DRAFT_FIELDS));
    }

    /**
     * Guarda en el borrador lo que `$edited` cambia frente a lo publicado (y quita lo que volvió a quedar igual). No guarda
     * la fila: lo hace quien llama, junto con lo que se guarda al instante.
     */
    public static function storeDraft(AgentSettings $published, AgentSettings $edited, ?string $userId): void
    {
        $fields = self::draftFields($published);
        foreach (self::DRAFT_FIELDS as $field) {
            if ($field === 'instructions') {
                continue;
            }
            if (self::read($edited, $field) != self::read($published, $field)) {
                $fields[$field] = $edited->getAttribute($field);
                if ($field === 'instruction_sections') {
                    $fields['instructions'] = $edited->getAttribute('instructions');
                }
            } else {
                unset($fields[$field]);
                if ($field === 'instruction_sections') {
                    unset($fields['instructions']);
                }
            }
        }
        $published->setAttribute('draft', $fields === [] ? null : ['settings' => $fields, 'updated_by' => $userId, 'updated_at' => Carbon::now()->toIso8601String()]);
    }

    /** Después de guardar algo directo (pantallas de antes, «Por revisar»): quita del borrador lo que ya quedó igual. */
    public static function prune(AgentSettings $published): void
    {
        if (self::draftFields($published) !== []) {
            self::storeDraft($published, self::overlay($published), self::draftMeta($published)['updated_by']);
        }
    }

    /**
     * Lo que se guarda directo (lo aprobado en «Por revisar»: preguntas y propuestas) se publica en el momento y también
     * pasa al borrador pendiente, para que «Publicar» no lo deshaga: cada parte de la ficha y cada sección que cambió en lo
     * publicado queda igual en el borrador. Llámalo antes de guardar `$published`.
     *
     * @param  array<string, string>  $profileBefore  la ficha publicada antes del cambio (`profileTexts()`)
     * @param  list<array{key: string, title: string, body: string, conditions: array<string, mixed>}>  $sectionsBefore
     */
    public static function carryToDraft(AgentSettings $published, array $profileBefore, array $sectionsBefore): void
    {
        $fields = self::draftFields($published);
        if ($fields === []) {
            return;
        }
        if (array_key_exists('profile', $fields)) {
            $draftProfile = array_map('strval', (array) ($fields['profile'] ?? []));
            $now = $published->profileTexts();
            foreach (AgentSettings::PROFILE_KEYS as $k) {
                if (($profileBefore[$k] ?? '') !== ($now[$k] ?? '')) {
                    $draftProfile[$k] = $now[$k] ?? '';
                }
            }
            $fields['profile'] = $draftProfile;
        }
        if (array_key_exists('instruction_sections', $fields)) {
            $before = array_column($sectionsBefore, null, 'key');
            $now = array_column($published->instructionSections(), null, 'key');
            $draft = array_column(AgentSettings::normalizeSections((array) ($fields['instruction_sections'] ?? [])), null, 'key');
            foreach (array_unique([...array_keys($before), ...array_keys($now)]) as $key) {
                if (($before[$key] ?? null) == ($now[$key] ?? null)) {
                    continue;
                }
                if (! isset($now[$key])) {
                    unset($draft[$key]);
                } elseif (isset($draft[$key])) {
                    $draft[$key]['body'] = $now[$key]['body'];
                } else {
                    $draft[$key] = $now[$key];
                }
            }
            $sections = AgentSettings::normalizeSections(array_values($draft));
            $fields['instruction_sections'] = $sections;
            $fields['instructions'] = $sections !== [] ? $published->instructionsText($sections) : null;
        }
        $meta = self::draftMeta($published);
        $published->setAttribute('draft', ['settings' => $fields] + $meta);
        self::storeDraft($published, self::overlay($published), $meta['updated_by']);
    }

    /**
     * Quién y cuándo tocó el borrador por última vez (de los ajustes y de los procedimientos).
     *
     * @return array{updated_by: string|null, updated_at: string|null}
     */
    public static function draftMeta(AgentSettings $settings): array
    {
        $draft = (array) ($settings->getAttribute('draft') ?? []);

        return ['updated_by' => is_string($draft['updated_by'] ?? null) ? $draft['updated_by'] : null,
            'updated_at' => is_string($draft['updated_at'] ?? null) ? $draft['updated_at'] : null];
    }

    public static function hasDraft(string $workspaceId): bool
    {
        return self::changes($workspaceId) !== [];
    }

    /**
     * Lo que cambia al publicar, en el orden del estudio: «Cómo atiende», las secciones de las instrucciones, la ficha y los
     * procedimientos. Cada cambio con `before` y `after` (null si no existía o se borra).
     *
     * @return list<array{kind: string, key: string, name: string|null, change: string, before: mixed, after: mixed, fields?: list<string>}>
     */
    public static function changes(string $workspaceId): array
    {
        $published = AgentSettings::current($workspaceId);
        $draft = self::overlay($published);
        $items = [];
        foreach (self::SETTING_GROUPS as $field) {
            $before = self::read($published, $field);
            $after = self::read($draft, $field);
            if ($before == $after) {
                continue;
            }
            $item = ['kind' => 'setting', 'key' => $field, 'name' => null, 'change' => 'changed', 'before' => $before, 'after' => $after];
            if (is_array($before) && is_array($after)) {
                $keys = array_values(array_filter(array_unique([...array_keys($before), ...array_keys($after)]),
                    fn ($k) => ($before[$k] ?? null) != ($after[$k] ?? null)));
                $item['fields'] = array_map('strval', $keys);
                $item['before'] = array_intersect_key($before, array_flip($keys));
                $item['after'] = array_intersect_key($after, array_flip($keys));
            }
            $items[] = $item;
        }
        $items = [...$items, ...self::keyed('section', self::sectionTexts($published), self::sectionTexts($draft))];
        $items = [...$items, ...self::keyed('profile', array_map(fn (string $t) => ['name' => null, 'text' => $t], $published->profileTexts()),
            array_map(fn (string $t) => ['name' => null, 'text' => $t], $draft->profileTexts()))];
        $procedures = AgentProcedure::query()->where('workspace_id', $workspaceId)->where('reviewed', true)->orderBy('position')->orderBy('created_at')->get();
        foreach ($procedures as $p) {
            if (! $p->hasPendingChange()) {
                continue;
            }
            $before = is_array($p->published) ? self::procedureText($p->published) : null;
            $after = $p->pending_delete ? null : self::procedureText($p->snapshot());
            $items[] = ['kind' => 'procedure', 'key' => $p->publicId(), 'name' => $p->name,
                'change' => $before === null ? 'added' : ($after === null ? 'removed' : 'changed'), 'before' => $before, 'after' => $after];
        }

        return $items;
    }

    /**
     * Publica el borrador: los ajustes y los procedimientos quedan como en el estudio y se guarda la versión. Null si no
     * había nada que publicar.
     */
    public function publish(Workspace $workspace, ?string $userId): ?AgentVersion
    {
        return DB::transaction(function () use ($workspace, $userId): ?AgentVersion {
            $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first();
            $changes = self::changes($workspace->id);
            if ($changes === []) {
                return null;
            }
            $last = AgentVersion::query()->where('workspace_id', $workspace->id)->lockForUpdate()->max('number');
            if ($last === null) {
                // La foto de antes de la primera publicación: así siempre se puede volver a como estaba.
                AgentVersion::query()->create(['workspace_id' => $workspace->id, 'number' => 0, 'snapshot' => self::snapshot($workspace->id),
                    'changes' => [], 'published_by' => null, 'published_at' => Carbon::now()]);
                $last = 0;
            }
            $settings ??= AgentSettings::current($workspace->id);
            foreach (self::draftFields($settings) as $field => $value) {
                $settings->setAttribute($field, $value);
            }
            $settings->setAttribute('draft', null);
            $settings->fill(['workspace_id' => $workspace->id, 'updated_by' => $userId])->save();
            foreach (AgentProcedure::query()->where('workspace_id', $workspace->id)->where('reviewed', true)->get() as $p) {
                if ($p->pending_delete) {
                    $p->delete();
                } elseif ($p->hasPendingChange()) {
                    $p->forceFill(['published' => $p->snapshot()])->save();
                }
            }
            $version = AgentVersion::query()->create([
                'workspace_id' => $workspace->id, 'number' => (int) $last + 1, 'snapshot' => self::snapshot($workspace->id),
                'changes' => array_map(fn (array $c) => ['kind' => $c['kind'], 'key' => $c['key'], 'name' => $c['name'], 'change' => $c['change'],
                    'fields' => $c['fields'] ?? null], $changes),
                'published_by' => $userId, 'published_at' => Carbon::now(),
            ]);
            $this->audit->handle('agent.config_published', null, ['version' => $version->publicId(), 'number' => $version->number, 'changes' => count($changes)],
                $workspace->id, null, $userId);

            return $version;
        });
    }

    /** Descarta el borrador: los ajustes y los procedimientos vuelven a lo publicado (los nuevos sin publicar se borran). */
    public function discard(Workspace $workspace, ?string $userId): int
    {
        return DB::transaction(function () use ($workspace, $userId): int {
            $count = count(self::changes($workspace->id));
            $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->first();
            if ($settings !== null && $settings->getAttribute('draft') !== null) {
                $settings->setAttribute('draft', null);
                $settings->save();
            }
            foreach (AgentProcedure::query()->where('workspace_id', $workspace->id)->where('reviewed', true)->get() as $p) {
                if (! $p->hasPendingChange()) {
                    continue;
                }
                $published = $p->asPublished();
                if ($published === null) {
                    $p->delete();

                    continue;
                }
                $restore = ['pending_delete' => false, 'updated_by' => $userId];
                foreach (['key', 'name', 'trigger', 'steps', 'cautions', 'handoff', 'tools', 'conditions', 'status'] as $field) {
                    $restore[$field] = $published->getAttribute($field);
                }
                $p->forceFill($restore)->save();
            }
            if ($count > 0) {
                $this->audit->handle('agent.config_discarded', null, ['changes' => $count], $workspace->id, null, $userId);
            }

            return $count;
        });
    }

    /**
     * La foto completa y serializable de lo publicado: lo que guarda cada versión y lo que leerá «Volver a esta versión».
     *
     * @return array{schema: int, settings: array<string, mixed>, procedures: list<array<string, mixed>>}
     */
    public static function snapshot(string $workspaceId): array
    {
        $settings = AgentSettings::current($workspaceId);
        $values = [];
        foreach ([...self::SETTING_GROUPS, 'instruction_sections', 'profile'] as $field) {
            $values[$field] = self::read($settings, $field);
        }
        $procedures = [];
        foreach (AgentProcedure::query()->where('workspace_id', $workspaceId)->whereNotNull('published')->orderBy('position')->orderBy('created_at')->get() as $i => $p) {
            $published = $p->asPublished();
            if ($published !== null) {
                $procedures[] = $published->snapshot() + ['position' => $i, 'origin' => $p->origin, 'template_key' => $p->template_key, 'example' => (string) ($p->example ?? '')];
            }
        }

        return ['schema' => self::SNAPSHOT_SCHEMA, 'settings' => $values, 'procedures' => $procedures];
    }

    /**
     * El valor de un campo como lo lee el agente (con sus valores por defecto): así «nada cambió» no aparece como cambio.
     */
    public static function read(AgentSettings $s, string $field): mixed
    {
        return match ($field) {
            'personality' => $s->personalityRules(),
            'attention' => $s->attentionRules(),
            'handoff_rules' => array_diff_key($s->handoffRules(), array_flip(['hours', 'out_of_hours'])),
            'skills' => $s->skillRules(),
            'follow_up' => $s->followUpRules(),
            'discount_rules' => array_replace(['enabled' => false, 'coupon_code' => null, 'min_subtotal' => null, 'description' => null], (array) ($s->discount_rules ?? [])),
            'max_steps' => (int) ($s->max_steps ?: 6),
            'instruction_sections' => $s->instructionSections(),
            'instructions' => trim((string) ($s->instructions ?? '')),
            'profile' => $s->profileTexts(),
            default => ($v = trim((string) $s->getAttribute($field))) !== '' ? $v : null,
        };
    }

    /**
     * @return array<string, array{name: string|null, text: string}>
     */
    private static function sectionTexts(AgentSettings $s): array
    {
        $out = [];
        foreach ($s->instructionSections() as $section) {
            $when = AgentConditions::describe($section['conditions']);
            $out[$section['key']] = ['name' => $section['title'], 'text' => ($when !== '' ? $when.".\n" : '').$section['body']];
        }

        return $out;
    }

    /**
     * Los cambios de una lista por clave: agregadas, cambiadas y quitadas.
     *
     * @param  array<string, array{name: string|null, text: string}>  $before
     * @param  array<string, array{name: string|null, text: string}>  $after
     * @return list<array{kind: string, key: string, name: string|null, change: string, before: string|null, after: string|null}>
     */
    private static function keyed(string $kind, array $before, array $after): array
    {
        $items = [];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $key) {
            $b = $before[$key] ?? null;
            $a = $after[$key] ?? null;
            if ($b == $a) {
                continue;
            }
            $items[] = ['kind' => $kind, 'key' => (string) $key, 'name' => $a['name'] ?? $b['name'] ?? null,
                'change' => $b === null ? 'added' : ($a === null ? 'removed' : 'changed'), 'before' => $b['text'] ?? null, 'after' => $a['text'] ?? null];
        }

        return $items;
    }

    /**
     * Un procedimiento en texto para comparar antes y después.
     *
     * @param  array<string, mixed>  $p
     */
    public static function procedureText(array $p): string
    {
        $lines = [__('Cuando: :text', ['text' => (string) ($p['trigger'] ?? '')]), __('Haz:')."\n".(string) ($p['steps'] ?? '')];
        if (trim((string) ($p['cautions'] ?? '')) !== '') {
            $lines[] = __('Cuidado con: :text', ['text' => (string) $p['cautions']]);
        }
        if (trim((string) ($p['handoff'] ?? '')) !== '') {
            $lines[] = __('Pásalo a una persona si: :text', ['text' => (string) $p['handoff']]);
        }
        $when = AgentConditions::describe(is_array($p['conditions'] ?? null) ? $p['conditions'] : null);
        if ($when !== '') {
            $lines[] = $when.'.';
        }
        $lines[] = ($p['status'] ?? 'off') === 'active' ? __('Activo') : __('Apagado');

        return implode("\n", $lines);
    }
}
