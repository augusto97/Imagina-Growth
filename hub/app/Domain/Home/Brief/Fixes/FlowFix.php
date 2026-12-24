<?php

declare(strict_types=1);

namespace App\Domain\Home\Brief\Fixes;

use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\InvalidFlow;
use App\Domain\Home\Brief\BriefPoint;
use App\Domain\Home\Models\HomeBriefFix;
use App\Domain\Intelligence\Insights\Actions\ReopenInsight;
use App\Domain\Intelligence\Insights\Actions\RunInsightAction;
use App\Domain\Intelligence\Insights\Money;
use App\Domain\Intelligence\Models\Insight;
use App\Domain\Strategies\Actions\ActivateStrategy;
use App\Domain\Strategies\Actions\PauseStrategy;
use App\Domain\Strategies\Blocks\BlockState;
use App\Domain\Strategies\Blocks\FlowBlock;
use App\Domain\Strategies\Models\WorkspaceStrategy;
use App\Domain\Strategies\Queries\StrategyCatalog;
use App\Domain\Strategies\StrategyRegistry;
use App\Domain\Strategies\Support\PlanRequired;
use App\Domain\Strategies\Support\Requirement;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Strategies\Support\StrategyNotReady;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Prender algo desde «Para hoy» (`fix.kind: flow`, `payload: {strategy?, library_key?, insight?}`; 0.89.0): la hoja dice qué hace, cómo se ve
 * y de cuánto es el cupón si da uno (se puede cambiar o quitar), y «Prender» hace lo mismo que la pantalla de estrategias
 * (`ActivateStrategy`). Una automatización de la biblioteca que no es de ninguna estrategia se prende igual (`FlowBlock`).
 *
 * «Deshacer» la deja en pausa y vuelve a abrir la recomendación de la que salió.
 */
final class FlowFix implements FixHandler
{
    public function __construct(
        private readonly StrategyCatalog $catalog,
        private readonly ActivateStrategy $activate,
        private readonly PauseStrategy $pause,
        private readonly RunInsightAction $insights,
        private readonly ReopenInsight $reopen,
    ) {}

    public function handles(BriefPoint $point): bool
    {
        $payload = $point->fix['payload'] ?? [];

        return $point->fix['kind'] === 'flow' && (self::strategy($payload) !== null || is_string($payload['library_key'] ?? null));
    }

    public function sheet(Workspace $workspace, BriefPoint $point, FixRequest $request): FixSheet
    {
        $payload = $point->fix['payload'] ?? [];
        $known = $request->context->strategies;
        $percent = $request->number('discount');
        try {
            $about = ($key = self::strategy($payload)) !== null ? $this->strategyDetail($workspace, $key, $known, $percent) : self::flowDetail((string) ($payload['library_key'] ?? ''), $known, $percent);
        } catch (InvalidFlow $e) {
            throw $e->toValidationException();
        }
        if ($about === null) {
            return new FixSheet(title: $point->title, blocked: ['text' => __('brief.fix.flow.soon'), 'action' => ['label' => __('brief.fix.flow.open'), 'to' => $point->fix['to']]]);
        }
        $can = $request->can(...$about['abilities']);
        $discount = $about['discount'];
        $chosen = ($discount['editable'] ?? false) ? $percent : null;
        // En una recomendación, lo mismo que dice su punto; en una estrategia, lo que podría traer al mes.
        $currency = (string) ($workspace->currency ?: 'COP');
        $money = match (true) {
            $point->money === null || $point->money <= 0 => null,
            isset($payload['insight']) => Money::estimate($point->money, $currency),
            default => Money::format($point->money, $currency),
        };

        return new FixSheet(
            title: __('brief.fix.flow.title', ['name' => $about['name']]),
            summary: $about['promise'] !== '' ? $about['promise'] : null,
            figures: $money !== null ? [['key' => 'stake', 'label' => __('brief.fix.flow.stake'), 'value' => $money, 'hint' => $point->why]] : [],
            preview: $about['preview'],
            steps: $about['steps'],
            discount: $discount !== null ? $discount + ['chosen' => $chosen] : null,
            notes: self::notes($workspace, $about, $known),
            blocked: self::blocked($about, $request),
            approve: $can ? ['label' => __('brief.actions.flow')] : null,
            edit: ['label' => __('brief.fix.edit'), 'to' => $about['to']],
            request: $can ? null : ['label' => __('brief.fix.request')],
            watch: ['status' => $about['status'], 'discount' => $chosen ?? ($discount['percent'] ?? null)],
            data: ['about' => $about, 'discount' => $chosen],
        );
    }

    public function act(string $mode, Workspace $workspace, BriefPoint $point, FixRequest $request, FixSheet $sheet): FixResult
    {
        $about = $sheet->data['about'];
        $request->authorize(...$about['abilities']);
        $options = $sheet->data['discount'] !== null ? ['discount' => (int) $sheet->data['discount']] : [];
        $payload = $point->fix['payload'] ?? [];
        $strategy = self::strategy($payload);
        try {
            [$flows, $waiting] = $strategy !== null
                ? $this->turnOnStrategy($workspace, $strategy, $options, $request->user->id)
                : self::turnOnFlow((string) $payload['library_key'], $request->context->strategies, $options, $request->user->id);
        } catch (InvalidFlow $e) {
            throw $e->toValidationException();
        } catch (PlanRequired|StrategyNotReady $e) {
            $why = $e instanceof StrategyNotReady ? implode(' ', array_unique(array_merge(...array_values($e->issues)))) : '';

            throw ValidationException::withMessages(['mode' => trim($e->getMessage().' '.($why === $e->getMessage() ? '' : $why))]);
        }
        $insight = is_string($payload['insight'] ?? null) ? Insight::findByPublicId($payload['insight']) : null;
        if ($insight !== null) {
            $this->insights->complete($insight, $strategy !== null ? 'strategy_activated' : ($waiting ? 'flow_waiting' : 'flow_activated'), array_filter(['strategy' => $strategy !== null ? [$strategy] : [], 'flows' => $flows]));
        }

        return new FixResult(
            FixResult::DONE, __('brief.fix.flow.'.($waiting ? 'waiting' : 'done'), ['name' => $about['name']]), $about['to'], __('brief.fix.flow.see'),
            undo: true, refs: array_filter(['strategy' => $strategy, 'library_key' => $strategy === null ? (string) $payload['library_key'] : null, 'insight' => $insight?->id]),
            hideDays: $insight === null ? 30 : 0,
        );
    }

    public function undo(Workspace $workspace, HomeBriefFix $done, FixRequest $request): string
    {
        $refs = (array) ($done->result['refs'] ?? []);
        $strategy = is_string($refs['strategy'] ?? null) ? StrategyRegistry::find($refs['strategy']) : null;
        $request->authorize('manageMarketing', ...($strategy === null ? [] : $strategy->abilities));
        if ($strategy !== null) {
            $this->pause->handle($workspace, $strategy->key, $request->user->id);
        } else {
            (new FlowBlock((string) ($refs['library_key'] ?? '')))->pause($request->context->strategies->fresh(), $request->user->id);
        }
        $insight = is_string($refs['insight'] ?? null) ? Insight::query()->find($refs['insight']) : null;
        if ($insight !== null) {
            $this->reopen->handle($workspace, $insight);
        }

        return __('brief.fix.flow.undone');
    }

    /**
     * La estrategia que se prende: la que dice el punto o la de esa automatización, si es la principal (una de apoyo se prende sola, sin
     * crear lo demás de la estrategia).
     *
     * @param  array<string, mixed>  $payload
     */
    private static function strategy(array $payload): ?string
    {
        $definition = is_string($payload['strategy'] ?? null) ? StrategyRegistry::find($payload['strategy']) : null;
        $library = $payload['library_key'] ?? null;
        $primary = $definition?->primary();

        return $definition === null || (is_string($library) && ! ($primary instanceof FlowBlock && $primary->libraryKey === $library)) ? null : $definition->key;
    }

    /** @return array{name: string, promise: string, status: string, steps: list<string>, preview: array<string, mixed>|null, discount: array<string, mixed>|null, requirements: list<array<string, mixed>>, block: FlowBlock|null, to: string, abilities: list<string>}|null */
    private function strategyDetail(Workspace $workspace, string $key, StrategyContext $known, ?int $percent): ?array
    {
        $detail = $this->catalog->detail($workspace, $key, $known, $percent);
        if ($detail === null || $detail['status'] === 'coming_soon') {
            return null;
        }
        $primary = StrategyRegistry::find($key)?->primary();

        return ['name' => (string) $detail['name'], 'promise' => (string) $detail['promise'], 'status' => (string) $detail['status'], 'steps' => $detail['steps'], 'preview' => $detail['preview'],
            'discount' => $detail['discount'], 'requirements' => $detail['requirements'], 'block' => $primary instanceof FlowBlock ? $primary : null, 'to' => 'estrategias/'.$key, 'abilities' => $detail['abilities']];
    }

    /** @return array{name: string, promise: string, status: string, steps: list<string>, preview: array<string, mixed>|null, discount: array<string, mixed>|null, requirements: list<array<string, mixed>>, block: FlowBlock|null, to: string, abilities: list<string>}|null */
    private static function flowDetail(string $key, StrategyContext $known, ?int $percent): ?array
    {
        $block = new FlowBlock($key);
        if (! $block->available()) {
            return null;
        }
        $state = $block->state($known);
        $requirements = $block->requirements($known);
        $blocking = array_filter($requirements, fn (Requirement $r) => $r->blocks()) !== [];
        $discount = $block->discount($known);

        return [
            'name' => $block->libraryName(), 'promise' => (string) (FlowLibrary::find($key)['description'] ?? ''),
            'status' => match ($state->status) {
                BlockState::ON => 'active',
                BlockState::OFF => $blocking ? 'needs_setup' : 'available',
                default => $state->status,
            },
            'steps' => [], 'preview' => $percent !== null && ($discount['editable'] ?? false) ? $block->previewWith($known, $percent) : $block->preview($known), 'discount' => $discount,
            'requirements' => array_map(fn (Requirement $r) => $r->toArray(), $requirements), 'block' => $block,
            'to' => $state->refs['flows'] !== [] && $state->to !== null ? $state->to : 'flujos?tab=biblioteca&biblioteca='.$key, 'abilities' => ['manageMarketing'],
        ];
    }

    /**
     * @param  array<string, mixed>  $about
     * @return list<string>
     */
    private static function notes(Workspace $workspace, array $about, StrategyContext $known): array
    {
        $block = $about['block'];
        // Con el número oficial, prenderla le manda a Meta los mensajes que faltan: se dice antes.
        $texts = $about['status'] === 'available' && $block !== null && $block->useWhatsapp($known) && ! WhatsAppApproval::textOnly((string) $workspace->id) ? count($block->missingTemplates($known)) : 0;

        return array_values(array_filter([
            $about['status'] === 'paused' ? __('brief.fix.flow.paused') : null,
            $texts > 0 ? trans_choice('brief.fix.flow.meta', $texts, ['count' => $texts]) : null,
            ...array_map(fn (array $r) => ! $r['met'] && ! $r['required'] ? $r['hint'] : null, $about['requirements']),
        ], fn (mixed $note) => is_string($note) && $note !== ''));
    }

    /**
     * @param  array<string, mixed>  $about
     * @return array{text: string, action?: array{label: string, to: string}|null}|null
     */
    private static function blocked(array $about, FixRequest $request): ?array
    {
        if (in_array($about['status'], StrategyCatalog::ON, true)) {
            $trouble = $about['status'] === 'attention';

            return ['text' => __('brief.fix.flow.'.($trouble ? 'attention' : 'on')), 'action' => ['label' => __($trouble ? 'brief.fix.see' : 'brief.fix.flow.see'), 'to' => $about['to']]];
        }
        if ($about['status'] === 'not_in_plan') {
            return ['text' => __('strategies.errors.plan_required'), 'action' => $request->can('manageBilling') ? ['label' => __('brief.fix.flow.plans'), 'to' => 'facturacion'] : null];
        }
        $missing = array_values(array_filter($about['requirements'], fn (array $r) => $r['required'] && ! $r['met']))[0] ?? null;
        if ($missing === null || $about['status'] === 'paused') {
            return null;
        }

        return ['text' => (string) ($missing['hint'] ?? $missing['label']), 'action' => ['label' => (string) ($missing['action'] ?? __('brief.fix.flow.open')), 'to' => (string) ($missing['to'] ?? $about['to'])]];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: list<string>, 1: bool} las automatizaciones que quedaron y si esperan a Meta
     */
    private function turnOnStrategy(Workspace $workspace, string $key, array $options, string $userId): array
    {
        $detail = $this->activate->handle($workspace, $key, $options, $userId)['detail'];
        $refs = (array) (WorkspaceStrategy::query()->where('strategy_key', $key)->first()->refs ?? []);

        return [array_values(array_map(strval(...), (array) ($refs['flows'] ?? []))), ($detail['status'] ?? null) === 'waiting'];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: list<string>, 1: bool}
     */
    private static function turnOnFlow(string $key, StrategyContext $known, array $options, string $userId): array
    {
        $flows = (new FlowBlock($key))->activate($known, $options, $userId)['flows'];

        return [$flows, Flow::query()->whereIn('id', $flows)->whereNotNull('waiting_since')->where('status', Flow::DRAFT)->exists()];
    }
}
