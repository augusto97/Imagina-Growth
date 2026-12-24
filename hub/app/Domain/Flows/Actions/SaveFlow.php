<?php

declare(strict_types=1);

namespace App\Domain\Flows\Actions;

use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Graph\GraphValidator;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Says\FlowPhrases;
use App\Domain\Flows\Support\FlowRules;
use App\Domain\Flows\Watches\WatchRule;
use App\Support\EditRevision;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Crea o actualiza un flujo y su borrador. El grafo del borrador se guarda
 * aunque tenga errores (se puede seguir editando); los errores se devuelven y
 * bloquean solo al publicar.
 *
 * En una automatización ya publicada, el disparador, la meta, la reentrada y las exclusiones también van al borrador (0.78.0):
 * antes valían al guardar y quien compraba recibía el mensaje viejo con el disparador nuevo. El nombre, la descripción y el
 * grupo de control valen al momento.
 */
final class SaveFlow
{
    public function __construct(
        private readonly FlowRules $rules,
        private readonly GraphValidator $validator,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @param  array<string, mixed>  $data  name, description, trigger, goal, reentry_policy, exclusions, holdout_pct, graph
     * @return array{flow: Flow, issues: array<string, list<string>>}
     */
    public function handle(?Flow $flow, array $data, ?string $userId = null): array
    {
        $settings = $this->rules->normalize($data, $flow);
        foreach (['name', 'description', 'template_key'] as $field) {
            if (array_key_exists($field, $data)) {
                $settings[$field] = $data[$field] === null ? null : mb_substr(trim((string) $data[$field]), 0, $field === 'description' ? 500 : 160);
            }
        }
        if ($flow === null) {
            $flow = Flow::query()->create($settings + [
                'workspace_id' => $this->current->id(),
                'name' => __('Automatización sin nombre'),
                'status' => Flow::DRAFT,
                'trigger' => ['type' => null],
                // «Cuando algo no pasa» (0.93.0) vale cada vez: el mismo cliente puede quedar esperando otro día. «Si el cliente dice…», una
                // vez al día: quien pide su dinero en tres mensajes seguidos lo pidió una vez.
                'reentry_policy' => match ($settings['trigger']['type'] ?? null) {
                    WatchRule::TYPE => ['mode' => 'always'],
                    FlowPhrases::TYPE => ['mode' => 'every_days', 'days' => 1],
                    default => ['mode' => 'once'],
                },
                'holdout_pct' => 0,
                'created_by' => $userId,
            ]);
        } elseif ($settings !== []) {
            $drafted = $flow->current_version_id === null ? [] : array_intersect_key($settings, array_flip(Flow::DRAFTED));
            $flow->forceFill(array_diff_key($settings, $drafted))->save();
        }
        if (array_key_exists('graph', $data) || $flow->draftVersion() === null && $flow->current_version_id === null) {
            $this->saveDraft($flow, (array) ($data['graph'] ?? self::emptyGraph()));
        }
        if (($drafted ?? []) !== []) {
            $this->draftSettings($flow, $drafted);
        }

        return ['flow' => $flow, 'issues' => $this->issues($flow)];
    }

    /** @param array<mixed> $graph */
    public function saveDraft(Flow $flow, array $graph): FlowVersion
    {
        $clean = Graph::fromArray($graph)->toArray();
        $draft = $flow->draftVersion();
        if ($draft !== null) {
            $draft->forceFill(['graph' => $clean])->save();

            return $draft;
        }
        $next = (int) FlowVersion::query()->where('flow_id', $flow->id)->max('version') + 1;

        return FlowVersion::query()->create(['workspace_id' => $flow->workspace_id, 'flow_id' => $flow->id, 'version' => $next, 'graph' => $clean]);
    }

    /**
     * Guarda en el borrador los ajustes que cambian frente a los publicados (si vuelven a ser iguales, dejan de esperar).
     *
     * @param  array<string, mixed>  $settings
     */
    public function draftSettings(Flow $flow, array $settings): void
    {
        $draft = $flow->draftVersion();
        $settings += (array) ($draft->settings ?? []);
        $changed = array_filter($settings, fn (string $key): bool => in_array($key, Flow::DRAFTED, true) && $settings[$key] != $flow->getAttribute($key), ARRAY_FILTER_USE_KEY);
        if ($draft === null && $changed === []) {
            return;
        }
        $draft ??= $this->saveDraft($flow, (array) ($flow->currentVersion()->graph ?? self::emptyGraph()));
        $draft->forceFill(['settings' => $changed === [] ? null : $changed])->save();
    }

    /** La huella de lo que se edita: si cambió desde que se abrió la pantalla, no se guarda encima (`EditRevision`). */
    public static function revision(Flow $flow): string
    {
        return EditRevision::of([$flow->name, $flow->description, $flow->holdout_pct, $flow->editing(), $flow->current_version_id, ($flow->draftVersion() ?? $flow->currentVersion())?->graph]);
    }

    /** @return array<string, list<string>> errores del borrador (o de la versión vigente si no hay borrador) */
    public function issues(Flow $flow): array
    {
        $version = $flow->draftVersion() ?? $flow->currentVersion();

        return $version === null ? [] : $this->validator->validate($version->parsed(), $flow->workspace_id, (array) ($flow->editing()['trigger'] ?? []));
    }

    /** @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} */
    public static function emptyGraph(): array
    {
        return ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => [], 'position' => ['x' => 0, 'y' => 0]]], 'edges' => []];
    }
}
