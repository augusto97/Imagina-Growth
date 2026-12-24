<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Agency\Rollout\PieceParts;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Knowledge\Actions\SaveKnowledgeSource;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Knowledge\Support\KnowledgeLimits;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Text\PendingMarks;
use Illuminate\Database\Eloquent\Model;

/**
 * El agente con IA (0.94.0). La mejora se suma en su estudio, encima de lo que su equipo tenga a medias; mientras no se publique, sigue
 * atendiendo con lo de antes. «Lo que sabe» no tiene borrador: si ya atiende, las preguntas nuevas esperan a que alguien publique. Nunca lo
 * prende ni le cambia cuándo responde.
 */
final class AgentPiece extends Piece
{
    /** Las partes de una mejora que son de «Lo que sabe». */
    private const KNOWN = ['faq' => 'faq', 'text' => 'note'];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly AgentConfig $config,
        private readonly SaveKnowledgeSource $knowledge,
        private readonly KnowledgeLimits $limits,
    ) {}

    /** Siempre hay uno, aunque nadie lo haya tocado. */
    public function find(string $id): AgentSettings
    {
        return AgentSettings::current((string) $this->current->id());
    }

    public function name(Model $piece): string
    {
        $name = trim((string) $piece->getAttribute('persona_name'));

        return $name !== '' ? (string) __('Agente «:name»', ['name' => $name]) : (string) __('Agente con IA');
    }

    public function hasOwnDraft(Workspace $workspace, Model $piece): bool
    {
        return AgentConfig::changes($workspace->id) !== [];
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof AgentSettings && $piece->enabled;
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        return ['draft' => $this->hasOwnDraft($workspace, $piece), 'studio' => AgentConfig::draftSnapshot($workspace->id), 'published' => AgentConfig::snapshot($workspace->id), 'knowledge' => []];
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        $snapshot = ['schema' => $arrival->trace['raw']['schema']];
        foreach (['settings', 'procedures', 'agents', 'routing'] as $field) {
            $snapshot[$field] = (array) $arrival->item($field);
        }
        // Un agente nuevo llega sin acciones ni gente: son de cada negocio.
        $snapshot['agents'] = array_map(fn (array $a): array => $a + ['actions' => [], 'handoff_assignees' => []], array_values(array_filter($snapshot['agents'], 'is_array')));
        $room = AgentSettings::SECTIONS_MAX;
        if (count((array) ($snapshot['settings']['instruction_sections'] ?? [])) > $room) {
            $snapshot['settings']['instruction_sections'] = array_slice($snapshot['settings']['instruction_sections'], 0, $room);
            $arrival->notes[] = __('agency_rollout.notes.sections_full', ['max' => $room]);
        }
        $studio = array_intersect_key($arrival->trace['raw'], ['settings' => 1, 'procedures' => 1, 'agents' => 1, 'routing' => 1]);
        if (array_intersect_key($snapshot, $studio) !== $studio) {
            $this->config->importDraft($arrival->workspace, $snapshot, $arrival->user->id, log: false);
        }

        $changes = $this->knowledgeChanges($arrival);
        if ($changes === []) {
            return;
        }
        if ($piece instanceof AgentSettings && $piece->enabled) {
            $arrival->later['knowledge'] = $changes;
            $arrival->notes[] = __('agency_rollout.notes.knowledge_waits');
        } else {
            $arrival->later['done'] = $this->learn($arrival->workspace, $changes, $arrival->user);
        }
    }

    /**
     * Las preguntas y los textos que entran, cambian o se van.
     *
     * @return list<array{do: string, kind: string, title: string, question: string|null, body: string|null}>
     */
    private function knowledgeChanges(Arrival $arrival): array
    {
        $by = fn (mixed $list): array => array_column(array_map(fn (array $k): array => ['part' => PieceParts::knowledgeKey($k), 'row' => $k], array_values(array_filter((array) $list, 'is_array'))), 'row', 'part');
        $new = $by($arrival->merged['item']['knowledge'] ?? []);
        $seen = $by($arrival->trace['bundle']['item']['knowledge'] ?? []);
        $real = $by($arrival->trace['raw']['knowledge'] ?? []);
        $out = [];
        foreach ($new as $part => $row) {
            if (($seen[$part] ?? null) === $row) {
                continue;
            }
            $done = (array) $arrival->graft->onto($row, $real[$part] ?? null, $seen[$part] ?? null);
            if (PendingMarks::in([$done['question'] ?? '', $done['body'] ?? '']) !== []) {
                // «Escríbenos al [teléfono]» no puede quedar entre lo que el agente contesta.
                $arrival->notes[] = __('agency_rollout.notes.answer_open', ['name' => mb_strimwidth((string) ($done['question'] ?? $done['title'] ?? ''), 0, 60, '…')]);

                continue;
            }
            $out[] = ['do' => isset($seen[$part]) ? 'change' : 'add', 'kind' => (string) $done['kind'], 'title' => (string) ($done['title'] ?? ''), 'question' => $done['question'] ?? null, 'body' => (string) ($done['body'] ?? '')];
        }
        foreach (array_diff_key($seen, $new) as $part => $row) {
            $row = $real[$part] ?? $row;
            $out[] = ['do' => 'remove', 'kind' => (string) $row['kind'], 'title' => (string) ($row['title'] ?? ''), 'question' => $row['question'] ?? null, 'body' => null];
        }

        return $out;
    }

    /**
     * Las pone en «Lo que sabe» y devuelve lo que había, para deshacerlo.
     *
     * @param  list<array{do: string, kind: string, title: string, question: string|null, body: string|null}>  $changes
     * @return array{added: list<string>, was: list<array<string, mixed>>, full: int}
     */
    public function learn(Workspace $workspace, array $changes, User $user): array
    {
        $added = $was = [];
        $full = 0;
        $have = [];
        foreach (KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('kind', array_keys(self::KNOWN))->get() as $source) {
            $have[PieceParts::knowledgeKey($source->only(['kind', 'question', 'title']))] ??= $source;
        }
        foreach ($changes as $change) {
            $source = $have[PieceParts::knowledgeKey($change)] ?? null;
            if ($source !== null) {
                $was[] = $source->only(['kind', 'title', 'question', 'body', 'from_chat']);
            }
            if ($change['do'] === 'remove') {
                if ($source !== null) {
                    $this->knowledge->delete($source);
                }

                continue;
            }
            $words = KnowledgeText::wordCount($change['body'].' '.$change['question']);
            if ($source !== null) {
                if ($this->limits->fitsWords($workspace, $words, $source->id)) {
                    $this->knowledge->update($source, ['body' => $change['body']], null, $user->id);
                } else {
                    $full++;
                }
            } elseif ($this->limits->canAddSources($workspace) && $this->limits->fitsWords($workspace, $words)) {
                $added[] = $this->knowledge->create($workspace, $change['kind'], ['title' => $change['title'], 'question' => $change['question'], 'body' => $change['body']], null, $user->id)->id;
            } else {
                $full++;
            }
        }

        return ['added' => $added, 'was' => $was, 'full' => $full];
    }

    /**
     * Las preguntas de una mejora anterior que nadie publicó siguen esperando con las de la nueva, menos las que la nueva ya dice de otra forma.
     *
     * @param  list<array{do: string, kind: string, title: string, question: string|null, body: string|null}>  $old
     * @param  list<array{do: string, kind: string, title: string, question: string|null, body: string|null}>  $new
     * @param  array<string, mixed>  $version  la versión nueva de la plantilla
     * @return list<array{do: string, kind: string, title: string, question: string|null, body: string|null}>
     */
    public static function stillWaiting(array $old, array $new, array $version): array
    {
        $has = array_map(fn (mixed $k): string => PieceParts::knowledgeKey((array) $k), (array) ($version['item']['knowledge'] ?? []));
        $said = array_map(PieceParts::knowledgeKey(...), $new);

        return array_values([...array_filter($old, fn (array $c): bool => ! in_array($key = PieceParts::knowledgeKey($c), $said, true) && in_array($key, $has, true) === ($c['do'] !== 'remove')), ...$new]);
    }

    public function unpublished(Workspace $workspace, Model $piece): bool
    {
        return AgentConfig::changes($workspace->id) !== [];
    }

    public function publish(Workspace $workspace, Model $piece, User $user, array $later): Outcome
    {
        $open = PendingMarks::message($this->read(AgentConfig::draftSnapshot($workspace->id)));
        if ($open !== null) {
            return Outcome::draft($open);
        }
        $this->config->publish($workspace, $user->id);

        return Outcome::live(($later['knowledge'] ?? []) === [] ? [] : ['knowledge' => $this->learn($workspace, $later['knowledge'], $user)]);
    }

    /**
     * Lo que el agente lee o dice: ahí no puede quedar un «[teléfono]».
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<mixed>
     */
    private function read(array $snapshot): array
    {
        $on = array_filter((array) $snapshot['procedures'], fn (array $p): bool => ($p['status'] ?? null) === 'active');

        return [$snapshot['settings']['instruction_sections'] ?? null, $snapshot['settings']['personality'] ?? null, $snapshot['settings']['scope'] ?? null, array_values($on), $snapshot['agents']];
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        $published = AgentConfig::snapshot($workspace->id) != $before['published'];
        if ($published) {
            $this->config->importDraft($workspace, (array) $before['published'], $user->id, log: false);
            $this->config->publish($workspace, $user->id, 'undo');
        }
        if (($before['draft'] ?? false) === true) {
            $this->config->importDraft($workspace, (array) $before['studio'], $user->id, log: false);
        } elseif (! $published) {
            $this->config->discard($workspace, $user->id, log: false);
        }
        $this->forget($workspace, (array) ($before['knowledge'] ?? []), $user);
    }

    /**
     * «Lo que sabe» como estaba.
     *
     * @param  array{added?: list<string>, was?: list<array<string, mixed>>}  $done
     */
    private function forget(Workspace $workspace, array $done, User $user): void
    {
        foreach (KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereKey($done['added'] ?? [])->get() as $source) {
            $this->knowledge->delete($source);
        }
        $have = [];
        foreach (KnowledgeSource::query()->where('workspace_id', $workspace->id)->whereIn('kind', array_keys(self::KNOWN))->get() as $source) {
            $have[PieceParts::knowledgeKey($source->only(['kind', 'question', 'title']))] ??= $source;
        }
        foreach ($done['was'] ?? [] as $row) {
            $source = $have[PieceParts::knowledgeKey($row)] ?? null;
            if ($source === null) {
                $this->knowledge->create($workspace, (string) $row['kind'], ['title' => (string) $row['title'], 'question' => $row['question'] ?? null, 'body' => (string) $row['body'], 'from_chat' => (bool) ($row['from_chat'] ?? false)], null, $user->id);
            } elseif ($source->body !== $row['body']) {
                $this->knowledge->update($source, ['body' => (string) $row['body'], 'title' => (string) $row['title']], null, $user->id);
            }
        }
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void {}
}
