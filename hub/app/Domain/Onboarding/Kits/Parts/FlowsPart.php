<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Flows\Actions\CreateFlowFromLibrary;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryCatalog;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Flows\Models\FlowVersion;
use App\Domain\Flows\Watches\WatchedMoments;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Database\Eloquent\Model;

/**
 * Las automatizaciones de la biblioteca (0.89.0), **siempre en borrador** (`CreateFlowFromLibrary::draft`): no le escriben a nadie ni
 * mandan sus textos a Meta. No se crean la que el plan no incluye, la que necesita una tienda si la web no la tiene, ni una que
 * haría lo mismo que otra que el negocio ya usa. Las plantillas que traen también se anotan, para quitarlas con ellas.
 *
 * @extends RecordsPart<Flow>
 */
final class FlowsPart extends RecordsPart
{
    /** Las plantillas que llegan con una automatización, en el registro. */
    private const TEMPLATE = 'template';

    public function __construct(private readonly CreateFlowFromLibrary $library, private readonly TemplatesPart $templates, private readonly RecordAuditLog $audit) {}

    public function key(): string
    {
        return 'flows';
    }

    protected function wanted(KitRun $run): array
    {
        $names = Flow::query()->whereNotNull('template_key')->where('status', '!=', Flow::ARCHIVED)->pluck('name', 'template_key')->all();
        $out = [];
        foreach ($run->kit->flows as $key) {
            $flow = FlowLibrary::find($key);
            if ($flow !== null) {
                $out[] = ['item' => $key, 'title' => (string) $flow['name'], 'names' => [$key, KitText::name((string) $flow['name'])], 'needs' => [],
                    'detail' => self::detail(['' => (string) $flow['description']]), 'skip' => self::skip($run, $key, $flow, $names), 'data' => ['key' => $key]];
            }
        }

        return $out;
    }

    protected function existing(KitRun $run): array
    {
        return array_values(Flow::query()->where('status', '!=', Flow::ARCHIVED)->orderBy('id')->get()->all());
    }

    protected function find(string $id): ?Flow
    {
        return Flow::query()->where('status', '!=', Flow::ARCHIVED)->find($id);
    }

    protected function names(Model $model): array
    {
        return array_values(array_filter([(string) $model->template_key, KitText::name($model->name)]));
    }

    protected function title(Model $model): string
    {
        return $model->name;
    }

    protected function content(Model $model): mixed
    {
        return [$model->only(['name', 'description', 'status', 'trigger', 'goal', 'reentry_policy', 'exclusions', 'holdout_pct', 'test_recipients', 'current_version_id']), $model->waiting_since !== null,
            FlowVersion::query()->where('flow_id', $model->id)->orderBy('version')->get()->map(fn (FlowVersion $v): array => $v->only(['version', 'graph', 'settings']))->all()];
    }

    public function apply(KitRun $run): array
    {
        $before = Template::query()->inLibrary()->pluck('id')->all();
        $items = parent::apply($run);
        foreach (Template::query()->inLibrary()->whereNotIn('id', $before)->get() as $template) {
            $run->ledger->put($this->key(), 'tpl:'.$template->library_key, self::TEMPLATE, $template->id, KitText::hash($this->templates->content($template)));
        }

        return $items;
    }

    /** Primero las automatizaciones y después sus plantillas: una que todavía se usa no se quita. */
    public function undo(KitRun $run, array $entries): array
    {
        $kept = parent::undo($run, array_values(array_filter($entries, fn (array $e): bool => $e['type'] !== self::TEMPLATE)));
        foreach ($entries as $entry) {
            $template = $entry['type'] === self::TEMPLATE ? $this->templates->find((string) $entry['id']) : null;
            if ($template !== null && KitText::hash($this->templates->content($template)) === $entry['hash']) {
                // Si la usa una que se queda, también se queda, y ya se dijo cuál es.
                $this->templates->remove($run, $template);
            } elseif ($template !== null) {
                $kept[] = $this->templates->title($template);
            }
        }

        return $kept;
    }

    protected function create(KitRun $run, array $data): Flow
    {
        return $this->library->draft((string) $data['key'], $run->userId)['flow'];
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        if ($model->current_version_id !== null || FlowRun::query()->where('flow_id', $model->id)->exists()) {
            return false;
        }
        FlowVersion::query()->where('flow_id', $model->id)->delete();
        $model->delete();
        $this->audit->handle('flow.deleted', $model, ['name' => $model->name], $run->workspace->id, null, $run->userId);

        return true;
    }

    /**
     * Por qué no le sirve a este negocio, o null.
     *
     * @param  array<string, mixed>  $flow
     * @param  array<array-key, mixed>  $names  las de la biblioteca que ya tiene: clave → nombre
     */
    private static function skip(KitRun $run, string $key, array $flow, array $names): ?string
    {
        foreach (self::modules($key, $flow) as $module) {
            if (! $run->context->module($module)) {
                return __('kits.skip.module', ['module' => __("strategies.modules.{$module}")]);
            }
        }
        if (LibraryCatalog::audience($key) === 'store' && $run->context->hasSite() && ! $run->context->hasStore()) {
            if (! $run->context->sellsByChat()) {
                return __('kits.skip.store');
            }
            if (LibraryCatalog::needsOrders($key)) {
                return __('kits.skip.orders');
            }
        }
        foreach (CreateFlowFromLibrary::EXCLUSIVE[$key] ?? [] as $sibling) {
            if (isset($names[$sibling])) {
                return __('kits.skip.sibling', ['name' => (string) $names[$sibling]]);
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $flow
     * @return list<string> los módulos del plan que necesita: los de su estrategia y la agenda si arranca con una cita
     */
    private static function modules(string $key, array $flow): array
    {
        $strategy = LibraryCatalog::strategy($key);
        $modules = $strategy !== null ? StrategyRegistry::find($strategy)->modules ?? [] : [];
        $booking = str_starts_with((string) ($flow['trigger']['event'] ?? ''), 'appointment.')
            || app(WatchedMoments::class)->get((string) ($flow['trigger']['moment'] ?? ''))?->subject() === 'appointment';

        return array_values(array_unique($booking ? [...$modules, 'bookings'] : $modules));
    }
}
