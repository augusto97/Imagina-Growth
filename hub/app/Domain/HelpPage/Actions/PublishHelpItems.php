<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Actions;

use App\Domain\HelpPage\Support\HelpCache;
use App\Domain\HelpPage\Support\HelpItem;
use App\Domain\HelpPage\Support\HelpItems;
use App\Domain\HelpPage\Support\HelpSettings;
use App\Domain\HelpPage\Support\HelpSlug;
use App\Domain\HelpPage\Support\HelpTopics;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **La** que muestra o quita respuestas de la página de ayuda y les cambia el tema (0.91.0): una desde su ficha o mil de una vez. Lo que trae algo
 * que parece interno no se muestra hasta que alguien diga que ya lo leyó: `reviewed` trae las marcas de lo que tuvo delante, y si el texto cambió
 * entretanto y ahora trae otra cosa, no vale. Vuelve en la respuesta, con sus motivos, y lo demás sí queda. Quién mostró o quitó cada cosa queda en
 * el registro de actividad.
 *
 * @phpstan-type Change array{id: string, show?: bool, topic?: string|null, reviewed?: list<string>}
 */
final class PublishHelpItems
{
    /** Cuántas caben en una petición. */
    public const MAX = 1000;

    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  list<Change>  $changes
     * @return list<HelpItem> las que no se mostraron porque falta leerlas
     */
    public function handle(Workspace $workspace, array $changes, ?string $userId): array
    {
        $byRef = [];
        foreach ($changes as $change) {
            $byRef[$change['id']] = $change;
        }
        // Dos personas mostrando a la vez: cada dirección es de una sola respuesta.
        $done = Cache::lock('igr:help-items:'.$workspace->id, 30)->block(10, fn (): array => DB::transaction(fn (): array => $this->apply($workspace, $byRef)));
        HelpCache::bump($workspace->id);
        $which = fn (array $titles): array => ['count' => count($titles), 'titles' => array_slice($titles, 0, 5)];
        if ($done['shown'] !== []) {
            $this->audit->handle('agent.help_shown', null, $which($done['shown']), $workspace->id, null, $userId);
        }
        if ($done['hidden'] !== []) {
            $this->audit->handle('agent.help_hidden', null, $which($done['hidden']), $workspace->id, null, $userId);
        }

        return $done['pending'];
    }

    /**
     * @param  array<string, Change>  $changes
     * @return array{shown: list<string>, hidden: list<string>, pending: list<HelpItem>}
     */
    private function apply(Workspace $workspace, array $changes): array
    {
        $done = ['shown' => [], 'hidden' => [], 'pending' => []];
        $country = strtoupper((string) ($workspace->country ?: 'CO'));
        $ids = array_filter(array_map(fn (string $ref): ?string => PrefixedId::decode(KnowledgeSource::ID_PREFIX, $ref), array_keys($changes)));
        KnowledgeSource::query()->whereIn('id', $ids)->lockForUpdate()->toBase()->pluck('id');
        AgentSettings::query()->where('workspace_id', $workspace->id)->lockForUpdate()->toBase()->value('workspace_id');
        $taken = KnowledgeSource::query()->whereNotNull('public_slug')->toBase()->pluck('public_slug')->map(fn ($slug): string => (string) $slug)->all();
        $taken = array_values($taken);
        $raw = KnowledgeSource::query()->whereIn('id', $ids)->toBase()->get(['id', 'public_topic', 'public_checked', 'public_at'])->keyBy('id');
        $topics = HelpSettings::topics($workspace);
        $rows = $policies = [];
        foreach (HelpItems::all($workspace) as $item) {
            $change = $changes[$item->ref] ?? null;
            if ($change === null) {
                continue;
            }
            $show = $change['show'] ?? $item->shown;
            $unread = $show && array_diff(array_column($item->findings, 'mark'), $change['reviewed'] ?? []) !== [];
            if ($unread) {
                $done['pending'][] = $item;
                if (! $item->shown) {
                    continue; // todavía no se muestra; su tema se elige al mostrarla
                }
            }
            $id = PrefixedId::decode(KnowledgeSource::ID_PREFIX, $item->ref);
            $topic = array_key_exists('topic', $change) ? self::topic($change['topic'], $topics) : null;
            $checked = $show && ! $unread ? HelpItems::marks($item->title, $item->body, $country) : null;
            if ($id === null) {
                $policies[substr($item->ref, strlen(HelpItems::PROFILE))] = ['show' => $show, 'topic' => $topic, 'checked' => $checked, 'item' => $item];
            } else {
                $slug = $item->slug;
                if ($show && $slug === null) {
                    $taken[] = $slug = HelpSlug::free($item->title, $taken);
                }
                $rows[$id] = [
                    'public_at' => $show ? ($raw[$id]->public_at ?? now()->toDateTimeString()) : null,
                    'public_slug' => $slug,
                    // Al mostrarla queda escrito el tema propuesto: así no cambia solo si después cambia el texto.
                    'public_topic' => $topic ?? ($raw[$id]->public_topic ?? null) ?? ($show ? $item->topic ?? HelpTopics::OTHER : null),
                    'public_checked' => $checked !== null ? json_encode($checked) : ($raw[$id]->public_checked ?? null),
                ];
            }
            if ($show !== $item->shown) {
                $done[$show ? 'shown' : 'hidden'][] = $item->title;
            }
        }
        $this->saveSources($workspace, $rows);
        $this->savePolicies($workspace, $policies);

        return $done;
    }

    /**
     * Mil respuestas en pocas consultas, y sin tocar su fecha de cambio: mostrarla no cambia lo que dice.
     *
     * @param  array<string, array<string, mixed>>  $rows
     */
    private function saveSources(Workspace $workspace, array $rows): void
    {
        foreach (array_chunk($rows, 200, true) as $chunk) {
            $sets = $bindings = [];
            foreach (['public_at', 'public_slug', 'public_topic', 'public_checked'] as $column) {
                $case = '';
                foreach ($chunk as $id => $row) {
                    $case .= ' when ? then ?';
                    array_push($bindings, $id, $row[$column]);
                }
                $sets[] = "{$column} = case id{$case} end";
            }
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            DB::update('update knowledge_sources set '.implode(', ', $sets)." where workspace_id = ? and id in ({$marks})", [...$bindings, $workspace->id, ...array_map(strval(...), array_keys($chunk))]);
        }
    }

    /** @param array<string, array{show: bool, topic: string|null, checked: list<string>|null, item: HelpItem}> $policies */
    private function savePolicies(Workspace $workspace, array $policies): void
    {
        if ($policies === []) {
            return;
        }
        // Un negocio con su horario puesto y sin haber abierto nunca el agente todavía no tiene esta fila.
        $settings = AgentSettings::query()->where('workspace_id', $workspace->id)->first() ?? AgentSettings::current($workspace->id);
        $public = HelpItems::shownPolicies($settings);
        foreach ($policies as $key => ['show' => $show, 'topic' => $topic, 'checked' => $checked, 'item' => $item]) {
            if (! $show) {
                unset($public[$key]);

                continue;
            }
            $before = $public[$key] ?? null;
            $public[$key] = ['at' => $before['at'] ?? now()->toIso8601String(), 'topic' => $topic ?? $before['topic'] ?? $item->topic ?? HelpTopics::OTHER,
                'checked' => $checked ?? $before['checked'] ?? [], 'chat' => $checked === null && ($before['chat'] ?? false)];
        }
        $settings->timestamps = ! $settings->exists; // mostrarla no cambia la ficha
        $settings->forceFill(['public_profile' => $public === [] ? null : $public])->save();
    }

    /** @param array<string, string> $topics */
    private static function topic(?string $topic, array $topics): string
    {
        return $topic !== null && isset($topics[$topic]) ? $topic : HelpTopics::OTHER;
    }
}
