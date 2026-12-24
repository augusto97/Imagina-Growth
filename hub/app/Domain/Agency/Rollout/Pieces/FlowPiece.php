<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\WaitingForMeta;
use App\Domain\Flows\Triggers\TriggerIndex;
use App\Domain\Templates\Actions\SubmitWhatsAppTemplate;
use App\Domain\Templates\Models\Template;
use App\Domain\Templates\Support\TemplateChecks;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Una automatización (0.94.0). La mejora llega a su borrador: la que está prendida sigue con su versión y quien va a la mitad termina la que
 * empezó. Un mensaje que cambia es otro mensaje al que apunta el borrador, así que el que está saliendo no se toca.
 */
final class FlowPiece extends Piece
{
    public function __construct(
        private readonly SaveFlow $save,
        private readonly PublishFlow $publishFlow,
        private readonly ChangeFlowStatus $status,
        private readonly SubmitWhatsAppTemplate $submit,
        private readonly TriggerIndex $index,
    ) {}

    public function find(string $id): ?Flow
    {
        $flow = Flow::findByPublicId($id);

        return $flow === null || $flow->status === Flow::ARCHIVED ? null : $flow;
    }

    public function name(Model $piece): string
    {
        return (string) $piece->getAttribute('name');
    }

    public function hasOwnDraft(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Flow && $piece->current_version_id !== null && $piece->draftVersion() !== null;
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Flow && $piece->isActive();
    }

    public function problems(Workspace $workspace, Model $piece): array
    {
        assert($piece instanceof Flow);
        $out = [];
        foreach ($this->save->issues($piece) as $step => $messages) {
            foreach ($messages as $message) {
                $out[] = $step.'|'.$message;
            }
        }

        return $out;
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        assert($piece instanceof Flow);
        $draft = $piece->draftVersion();

        return ['version' => $piece->current_version_id, 'row' => $piece->only(['description', ...Flow::DRAFTED]),
            'draft' => $draft === null ? null : ['graph' => $draft->graph, 'settings' => $draft->settings]];
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        assert($piece instanceof Flow);
        $data = [];
        foreach (['description', 'trigger', 'goal', 'reentry_policy'] as $field) {
            if ($arrival->touches($field)) {
                $data[$field] = $arrival->item($field);
            }
        }
        $graph = $this->graph($arrival);
        try {
            $this->save->handle($piece, $data + ['graph' => $graph], $arrival->user->id);
        } catch (InvalidFlow) {
            // Empieza con algo que este negocio no tiene (un grupo, un evento): el resto sí entra.
            unset($data['trigger'], $data['goal']);
            $arrival->notes[] = __('agency_rollout.notes.start_not_here');
            $this->save->handle($piece, $data + ['graph' => $graph], $arrival->user->id);
        }
    }

    /** @return array<string, mixed> el recorrido como queda en este negocio */
    private function graph(Arrival $arrival): array
    {
        $new = (array) ($arrival->merged['item']['graph'] ?? []);
        $by = fn (mixed $nodes): array => array_column(array_filter((array) $nodes, 'is_array'), null, 'id');
        $real = $by($arrival->trace['raw']['graph']['nodes'] ?? []);
        $seen = $by($arrival->trace['bundle']['item']['graph']['nodes'] ?? []);
        $nodes = [];
        foreach ((array) ($new['nodes'] ?? []) as $node) {
            $id = (string) $node['id'];
            $ref = $node['config']['template_id']['key'] ?? null;
            if (is_string($ref) && str_starts_with($ref, 'step:')) {
                // Su mensaje cambió: uno nuevo, y el paso lo dice por su ID, no por la clave de la biblioteca.
                $was = $seen[$id]['config']['template_id']['key'] ?? null;
                unset($node['config']['template_id'], $node['config']['template_key']);
                $message = $arrival->message($ref, is_string($was) ? $was : null);
                $done = $this->node($arrival, $node, $real[$id] ?? null, $seen[$id] ?? null);
                unset($done['config']['template_key']);
                $done['config']['template_id'] = $message === null ? null : Template::ID_PREFIX.'_'.$message;
                $nodes[] = $done;

                continue;
            }
            $nodes[] = $this->node($arrival, $node, $real[$id] ?? null, $seen[$id] ?? null);
        }

        return ['nodes' => $nodes, 'edges' => array_values((array) ($new['edges'] ?? []))];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>|null  $real
     * @param  array<string, mixed>|null  $seen
     * @return array<string, mixed>
     */
    private function node(Arrival $arrival, array $node, ?array $real, ?array $seen): array
    {
        $done = $real === null || $seen === null ? $arrival->graft->arrive($node) : $arrival->graft->onto($node, $real, $seen);

        return is_array($done) ? $done : $node;
    }

    public function unpublished(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Flow && $piece->current_version_id !== null && $piece->draftVersion() !== null;
    }

    public function prepare(Workspace $workspace, Model $piece): void
    {
        assert($piece instanceof Flow);
        $send = [];
        foreach ((array) ($piece->draftVersion()->graph['nodes'] ?? []) as $node) {
            if (($node['type'] ?? null) !== NodeTypes::SEND_WHATSAPP || ! is_string($node['config']['template_id'] ?? null)) {
                continue;
            }
            $template = Template::query()->find(TemplateRef::decode($node['config']['template_id']));
            if ($template !== null && $template->wa_template_id === null && trim((string) $template->body_text) !== '') {
                $account = $node['config']['channel_account_id'] ?? null;
                $send[] = [$template, is_string($account) && $account !== '' ? $account : null];
            }
        }
        // Si a uno le falta algo, no se manda ninguno: Meta no deja corregirlo mientras lo revisa.
        foreach ($send as [$template]) {
            if (($missing = TemplateChecks::missing($template)) !== null) {
                throw ValidationException::withMessages(['piece' => __('«:name»: :problem', ['name' => $template->name, 'problem' => $missing])]);
            }
        }
        foreach ($send as [$template, $account]) {
            $this->submit->handle($workspace, $template, $account);
        }
    }

    public function publish(Workspace $workspace, Model $piece, User $user, array $later): Outcome
    {
        assert($piece instanceof Flow);
        $draft = $piece->draftVersion();
        if ($draft === null) {
            return Outcome::live();
        }
        $check = WaitingForMeta::check($workspace->id, (array) $draft->graph);
        if ($check['blocked'] !== []) {
            return Outcome::draft($check['blocked'][0]);
        }
        if ($check['pending'] !== []) {
            return Outcome::waiting();
        }
        // Si cambió desde cuánto empieza, los que ya lo cumplen no reciben todo de golpe por una mejora.
        $trigger = (array) ($piece->editing()['trigger'] ?? []);
        $onlyNew = ($trigger['type'] ?? null) === 'threshold' && $trigger != $piece->trigger ? true : null;
        try {
            $this->publishFlow->handle($piece, $user->id, onlyNew: $onlyNew);
        } catch (InvalidFlow $e) {
            return Outcome::draft(self::first($e));
        }

        return Outcome::live();
    }

    public function sent(Workspace $workspace, Model $piece, array $before): int
    {
        if (! $piece instanceof Flow || $piece->current_version_id === null || $piece->current_version_id === ($before['version'] ?? null)) {
            return 0;
        }
        $since = $piece->currentVersion()?->published_at;

        return $since === null ? 0 : DB::table('messages as m')->where('m.workspace_id', $workspace->id)->where('m.flow_id', $piece->id)->where('m.created_at', '>=', $since)
            ->whereNotIn('m.status', ['denied', 'skipped', 'failed'])
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('flow_runs as r')->whereRaw('r.id = SUBSTRING(m.idempotency_key, 5, 26)')->where('r.flow_version_id', $piece->current_version_id))->count();
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        assert($piece instanceof Flow);
        $piece->forceFill(['description' => $before['row']['description'] ?? null])->save();
        $version = $before['version'] ?? null;
        if (is_string($version) && $piece->current_version_id !== $version && ($old = FlowVersion::query()->find($version)) !== null) {
            // La de antes, publicada otra vez: quien va a la mitad de la nueva la termina.
            $draft = $this->save->saveDraft($piece, (array) $old->graph);
            $draft->forceFill(['settings' => array_intersect_key((array) $before['row'], array_flip(Flow::DRAFTED))])->save();
            $this->publishFlow->handle($piece->refresh(), $user->id, onlyNew: ($before['row']['trigger']['type'] ?? null) === 'threshold' ? true : null);
            $piece->refresh();
        }
        $draft = $piece->draftVersion();
        if (is_array($before['draft'] ?? null)) {
            $draft = $this->save->saveDraft($piece, (array) $before['draft']['graph']);
            $draft->forceFill(['settings' => $before['draft']['settings'] ?? null])->save();
        } elseif ($draft !== null) {
            FlowRun::query()->where('flow_version_id', $draft->id)->update(['flow_version_id' => $piece->current_version_id ?? $draft->id]);
            $draft->delete();
        }
        if ($piece->current_version_id === null) {
            $piece->forceFill(array_diff_key((array) $before['row'], ['exclusions' => 1]))->save();
        }
        $this->index->forget($workspace->id);
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void
    {
        assert($piece instanceof Flow);
        if ($piece->current_version_id === null && ! FlowRun::query()->where('flow_id', $piece->id)->exists()) {
            FlowVersion::query()->where('flow_id', $piece->id)->delete();
            $piece->delete();
        } else {
            $this->status->handle($piece, Flow::ARCHIVED);
        }
        $this->index->forget($workspace->id);
    }

    private static function first(InvalidFlow $e): string
    {
        $errors = $e->errors;
        $text = null;
        array_walk_recursive($errors, function (mixed $v) use (&$text): void {
            $text ??= is_string($v) ? $v : null;
        });

        return $text ?? $e->getMessage();
    }
}
