<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\DecideSuggestion;
use App\Domain\Flows\Suggestions\SuggestionView;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** La mejora de la semana de las automatizaciones (0.89.0, docs/diseno/se-mantiene-solo.md §4). Dentro de /api/w/{workspace}; solo quien puede aplicarla la ve. */
final class FlowSuggestionController
{
    use FindsFlow;

    public function __construct(private readonly CurrentWorkspace $current, private readonly SuggestionView $view) {}

    /** GET flows/suggestion: la de la semana y cómo van las demás. */
    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');

        return response()->json($this->view->overview());
    }

    /** GET flows/suggestions/{suggestion}: el antes y después. */
    public function show(string $suggestion): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->suggestion($suggestion);

        return response()->json($this->view->detail($this->current->get(), $model, $model->flow() ?? abort(404)));
    }

    /**
     * POST flows/suggestions/{suggestion}/{decision}: `apply`, `draft` (ver y ajustar), `dismiss` (no, gracias), `revert`, `keep` (dejar el asunto
     * nuevo) o `close`. Devuelve en qué quedó y la lista al día.
     */
    public function decide(Request $request, string $suggestion, string $decision, DecideSuggestion $decide): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $model = $this->suggestion($suggestion);
        $workspace = $this->current->get();
        $userId = (string) $request->user()?->getAuthIdentifier();
        $model = $this->run(fn (): FlowSuggestion => match ($decision) {
            'apply' => $decide->apply($workspace, $model, $userId),
            'draft' => $decide->draft($workspace, $model, $userId),
            'dismiss' => $decide->dismiss($model, $userId),
            'revert' => $decide->revert($model, $userId),
            'keep' => $decide->keep($model, $userId),
            default => $decide->close($model),
        });

        return response()->json(['status' => $model->status] + $this->view->overview());
    }

    private function suggestion(string $publicId): FlowSuggestion
    {
        return FlowSuggestion::findByPublicId($publicId) ?? abort(404);
    }
}
