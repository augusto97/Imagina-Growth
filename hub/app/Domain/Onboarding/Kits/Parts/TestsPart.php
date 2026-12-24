<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Intelligence\Ai\Agent\Actions\SaveAgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProcedure;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use Illuminate\Database\Eloquent\Model;

/**
 * Las pruebas del agente (0.89.0): conversaciones que un cliente de verdad tendría, con lo que debe y no debe hacer. No corren solas:
 * las corre una persona desde «Calidad».
 *
 * @extends RecordsPart<AgentTestCase>
 */
final class TestsPart extends RecordsPart
{
    public function __construct(private readonly SaveAgentTestCase $save) {}

    public function key(): string
    {
        return 'tests';
    }

    public function module(): string
    {
        return 'ai_agent';
    }

    protected function wanted(KitRun $run): array
    {
        return array_map(fn (array $t): array => [
            'item' => self::slug($t['name']), 'title' => $t['name'], 'names' => [KitText::name($t['name'])],
            'needs' => KitText::blanksIn(...$t['messages'], ...array_column($t['criteria'], 'text')),
            'detail' => self::detail([
                __('kits.detail.customer') => implode("\n", $t['messages']),
                __('kits.detail.must') => implode("\n", array_column(array_filter($t['criteria'], fn (array $c): bool => $c['kind'] === 'must'), 'text')),
                __('kits.detail.must_not') => implode("\n", array_column(array_filter($t['criteria'], fn (array $c): bool => $c['kind'] === 'must_not'), 'text')),
                __('kits.detail.ends') => ($t['expect']['handoff'] ?? false) ? (string) __('kits.detail.with_person') : null,
            ]),
            'data' => $t,
        ], $run->kit->tests);
    }

    protected function existing(KitRun $run): array
    {
        return array_values(AgentTestCase::query()->orderBy('id')->get()->all());
    }

    protected function find(string $id): ?AgentTestCase
    {
        return AgentTestCase::query()->find($id);
    }

    protected function names(Model $model): array
    {
        return [KitText::name($model->name)];
    }

    protected function title(Model $model): string
    {
        return $model->name;
    }

    protected function content(Model $model): mixed
    {
        return $model->only(['name', 'messages', 'criteria', 'situation', 'expect', 'status']);
    }

    protected function create(KitRun $run, array $data): AgentTestCase
    {
        $expect = (array) $data['expect'];
        // La situación que debía abrir puede ser una del negocio con otra clave: entonces no se revisa cuál abrió.
        if (isset($expect['procedure']) && ! AgentProcedure::query()->where('key', $expect['procedure'])->exists()) {
            unset($expect['procedure']);
        }

        return $this->save->create($run->workspace, ['name' => $data['name'], 'messages' => array_map($run->text(...), $data['messages']),
            'criteria' => array_map(fn (array $c): array => ['kind' => $c['kind'], 'text' => $run->text($c['text'])], $data['criteria']),
            'situation' => $data['situation'], 'expect' => $expect], 'own', $run->userId);
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        $this->save->delete($model, $run->userId);

        return true;
    }

    protected function room(KitRun $run): array
    {
        $max = (int) config('igr-ai.tests.max_saved', 100);

        return ['left' => $max - AgentTestCase::query()->count(), 'reason' => __('kits.full.tests', ['max' => $max])];
    }
}
