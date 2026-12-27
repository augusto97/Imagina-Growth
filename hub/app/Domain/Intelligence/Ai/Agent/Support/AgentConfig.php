<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Borrador y publicar (0.17.0, inteligencia.md §6.14): **la** puerta para leer la configuración del agente.
 *
 * - `published()`: lo que usa el agente en los chats reales (la fila de `ai_agent_settings` y los procedimientos con su
 *   contenido publicado).
 * - `draft()`: lo que se está editando en el estudio (lo publicado con el borrador encima, sin guardar: nunca llames
 *   `save()` sobre sus modelos). Sin borrador pendiente, es igual a lo publicado.
 * - `changes()`: la lista «Antes / Después» de lo que cambia al publicar. `publish()` lo aplica en una transacción y guarda
 *   la foto en `ai_agent_versions` (con la 0 de antes de la primera publicación); `discard()` lo descarta.
 *
 * Entra al borrador lo de `DRAFT_FIELDS` (instrucciones por secciones, la ficha y «Cómo atiende»: personalidad, atención,
 * avisos y traspasos, habilidades, seguimiento, descuento, pasos, desde la 0.22.0 el revisor y desde la 0.24.0 lo que ordena
 * en el chat y desde la 0.80.0 lo que puede cobrar) y los procedimientos. Se guarda al instante, fuera del
 * borrador: encender o apagar el agente, su modo, cómo aprende, la biblioteca, las reglas aprendidas y lo que se aprueba
 * en «Por revisar» (preguntas y propuestas).
 *
 * Historial (0.18.0, inteligencia.md §6.15): `restore()` carga una versión en el borrador («Volver a esta versión»), `undo()`
 * vuelve a la anterior como una publicación nueva («Deshacer», solo justo después de publicar) y `diff()` compara dos
 * fotos con la forma de `changes()`. Cada versión guarda de dónde salió (`source`: publish, restore o undo).
 *
 * Varios agentes por función (0.23.0, inteligencia.md §6.18): los agentes además del principal (`AgentProfile`, la fila
 * es su borrador y `published` su foto) y las reglas de «A quién va cada chat» (`routing`, un campo más del borrador)
 * entran en `changes()`, `publish()`, `discard()`, `snapshot()` (esquema 2), `restore()`, `undo()` y `diff()`. Una foto de
 * esquema 1 se lee como «solo el principal». **La** mezcla de un agente con el principal es `forAgent()`: no la armes en
 * otro lado.
 */
final class AgentConfig
{
    /** Los campos de `ai_agent_settings` que se editan en borrador. `instructions` sigue a `instruction_sections`. */
    public const DRAFT_FIELDS = ['persona_name', 'avatar', 'personality', 'tone', 'scope', 'attention', 'handoff_rules', 'skills', 'follow_up',
        'discount_rules', 'max_steps', 'review', 'organize', 'charges', 'mail', 'instruction_sections', 'instructions', 'profile', 'routing'];

    /** Los grupos de «Cómo atiende» que se comparan uno por uno (las secciones, la ficha y los procedimientos van aparte). */
    private const SETTING_GROUPS = ['persona_name', 'avatar', 'personality', 'tone', 'scope', 'attention', 'handoff_rules', 'skills', 'follow_up',
        'discount_rules', 'max_steps', 'review', 'organize', 'charges', 'mail'];

    /** Versión de la forma de `snapshot()`: súbela si cambia lo que guarda. 2 (0.23.0): con `agents` y `routing`. */
    public const SNAPSHOT_SCHEMA = 2;

    /** De dónde sale una versión: «Publicar», «Volver a esta versión» y publicar, «Deshacer» o un interruptor que vale en el momento (0.90.0). */
    public const SOURCES = ['publish', 'restore', 'undo', 'switch'];

    /** Minutos en los que «Deshacer» sigue a la mano después de publicar. */
    public const UNDO_MINUTES = 15;

    /** Los campos de un procedimiento que vuelven de una versión. */
    private const PROCEDURE_FIELDS = ['key', 'name', 'trigger', 'steps', 'cautions', 'handoff', 'tools', 'conditions', 'agents', 'status'];

    /** Lo que un agente toma de los ajustes del principal cuando lo personaliza (`forAgent`; las secciones van aparte). */
    private const AGENT_OVERRIDES = ['persona_name', 'avatar', 'personality', 'scope', 'skills', 'discount_rules', 'follow_up', 'max_steps'];

    public function __construct(private readonly RecordAuditLog $audit) {}

    public static function published(string $workspaceId): AgentConfigView
    {
        return new AgentConfigView(AgentSettings::current($workspaceId), AgentProcedure::activeFor($workspaceId), false, AgentProfile::publishedFor($workspaceId));
    }

    public static function draft(string $workspaceId): AgentConfigView
    {
        return new AgentConfigView(self::overlay(AgentSettings::current($workspaceId)), AgentProcedure::activeDraftFor($workspaceId), true, AgentProfile::draftFor($workspaceId));
    }

    /**
     * La vista **efectiva** de un agente (0.23.0, docs/diseno/varios-agentes.md §3.2): una copia sin guardar de los ajustes
     * del principal con lo que el agente personaliza encima (lo que no es null de `AGENT_OVERRIDES` y, si tiene
     * instrucciones propias, las suyas seguidas de las secciones del principal marcadas `shared`) y los procedimientos que
     * son para él (`agents` null o con su clave). Así `PromptBuilder`, `AgentToolbox`, `AgentContext` y `ReplyGuard` leen
     * `$run->settings` como siempre. Con `main`, null o una clave que no está en la vista, el principal (sus
     * procedimientos son los que tienen `main` o son para todos): sin agentes, la vista queda igual.
     */
    public static function forAgent(AgentConfigView $view, ?string $key): AgentConfigView
    {
        $agent = $view->find($key);
        $for = $agent->key ?? AgentProfile::MAIN;
        $procedures = array_values(array_filter($view->procedures, fn (AgentProcedure $p) => $p->appliesTo($for)));
        if ($agent === null) {
            return new AgentConfigView($view->settings, $procedures, $view->isDraft, $view->agents, null);
        }
        $settings = clone $view->settings;
        foreach (self::AGENT_OVERRIDES as $field) {
            $value = $agent->getAttribute($field);
            if ($value !== null && $value !== '') {
                $settings->setAttribute($field, $value);
            }
        }
        $own = $agent->instruction_sections;
        if (is_array($own)) {
            $shared = array_values(array_filter($view->settings->instructionSections(), fn (array $s) => ($s['shared'] ?? false) === true));
            $sections = AgentSettings::normalizeSections([...array_map(fn ($s) => is_array($s) ? array_diff_key($s, ['shared' => true]) : $s, $own), ...$shared]);
            $settings->setAttribute('instruction_sections', $sections);
            $settings->setAttribute('instructions', $sections !== [] ? $settings->instructionsText($sections) : null);
        }

        return new AgentConfigView($settings, $procedures, $view->isDraft, $view->agents, $agent);
    }

    /**
     * El principal como lo ve la bandeja y los resultados (`{key, name, avatar}`).
     *
     * @return array{key: string, name: string, avatar: string|null}
     */
    public static function mainBrief(AgentSettings $settings): array
    {
        return ['key' => AgentProfile::MAIN, 'name' => (string) __('agents.main'), 'avatar' => $settings->avatar];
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
        // Lo que vino de «Volver a esta versión» lo recuerda hasta publicar o descartar (la versión dice de dónde salió).
        $restored = self::draftMeta($published)['restored_from'];
        $published->setAttribute('draft', $fields === [] && $restored === null ? null
            : ['settings' => $fields, 'updated_by' => $userId, 'updated_at' => Carbon::now()->toIso8601String(), 'restored_from' => $restored]);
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
     * publicado queda igual en el borrador. Si esa parte de la ficha ya tenía cambios esperando y lo aprobado es un texto que se
     * suma, se suma también a ellos (0.89.0): lo que alguien escribió en el borrador no se pierde. Llámalo antes de guardar
     * `$published`.
     *
     * @param  array<string, string>  $profileBefore  la ficha publicada antes del cambio (`profileTexts()`)
     * @param  list<array{key: string, title: string, body: string, conditions: array<string, mixed>}>  $sectionsBefore
     * @param  array<string, string>  $approved  las partes de la ficha que la persona vio completas, como están en el borrador, y
     *                                           aprobó: quedan así, sin sumarlas a nada
     */
    public static function carryToDraft(AgentSettings $published, array $profileBefore, array $sectionsBefore, array $approved = []): void
    {
        $fields = self::draftFields($published);
        if ($fields === []) {
            return;
        }
        if (array_key_exists('profile', $fields)) {
            $draftProfile = array_map('strval', (array) ($fields['profile'] ?? []));
            $now = $published->profileTexts();
            foreach (AgentSettings::PROFILE_KEYS as $k) {
                if (isset($approved[$k])) {
                    $draftProfile[$k] = $approved[$k];
                } elseif (($profileBefore[$k] ?? '') !== ($now[$k] ?? '')) {
                    $draftProfile[$k] = self::carryText($profileBefore[$k] ?? '', $now[$k] ?? '', trim($draftProfile[$k] ?? ''));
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

    /** El texto de una parte de la ficha en el borrador después de cambiar en lo publicado de `$before` a `$now`. */
    private static function carryText(string $before, string $now, string $draft): string
    {
        $added = str_starts_with($now, $before) ? trim(mb_substr($now, mb_strlen($before))) : '';
        if ($draft === '' || $draft === $before || $added === '') {
            return $now;
        }

        return str_contains($draft, $added) ? $draft : $draft."\n".$added;
    }

    /**
     * Quién y cuándo tocó el borrador por última vez (de los ajustes y de los procedimientos) y, si salió de «Volver a esta
     * versión», de cuál.
     *
     * @return array{updated_by: string|null, updated_at: string|null, restored_from: int|null}
     */
    public static function draftMeta(AgentSettings $settings): array
    {
        $draft = (array) ($settings->getAttribute('draft') ?? []);

        return ['updated_by' => is_string($draft['updated_by'] ?? null) ? $draft['updated_by'] : null,
            'updated_at' => is_string($draft['updated_at'] ?? null) ? $draft['updated_at'] : null,
            'restored_from' => is_int($draft['restored_from'] ?? null) ? $draft['restored_from'] : null];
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
        $before = [];
        $after = [];
        foreach (self::SETTING_GROUPS as $field) {
            $before[$field] = self::read($published, $field);
            $after[$field] = self::read($draft, $field);
        }
        $items = self::settingChanges($before, $after);
        $items = [...$items, ...self::keyed('section', self::sectionTexts($published->instructionSections()), self::sectionTexts($draft->instructionSections()))];
        $items = [...$items, ...self::keyed('profile', self::profileItems($published->profileTexts()), self::profileItems($draft->profileTexts()))];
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
        // Varios agentes (0.23.0): cada agente nuevo, cambiado o por borrar, y las reglas de «A quién va cada chat».
        $agents = AgentProfile::query()->where('workspace_id', $workspaceId)->orderBy('position')->orderBy('created_at')->get();
        $names = self::agentNames(array_values($agents->all()));
        foreach ($agents as $a) {
            if (! $a->hasPendingChange()) {
                continue;
            }
            $before = is_array($a->published) ? $a->published : null;
            $after = $a->pending_delete ? null : $a->snapshot();
            $item = ['kind' => 'agent', 'key' => $a->key, 'name' => $a->name, 'change' => $before === null ? 'added' : ($after === null ? 'removed' : 'changed'),
                'before' => $before !== null ? self::agentText($before, $names) : null, 'after' => $after !== null ? self::agentText($after, $names) : null];
            if ($before !== null && $after !== null) {
                $item['fields'] = array_values(array_filter(AgentProfile::SNAPSHOT_FIELDS, fn (string $f) => ($before[$f] ?? null) != ($after[$f] ?? null)));
            }
            $items[] = $item;
        }

        return [...$items, ...self::keyed('rule', self::ruleItems(self::read($published, 'routing'), $names), self::ruleItems(self::read($draft, 'routing'), $names))];
    }

    /**
     * Publica el borrador: los ajustes y los procedimientos quedan como en el estudio y se guarda la versión. Null si no
     * había nada que publicar. Un borrador que salió de «Volver a esta versión» queda con `source = restore`.
     */
    public function publish(Workspace $workspace, ?string $userId, string $source = 'publish'): ?AgentVersion
    {
        return DB::transaction(function () use ($workspace, $userId, $source): ?AgentVersion {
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
            $restoredFrom = self::draftMeta($settings)['restored_from'];
            if ($source === 'publish' && $restoredFrom !== null) {
                $source = 'restore';
            }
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
            // Los agentes (0.23.0): el borrado se va del todo (los turnos y los chats guardan su id; sin él, el principal).
            foreach (AgentProfile::query()->where('workspace_id', $workspace->id)->get() as $a) {
                if ($a->pending_delete) {
                    $a->delete();
                } elseif ($a->hasPendingChange()) {
                    $a->forceFill(['published' => $a->snapshot()])->save();
                }
            }
            $version = AgentVersion::query()->create([
                'workspace_id' => $workspace->id, 'number' => (int) $last + 1, 'snapshot' => self::snapshot($workspace->id),
                'changes' => self::brief($changes),
                'published_by' => $userId, 'published_at' => Carbon::now(),
                'source' => in_array($source, self::SOURCES, true) ? $source : 'publish', 'restored_from' => $source === 'publish' ? null : $restoredFrom,
            ]);
            $this->audit->handle('agent.config_published', null, ['version' => $version->publicId(), 'number' => $version->number, 'changes' => count($changes),
                'source' => $version->source, 'restored_from' => $version->restored_from], $workspace->id, null, $userId);

            return $version;
        });
    }

    /** Descarta el borrador: los ajustes y los procedimientos vuelven a lo publicado (los nuevos sin publicar se borran). */
    public function discard(Workspace $workspace, ?string $userId, bool $log = true): int
    {
        return DB::transaction(function () use ($workspace, $userId, $log): int {
            $count = count(self::changes($workspace->id));
            $this->resetDraft($workspace->id, $userId);
            if ($count > 0 && $log) {
                $this->audit->handle('agent.config_discarded', null, ['changes' => $count], $workspace->id, null, $userId);
            }

            return $count;
        });
    }

    /**
     * «Volver a esta versión»: carga la versión en el borrador (reemplaza lo que hubiera sin publicar) para probarla y
     * publicarla. Lo que se guarda al instante (encender, el modo, cómo aprende, el horario de los traspasos) no vuelve.
     * Los procedimientos se emparejan por su clave: los que la versión no tenía quedan por borrar al publicar y los que
     * faltan vuelven como nuevos. Devuelve cuántos cambios quedaron por publicar.
     */
    public function restore(Workspace $workspace, AgentVersion $version, ?string $userId): int
    {
        return DB::transaction(function () use ($workspace, $version, $userId): int {
            $count = $this->loadIntoDraft($workspace->id, $version, $userId);
            $this->audit->handle('agent.config_restored', null, ['version' => $version->publicId(), 'number' => $version->number, 'changes' => $count],
                $workspace->id, null, $userId);

            return $count;
        });
    }

    /**
     * Un interruptor que vale en el momento (0.90.0, `SetAgentPermission`: el cupón y los cobros desde Agente → Acciones) deja su versión con
     * solo eso. Sin ella, «Deshacer» una publicación de después lo volvería a prender. Null si lo publicado no cambió o si nunca se ha
     * publicado: la foto de antes de la primera publicación ya lo trae.
     *
     * @param  array<string, mixed>  $before  la foto de antes del cambio (`snapshot()`)
     */
    public function switched(Workspace $workspace, array $before, ?string $userId): ?AgentVersion
    {
        $last = AgentVersion::query()->where('workspace_id', $workspace->id)->lockForUpdate()->max('number');
        $now = self::snapshot($workspace->id);
        $changes = $last !== null ? self::diff($before, $now) : [];
        if ($changes === []) {
            return null;
        }

        return AgentVersion::query()->create(['workspace_id' => $workspace->id, 'number' => (int) $last + 1, 'snapshot' => $now, 'changes' => self::brief($changes),
            'published_by' => $userId, 'published_at' => Carbon::now(), 'source' => 'switch', 'restored_from' => null]);
    }

    /**
     * Lo que guarda una versión de cada cambio: qué fue, no los textos.
     *
     * @param  list<array{kind: string, key: string, name: string|null, change: string, before: mixed, after: mixed, fields?: list<string>}>  $changes
     * @return list<array{kind: string, key: string, name: string|null, change: string, fields: list<string>|null}>
     */
    private static function brief(array $changes): array
    {
        return array_map(fn (array $c): array => ['kind' => $c['kind'], 'key' => $c['key'], 'name' => $c['name'], 'change' => $c['change'], 'fields' => $c['fields'] ?? null], $changes);
    }

    /** ¿Se puede «Deshacer» esta publicación? Solo la última, con algo antes y en los minutos de `UNDO_MINUTES`. Un interruptor se mueve otra vez. */
    public static function canUndo(AgentVersion $version): bool
    {
        if ($version->source === 'switch' || $version->number < 1 || $version->published_at->lt(Carbon::now()->subMinutes(self::UNDO_MINUTES))) {
            return false;
        }

        return AgentVersion::latestFor($version->workspace_id)?->id === $version->id;
    }

    /**
     * «Deshacer» justo después de publicar: vuelve a la versión anterior como una publicación nueva (`source = undo`), así
     * el historial no pierde nada. Null si ya no se puede (pasó el tiempo, hay otra más nueva o no cambia nada).
     */
    public function undo(Workspace $workspace, AgentVersion $version, ?string $userId): ?AgentVersion
    {
        return DB::transaction(function () use ($workspace, $version, $userId): ?AgentVersion {
            AgentVersion::query()->where('workspace_id', $workspace->id)->lockForUpdate()->max('number');
            if (! self::canUndo($version)) {
                return null;
            }
            $previous = AgentVersion::query()->where('workspace_id', $workspace->id)->where('number', $version->number - 1)->first();
            if ($previous === null) {
                return null;
            }
            $this->loadIntoDraft($workspace->id, $previous, $userId);
            $undone = $this->publish($workspace, $userId, 'undo');
            if ($undone !== null) {
                $this->audit->handle('agent.config_undone', null, ['undone' => $version->number, 'version' => $undone->number], $workspace->id, null, $userId);
            }

            return $undone;
        });
    }

    /**
     * Lo que cambia de una foto a otra (`snapshot()`), con la forma de `changes()`: lo que trae «Volver a esta versión»
     * frente a lo publicado. Los procedimientos van por su clave.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return list<array{kind: string, key: string, name: string|null, change: string, before: mixed, after: mixed, fields?: list<string>}>
     */
    public static function diff(array $from, array $to): array
    {
        $a = (array) ($from['settings'] ?? []);
        $b = (array) ($to['settings'] ?? []);
        $items = self::settingChanges($a, $b);
        $items = [...$items, ...self::keyed('section', self::sectionTexts(AgentSettings::normalizeSections((array) ($a['instruction_sections'] ?? []))),
            self::sectionTexts(AgentSettings::normalizeSections((array) ($b['instruction_sections'] ?? []))))];
        $items = [...$items, ...self::keyed('profile', self::profileItems(array_map('strval', (array) ($a['profile'] ?? []))),
            self::profileItems(array_map('strval', (array) ($b['profile'] ?? []))))];

        $items = [...$items, ...self::keyed('procedure', self::procedureItems((array) ($from['procedures'] ?? [])), self::procedureItems((array) ($to['procedures'] ?? [])))];
        // Agentes y reglas (0.23.0): una foto de esquema 1 es «solo el principal», sin agentes ni reglas.
        $fromAgents = array_values(array_filter((array) ($from['agents'] ?? []), 'is_array'));
        $toAgents = array_values(array_filter((array) ($to['agents'] ?? []), 'is_array'));
        $names = self::snapshotNames([...$fromAgents, ...$toAgents]);
        $items = [...$items, ...self::keyed('agent', self::agentItems($fromAgents, $names), self::agentItems($toAgents, $names))];

        return [...$items, ...self::keyed('rule', self::ruleItems(AgentRouting::normalize($from['routing'] ?? []), $names), self::ruleItems(AgentRouting::normalize($to['routing'] ?? []), $names))];
    }

    /**
     * Clave → nombre de los agentes (y el principal), para las reglas en palabras.
     *
     * @param  list<AgentProfile>  $agents
     * @return array<string, string>
     */
    private static function agentNames(array $agents): array
    {
        $names = [AgentProfile::MAIN => (string) __('agents.main')];
        foreach ($agents as $a) {
            $names[$a->key] = $a->name;
        }

        return $names;
    }

    /**
     * @param  list<array<mixed>>  $agents  fotos de agentes
     * @return array<string, string>
     */
    private static function snapshotNames(array $agents): array
    {
        $names = [AgentProfile::MAIN => (string) __('agents.main')];
        foreach ($agents as $a) {
            if (is_string($a['key'] ?? null)) {
                $names[$a['key']] = (string) ($a['name'] ?? $a['key']);
            }
        }

        return $names;
    }

    /**
     * @param  list<array<mixed>>  $agents
     * @param  array<string, string>  $names
     * @return array<string, array{name: string|null, text: string}>
     */
    private static function agentItems(array $agents, array $names): array
    {
        $out = [];
        foreach ($agents as $a) {
            if (is_string($a['key'] ?? null)) {
                $out[$a['key']] = ['name' => (string) ($a['name'] ?? $a['key']), 'text' => self::agentText($a, $names)];
            }
        }

        return $out;
    }

    /**
     * Las reglas en palabras, por su número («Regla 2»).
     *
     * @param  list<array{agent: string, conditions: array<string, mixed>}>  $rules
     * @param  array<string, string>  $names
     * @return array<int, array{name: string, text: string}> por el número de la regla
     */
    private static function ruleItems(array $rules, array $names): array
    {
        $out = [];
        foreach ($rules as $i => $rule) {
            $out[$i + 1] = ['name' => (string) __('agents.rule.name', ['n' => $i + 1]), 'text' => AgentRouting::describe($rule, $names)];
        }

        return $out;
    }

    /**
     * Un agente en texto para comparar antes y después: nombre, para qué sirve, lo que personaliza (las instrucciones
     * propias completas) y cómo pasa el chat.
     *
     * @param  array<mixed>  $a  la foto del agente (`AgentProfile::snapshot`)
     * @param  array<string, string>  $names
     */
    public static function agentText(array $a, array $names = []): string
    {
        $lines = [__('agents.change.name', ['name' => trim(((string) ($a['avatar'] ?? '')).' '.((string) ($a['name'] ?? '')))])];
        if (trim((string) ($a['description'] ?? '')) !== '') {
            $lines[] = __('agents.change.role', ['text' => (string) $a['description']]);
        }
        if (trim((string) ($a['persona_name'] ?? '')) !== '') {
            $lines[] = __('agents.change.persona', ['name' => (string) $a['persona_name']]);
        }
        $own = array_values(array_filter(AgentProfile::OWN_FIELDS, fn (string $f) => ($a[$f] ?? null) !== null));
        $lines[] = $own === [] ? __('agents.change.uses_main') : __('agents.change.own', ['list' => implode(', ', array_map(fn (string $f) => (string) __('agents.fields.'.$f), $own))]);
        foreach (is_array($a['instruction_sections'] ?? null) ? AgentSettings::normalizeSections($a['instruction_sections']) : [] as $section) {
            $lines[] = '## '.$section['title']."\n".$section['body'];
        }
        $transfer = AgentProfile::normalizeTransfer($a['transfer'] ?? null);
        $lines[] = ! $transfer['enabled'] ? __('agents.change.transfer_off') : ($transfer['to'] === null ? __('agents.change.transfer_all')
            : __('agents.change.transfer_to', ['list' => implode(', ', array_map(fn (string $k) => $names[$k] ?? $k, $transfer['to']))]));
        if ($transfer['enabled'] && $transfer['when'] !== null) {
            $lines[] = __('agents.change.transfer_when', ['text' => $transfer['when']]);
        }
        $assignees = (array) ($a['handoff_assignees'] ?? []);
        if ($assignees !== []) {
            $lines[] = __('agents.change.assignees', ['count' => count($assignees)]);
        }

        return implode("\n", array_map(fn ($line) => is_string($line) ? $line : '', $lines));
    }

    /** Deja los ajustes y los procedimientos como lo publicado (sin auditoría: la hace quien llama). */
    private function resetDraft(string $workspaceId, ?string $userId): void
    {
        $settings = AgentSettings::query()->where('workspace_id', $workspaceId)->lockForUpdate()->first();
        if ($settings !== null && $settings->getAttribute('draft') !== null) {
            $settings->setAttribute('draft', null);
            $settings->save();
        }
        foreach (AgentProcedure::query()->where('workspace_id', $workspaceId)->where('reviewed', true)->get() as $p) {
            if (! $p->hasPendingChange()) {
                continue;
            }
            $published = $p->asPublished();
            if ($published === null) {
                $p->delete();

                continue;
            }
            $restore = ['pending_delete' => false, 'updated_by' => $userId];
            foreach (self::PROCEDURE_FIELDS as $field) {
                $restore[$field] = $published->getAttribute($field);
            }
            $p->forceFill($restore)->save();
        }
        // Los agentes (0.23.0): los nuevos sin publicar se borran y los demás vuelven a su foto (el estado y el orden no).
        foreach (AgentProfile::query()->where('workspace_id', $workspaceId)->get() as $a) {
            if (! $a->hasPendingChange()) {
                continue;
            }
            if (! is_array($a->published)) {
                $a->delete();

                continue;
            }
            $a->forceFill(AgentProfile::fieldsFrom($a->published) + ['key' => $a->key, 'pending_delete' => false, 'updated_by' => $userId])->save();
        }
    }

    /**
     * «Copiar el agente» de la agencia (0.31.0, A3): una foto de **otro** espacio de trabajo (`snapshot()` sin IDs ni datos
     * personales, `Agency\Portable\PortableAgent`) en el borrador de este, como «Volver a esta versión»: reemplaza lo que
     * hubiera sin publicar, nunca publica ni prende al agente y queda en «Antes / Después» para revisarlo. Una foto de un
     * esquema más nuevo que `SNAPSHOT_SCHEMA` no se lee. Devuelve cuántos cambios quedaron por publicar. En el registro queda que la trajo la
     * agencia, nunca de qué cliente (0.94.0); `$log` en falso si quien llama ya lo dice a su manera (`Agency\Rollout`).
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function importDraft(Workspace $workspace, array $snapshot, ?string $userId, bool $log = true): int
    {
        if ((int) ($snapshot['schema'] ?? 0) > self::SNAPSHOT_SCHEMA) {
            throw new \InvalidArgumentException('La foto del agente es de una versión más nueva.');
        }

        return DB::transaction(function () use ($workspace, $snapshot, $userId, $log): int {
            $count = $this->loadSnapshot($workspace->id, $snapshot, $userId, null);
            if ($log) {
                $this->audit->handle('agent.config_imported', null, ['changes' => $count], $workspace->id, null, $userId);
            }

            return $count;
        });
    }

    /** La versión en el borrador: lo de `restore()` sin auditoría. Devuelve cuántos cambios quedaron por publicar. */
    private function loadIntoDraft(string $workspaceId, AgentVersion $version, ?string $userId): int
    {
        return $this->loadSnapshot($workspaceId, (array) $version->snapshot, $userId, $version->number);
    }

    /**
     * Una foto en el borrador (la de una versión o la que llega de otro espacio de trabajo).
     *
     * @param  array<string, mixed>  $snapshot
     */
    private function loadSnapshot(string $workspaceId, array $snapshot, ?string $userId, ?int $restoredFrom): int
    {
        $this->resetDraft($workspaceId, $userId);
        $values = (array) ($snapshot['settings'] ?? []);
        $settings = AgentSettings::query()->where('workspace_id', $workspaceId)->lockForUpdate()->first() ?? AgentSettings::current($workspaceId);
        $edited = clone $settings;
        foreach (self::SETTING_GROUPS as $field) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = $values[$field];
            if ($field === 'handoff_rules') {
                // El horario de los traspasos se guarda al instante: queda el de hoy.
                $value = array_replace((array) $value, array_intersect_key($settings->handoffRules(), array_flip(['hours', 'out_of_hours'])));
            }
            $edited->setAttribute($field, $value);
        }
        if (array_key_exists('instruction_sections', $values)) {
            $sections = AgentSettings::normalizeSections((array) $values['instruction_sections']);
            $edited->setAttribute('instruction_sections', $sections);
            $edited->setAttribute('instructions', $sections !== [] ? $edited->instructionsText($sections) : null);
        }
        if (array_key_exists('profile', $values)) {
            $edited->setAttribute('profile', array_map('strval', (array) $values['profile']));
        }
        // Las reglas de «A quién va cada chat» (0.23.0): una foto de esquema 1 no tenía, así que vuelve sin reglas.
        $edited->setAttribute('routing', AgentRouting::normalize($snapshot['routing'] ?? []));
        // Lo que ordena en el chat (0.24.0): una foto de antes no lo tenía, así que vuelve apagado.
        if (! array_key_exists('organize', $values)) {
            $edited->setAttribute('organize', null);
        }
        // Lo que puede cobrar (0.80.0): igual, una versión de antes vuelve sin cobros.
        if (! array_key_exists('charges', $values)) {
            $edited->setAttribute('charges', null);
        }
        if (! array_key_exists('mail', $values)) {
            $edited->setAttribute('mail', null);
        }
        $settings->setAttribute('draft', ['settings' => [], 'updated_by' => $userId, 'updated_at' => Carbon::now()->toIso8601String(), 'restored_from' => $restoredFrom]);
        self::storeDraft($settings, $edited, $userId);
        $settings->fill(['workspace_id' => $workspaceId])->save();

        $target = [];
        foreach (array_values((array) ($snapshot['procedures'] ?? [])) as $i => $p) {
            if (is_array($p) && is_string($p['key'] ?? null) && $p['key'] !== '') {
                $target[$p['key']] = $p + ['position' => $i];
            }
        }
        $rows = AgentProcedure::query()->where('workspace_id', $workspaceId)->get();
        $reviewed = $rows->filter(fn (AgentProcedure $p) => $p->reviewed)->keyBy('key');
        foreach ($reviewed as $key => $row) {
            $row->forceFill(isset($target[$key]) ? self::procedureFields($target[$key]) + ['pending_delete' => false, 'updated_by' => $userId]
                : ['pending_delete' => true, 'updated_by' => $userId])->save();
        }
        $taken = $rows->pluck('key')->map(fn ($k) => (string) $k)->values()->all();
        foreach ($target as $key => $p) {
            if ($reviewed->has($key)) {
                continue;
            }
            // Una propuesta de la IA sin revisar con la misma clave se corre a otra: la de la versión conserva la suya.
            $clash = $rows->first(fn (AgentProcedure $r) => ! $r->reviewed && $r->key === $key);
            if ($clash !== null) {
                $free = self::freeKey((string) $key, $taken);
                $taken[] = $free;
                $clash->forceFill(['key' => $free])->save();
            }
            $origin = in_array($p['origin'] ?? null, AgentProcedure::ORIGINS, true) ? (string) $p['origin'] : 'own';
            AgentProcedure::query()->create(self::procedureFields($p) + ['workspace_id' => $workspaceId, 'origin' => $origin,
                'template_key' => is_string($p['template_key'] ?? null) ? $p['template_key'] : null,
                'example' => ($p['example'] ?? '') !== '' ? (string) $p['example'] : null, 'reviewed' => true, 'published' => null, 'pending_delete' => false,
                'created_by' => $userId, 'updated_by' => $userId]);
        }
        $this->loadAgentsIntoDraft($workspaceId, (array) ($snapshot['agents'] ?? []), $userId);

        return count(self::changes($workspaceId));
    }

    /**
     * Los agentes de una versión en el borrador (0.23.0), por su clave: los que la versión no tenía quedan por borrar al
     * publicar y los que faltan vuelven como nuevos (activos mientras quepan en el tope del plan; los demás, en pausa).
     * Una foto de esquema 1 no trae agentes: todos quedan por borrar («solo el principal»). El estado y el orden de los
     * que siguen no cambian (se guardan al instante, fuera del borrador).
     *
     * @param  array<int|string, mixed>  $agents
     */
    private function loadAgentsIntoDraft(string $workspaceId, array $agents, ?string $userId): void
    {
        $target = [];
        foreach (array_values($agents) as $i => $a) {
            $key = is_array($a) ? (string) ($a['key'] ?? '') : '';
            if (is_array($a) && $key !== AgentProfile::MAIN && preg_match(AgentProfile::KEY, $key) === 1) {
                $target[$key] = $a + ['position' => $i];
            }
        }
        $rows = AgentProfile::query()->where('workspace_id', $workspaceId)->get()->keyBy('key');
        foreach ($rows as $key => $row) {
            $row->forceFill(isset($target[$key]) ? AgentProfile::fieldsFrom($target[$key]) + ['key' => $row->key, 'pending_delete' => false, 'updated_by' => $userId]
                : ['pending_delete' => true, 'updated_by' => $userId])->save();
        }
        $workspace = Workspace::query()->find($workspaceId);
        $room = $workspace !== null ? AgentLimits::max($workspace) - AgentLimits::used($workspaceId) : 0;
        foreach ($target as $key => $a) {
            if ($rows->has($key) || AgentLimits::rows($workspaceId) >= AgentLimits::ceiling()) {
                continue;
            }
            AgentProfile::query()->create(AgentProfile::fieldsFrom($a) + ['workspace_id' => $workspaceId, 'key' => (string) $key, 'status' => $room-- > 0 ? 'active' : 'paused',
                'position' => (int) $a['position'], 'published' => null, 'pending_delete' => false, 'created_by' => $userId, 'updated_by' => $userId]);
        }
    }

    /**
     * Los campos de un procedimiento de una foto, como se guardan en la fila.
     *
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private static function procedureFields(array $p): array
    {
        $conditions = (array) ($p['conditions'] ?? []);

        return [
            'key' => (string) $p['key'], 'name' => (string) ($p['name'] ?? $p['key']), 'trigger' => (string) ($p['trigger'] ?? ''), 'steps' => (string) ($p['steps'] ?? ''),
            'cautions' => ($p['cautions'] ?? '') !== '' ? (string) $p['cautions'] : null, 'handoff' => ($p['handoff'] ?? '') !== '' ? (string) $p['handoff'] : null,
            'tools' => array_values(array_map('strval', (array) ($p['tools'] ?? []))),
            'conditions' => AgentConditions::isAlways($conditions) ? null : AgentConditions::normalize($conditions),
            'agents' => AgentProcedure::normalizeAgents($p['agents'] ?? null),
            'status' => in_array($p['status'] ?? null, AgentProcedure::STATUSES, true) ? (string) $p['status'] : 'off',
            'position' => (int) ($p['position'] ?? 0),
        ];
    }

    /** @param  array<int, string>  $taken  las claves que ya usa el espacio de trabajo */
    private static function freeKey(string $key, array $taken): string
    {
        $base = substr($key, 0, 36);
        for ($n = 2; $n < 1000; $n++) {
            if (! in_array("{$base}_{$n}", $taken, true)) {
                return "{$base}_{$n}";
            }
        }

        return substr($base, 0, 30).'_'.bin2hex(random_bytes(4));
    }

    /**
     * La foto completa y serializable de lo publicado: lo que guarda cada versión y lo que leerá «Volver a esta versión».
     *
     * Desde el esquema 2 (0.23.0) también los agentes publicados (su foto, con su posición; sin estado) y las reglas.
     *
     * @return array{schema: int, settings: array<string, mixed>, procedures: list<array<string, mixed>>, agents: list<array<string, mixed>>, routing: list<array<string, mixed>>}
     */
    public static function snapshot(string $workspaceId): array
    {
        $settings = AgentSettings::current($workspaceId);
        $procedures = [];
        foreach (AgentProcedure::query()->where('workspace_id', $workspaceId)->whereNotNull('published')->orderBy('position')->orderBy('created_at')->get() as $i => $p) {
            $published = $p->asPublished();
            if ($published !== null) {
                $procedures[] = $published->snapshot() + ['position' => $i, 'origin' => $p->origin, 'template_key' => $p->template_key, 'example' => (string) ($p->example ?? '')];
            }
        }

        $agents = [];
        foreach (AgentProfile::query()->where('workspace_id', $workspaceId)->whereNotNull('published')->orderBy('position')->orderBy('created_at')->get() as $i => $a) {
            $agents[] = (array) $a->published + ['position' => $i];
        }

        return self::photo($settings, $procedures, $agents);
    }

    /**
     * La misma foto de lo que está en el estudio: lo publicado con el borrador encima (0.94.0, «Llevar a mis clientes»: una mejora se suma a
     * lo que ese cliente dejó a medias y deshacerla se lo devuelve).
     *
     * @return array{schema: int, settings: array<string, mixed>, procedures: list<array<string, mixed>>, agents: list<array<string, mixed>>, routing: list<array<string, mixed>>}
     */
    public static function draftSnapshot(string $workspaceId): array
    {
        $procedures = [];
        foreach (AgentProcedure::query()->where('workspace_id', $workspaceId)->where('reviewed', true)->where('pending_delete', false)->orderBy('position')->orderBy('created_at')->get() as $i => $p) {
            $procedures[] = $p->snapshot() + ['position' => $i, 'origin' => $p->origin, 'template_key' => $p->template_key, 'example' => (string) ($p->example ?? '')];
        }
        $agents = array_map(fn (AgentProfile $a, int $i): array => $a->snapshot() + ['position' => $i], $list = AgentProfile::draftFor($workspaceId), array_keys($list));

        return self::photo(self::overlay(AgentSettings::current($workspaceId)), $procedures, $agents);
    }

    /**
     * @param  list<array<string, mixed>>  $procedures
     * @param  list<array<string, mixed>>  $agents
     * @return array{schema: int, settings: array<string, mixed>, procedures: list<array<string, mixed>>, agents: list<array<string, mixed>>, routing: list<array<string, mixed>>}
     */
    private static function photo(AgentSettings $settings, array $procedures, array $agents): array
    {
        $values = [];
        foreach ([...self::SETTING_GROUPS, 'instruction_sections', 'profile'] as $field) {
            $values[$field] = self::read($settings, $field);
        }

        return ['schema' => self::SNAPSHOT_SCHEMA, 'settings' => $values, 'procedures' => $procedures, 'agents' => $agents, 'routing' => self::read($settings, 'routing')];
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
            'review' => $s->reviewRules(),
            'organize' => $s->organizeRules(),
            'charges' => $s->chargeRules(),
            'mail' => $s->mailRules(),
            'instruction_sections' => $s->instructionSections(),
            'instructions' => trim((string) ($s->instructions ?? '')),
            'profile' => $s->profileTexts(),
            'routing' => AgentRouting::normalize($s->getAttribute('routing')),
            default => ($v = trim((string) $s->getAttribute($field))) !== '' ? $v : null,
        };
    }

    /**
     * Los cambios de «Cómo atiende» grupo por grupo; en los que son listas, solo las partes que cambian.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{kind: string, key: string, name: string|null, change: string, before: mixed, after: mixed, fields?: list<string>}>
     */
    private static function settingChanges(array $before, array $after): array
    {
        $items = [];
        foreach (self::SETTING_GROUPS as $field) {
            $b = $before[$field] ?? null;
            $a = $after[$field] ?? null;
            if ($b == $a) {
                continue;
            }
            $item = ['kind' => 'setting', 'key' => $field, 'name' => null, 'change' => 'changed', 'before' => $b, 'after' => $a];
            if (is_array($b) && is_array($a)) {
                $keys = array_values(array_filter(array_unique([...array_keys($b), ...array_keys($a)]), fn ($k) => ($b[$k] ?? null) != ($a[$k] ?? null)));
                // «Cuando un cliente decide comprar» son dos claves y una sola decisión en la pantalla: van juntas (0.77.0).
                if ($field === 'handoff_rules' && array_intersect(['on_sale', 'notify_sale'], $keys) !== []) {
                    $keys = array_values(array_unique([...$keys, 'on_sale', 'notify_sale']));
                }
                $item['fields'] = array_map('strval', $keys);
                $item['before'] = array_intersect_key($b, array_flip($keys));
                $item['after'] = array_intersect_key($a, array_flip($keys));
            }
            $items[] = $item;
        }

        return $items;
    }

    /**
     * @param  array<string, string>  $texts
     * @return array<string, array{name: string|null, text: string}>
     */
    private static function profileItems(array $texts): array
    {
        return array_map(fn (string $t) => ['name' => null, 'text' => $t], $texts);
    }

    /**
     * Los procedimientos de una foto por su clave, en texto.
     *
     * @param  array<int|string, mixed>  $procedures
     * @return array<string, array{name: string|null, text: string}>
     */
    private static function procedureItems(array $procedures): array
    {
        $out = [];
        foreach ($procedures as $p) {
            if (is_array($p) && is_string($p['key'] ?? null)) {
                $out[$p['key']] = ['name' => (string) ($p['name'] ?? $p['key']), 'text' => self::procedureText($p)];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{key: string, title: string, body: string, conditions: array<string, mixed>}>  $sections
     * @return array<string, array{name: string|null, text: string}>
     */
    private static function sectionTexts(array $sections): array
    {
        $out = [];
        foreach ($sections as $section) {
            $when = AgentConditions::describe($section['conditions']);
            $out[$section['key']] = ['name' => $section['title'], 'text' => ($when !== '' ? $when.".\n" : '').$section['body']];
        }

        return $out;
    }

    /**
     * Los cambios de una lista por clave: agregadas, cambiadas y quitadas.
     *
     * @param  array<int|string, array{name: string|null, text: string}>  $before
     * @param  array<int|string, array{name: string|null, text: string}>  $after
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
