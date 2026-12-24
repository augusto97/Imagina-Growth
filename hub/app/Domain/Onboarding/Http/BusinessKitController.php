<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Http;

use App\Domain\Onboarding\Kits\ApplyKit;
use App\Domain\Onboarding\Kits\Kit;
use App\Domain\Onboarding\Kits\KitAnswers;
use App\Domain\Onboarding\Kits\KitCatalog;
use App\Domain\Onboarding\Kits\KitParts;
use App\Domain\Onboarding\Kits\KitPreview;
use App\Domain\Onboarding\Kits\UndoKit;
use App\Domain\Onboarding\Models\BusinessKit;
use App\Domain\Strategies\Support\StrategyContext;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Negocio listo por oficio» (0.89.0, docs/diseno/se-mantiene-solo.md §5). Para quien administra el negocio (`manageWorkspace`).
 *
 * - `GET onboarding/kits`: los oficios, cuáles son de su tipo de negocio (`fits`), cuánto se le parecen (`score`), con qué
 *   palabras se buscan (`words` y `type`, su tipo de negocio) y el que ya aplicó, con los datos que le faltan (`missing`). En la primera vez el tipo se elige en la misma pantalla y filtra el panel.
 * - `GET onboarding/kits/{kit}`: lo que trae frente a lo que ya tiene, y los datos por completar. No cambia nada.
 * - `POST onboarding/kits/{kit}/apply {parts?, answers?, shown?}`: agrega lo que falta, todo en borrador o apagado.
 * - `POST onboarding/kits/{kit}/undo`: quita lo que agregó y nadie tocó.
 */
final class BusinessKitController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly KitPreview $preview) {}

    public function index(): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $ws = $this->current->get();
        $context = StrategyContext::for($ws);
        $kits = KitCatalog::all($ws->country);
        $scores = KitCatalog::scores($ws, $kits);
        $row = BusinessKit::lastApplied();
        $applied = KitPreview::applied($row);
        if ($row !== null && ($kit = KitCatalog::find($row->kit, $ws->country)) !== null) {
            $applied['missing'] = count(array_filter(KitAnswers::known($ws, $kit, $row), fn (array $known): bool => $known['value'] === ''));
        }

        return response()->json([
            'kits' => array_map(fn (Kit $kit): array => KitPreview::head($kit) + [
                'fits' => KitCatalog::serves($kit, $context->vertical(), $context->businessType()),
                'score' => $scores[$kit->key],
                'words' => [...$kit->match, ...$kit->search],
                'type' => (string) __("onboarding.verticals.{$kit->vertical}.name"),
            ], $kits),
            'applied' => $applied,
        ]);
    }

    public function show(Request $request, string $kit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json($this->preview->for($this->current->get(), $this->kit($kit), $this->userId($request)));
    }

    public function apply(Request $request, string $kit, ApplyKit $apply): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $kit = $this->kit($kit);
        $keys = array_column($kit->blanks, 'key');
        $data = $request->validate([
            'parts' => ['sometimes', 'nullable', 'array'],
            'parts.*' => ['string', Rule::in(KitParts::KEYS)],
            'answers' => ['sometimes', 'array:'.implode(',', $keys)],
            'answers.*' => ['nullable', 'string', 'max:2000'],
            'shown' => ['sometimes', 'array:'.implode(',', $keys)],
            'shown.*' => ['nullable', 'string', 'max:2000'],
        ]);
        $ws = $this->current->get();
        $result = $apply->handle($ws, $kit, isset($data['parts']) ? array_values($data['parts']) : null, array_map(strval(...), $data['answers'] ?? []), array_map(strval(...), $data['shown'] ?? []), $this->userId($request));

        return response()->json($result + ['preview' => $this->preview->for($ws, $kit, $this->userId($request))]);
    }

    public function undo(Request $request, string $kit, UndoKit $undo): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $kit = $this->kit($kit);
        $ws = $this->current->get();
        $result = $undo->handle($ws, $kit, $this->userId($request));

        return response()->json($result + ['preview' => $this->preview->for($ws, $kit, $this->userId($request))]);
    }

    private function kit(string $key): Kit
    {
        return KitCatalog::find($key, $this->current->get()->country) ?? abort(404, __('kits.errors.unknown'));
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : null;
    }
}
