<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Support\ProcedureLimits;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use Illuminate\Database\Eloquent\Model;

/**
 * Las situaciones que sabe manejar el agente (0.89.0). Quedan en el borrador del estudio, prendidas si no les falta nada: los
 * chats no las usan hasta que alguien publique. Una ya publicada se quita como en el estudio: al publicar. Mientras tanto, aquí
 * cuenta como quitada, y si vuelve a hacer falta es esa misma la que regresa.
 *
 * Si el negocio ya tiene prendida la plantilla del estudio que sirve para lo mismo (`same_as`), se queda la suya: dos para una
 * misma situación harían dudar al agente.
 *
 * @extends RecordsPart<AgentProcedure>
 */
final class ProceduresPart extends RecordsPart
{
    public function __construct(private readonly SaveAgentProcedure $save, private readonly ProcedureLimits $limits) {}

    public function key(): string
    {
        return 'procedures';
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    protected function wanted(KitRun $run): array
    {
        return array_map(fn (array $p): array => [
            'item' => $p['key'], 'title' => $p['name'], 'names' => [$p['key'], KitText::name($p['name'])], 'like' => $p['same_as'],
            'needs' => KitText::blanksIn($p['trigger'], $p['steps'], (string) $p['cautions'], (string) $p['handoff']),
            'detail' => self::detail([__('kits.detail.when') => $p['trigger'], __('kits.detail.steps') => KitText::forPerson($p['steps']), __('kits.detail.cautions') => $p['cautions'], __('kits.detail.handoff') => $p['handoff']]),
            'data' => $p,
        ], $run->kit->procedures);
    }

    protected function existing(KitRun $run): array
    {
        return array_values(AgentProcedure::query()->where('pending_delete', false)->orderBy('position')->orderBy('created_at')->get()->all());
    }

    protected function find(string $id): ?AgentProcedure
    {
        return AgentProcedure::query()->where('pending_delete', false)->find($id);
    }

    protected function names(Model $model): array
    {
        return array_values(array_filter([$model->key, KitText::name($model->name), $model->template_key]));
    }

    /** Solo una prendida: la que quedó apagada o a medias no la usa el agente. */
    protected function alike(Model $model): array
    {
        return $model->status === 'active' ? array_values(array_filter([$model->key, $model->template_key])) : [];
    }

    protected function title(Model $model): string
    {
        return $model->name;
    }

    protected function content(Model $model): mixed
    {
        return $model->snapshot() + ['pending_delete' => $model->pending_delete];
    }

    protected function create(KitRun $run, array $data): AgentProcedure
    {
        $values = $this->texts($run, $data) + ['key' => $data['key'], 'tools' => $data['tools'], 'example' => $data['example'],
            'status' => ProcedureLimits::canActivate($run->workspace->id) ? 'active' : 'off'];
        $leaving = AgentProcedure::query()->where('key', $data['key'])->where('pending_delete', true)->first();

        return $leaving !== null ? $this->save->update($run->workspace, $this->save->restore($run->workspace, $leaving, $run->userId), $values, $run->userId)
            : $this->save->create($run->workspace, $values, 'template', $run->userId, $data['key']);
    }

    protected function upToDate(KitRun $run, Model $model, array $data): bool
    {
        $texts = $this->texts($run, $data);

        return $model->only(array_keys($texts)) == $texts;
    }

    protected function update(KitRun $run, Model $model, array $data): void
    {
        $this->save->update($run->workspace, $model, $this->texts($run, $data), $run->userId);
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        $this->save->delete($run->workspace, $model, $run->userId);

        return true;
    }

    protected function room(KitRun $run): array
    {
        $usage = $this->limits->usage($run->workspace);

        return ['left' => $usage['max'] - $usage['count'], 'reason' => __('kits.full.procedures', ['max' => $usage['max']])];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, trigger: string, steps: string, cautions: string|null, handoff: string|null}
     */
    private function texts(KitRun $run, array $data): array
    {
        $text = fn (string $field): ?string => $data[$field] !== null ? $run->text((string) $data[$field]) : null;

        return ['name' => (string) $data['name'], 'trigger' => (string) $text('trigger'), 'steps' => (string) $text('steps'), 'cautions' => $text('cautions'), 'handoff' => $text('handoff')];
    }
}
