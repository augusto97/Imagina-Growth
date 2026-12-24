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
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Onboarding\Support\Verticals;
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
 * - `GET onboarding/kits?vertical=&business_type=`: los oficios, cuáles son de su tipo de negocio (`fits`), el que más se parece
 *   (`suggested`) y el que ya aplicó, con los datos que le faltan (`missing`). Los dos parámetros son lo que se acaba de elegir en la primera vez, todavía sin guardar.
 * - `GET onboarding/kits/{kit}`: lo que trae frente a lo que ya tiene, y los datos por completar. No cambia nada.
 * - `POST onboarding/kits/{kit}/apply {parts?, answers?, shown?}`: agrega lo que falta, todo en borrador o apagado.
 * - `POST onboarding/kits/{kit}/undo`: quita lo que agregó y nadie tocó.
 */
final class BusinessKitController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly KitPreview $preview) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate(['vertical' => ['sometimes', 'nullable', Rule::in(Verticals::keys())], 'business_type' => ['sometimes', 'nullable', Rule::in(WorkspaceOnboarding::BUSINESS_TYPES)]]);
        $ws = $this->current->get();
        $context = StrategyContext::for($ws);
        $vertical = (string) ($data['vertical'] ?? $context->vertical());
        $type = (string) ($data['business_type'] ?? $context->businessType());
        $kits = KitCatalog::all($ws->country);
        $fits = array_values(array_filter($kits, fn (Kit $kit): bool => KitCatalog::serves($kit, $vertical, $type)));
        $row = BusinessKit::lastApplied();
        $applied = KitPreview::applied($row);
        if ($row !== null && ($kit = KitCatalog::find($row->kit, $ws->country)) !== null) {
            $applied['missing'] = count(array_filter(KitAnswers::known($ws, $kit, $row), fn (array $known): bool => $known['value'] === ''));
        }

        return response()->json([
            'kits' => array_map(fn (Kit $kit): array => KitPreview::head($kit) + ['fits' => in_array($kit, $fits, true)], $kits),
            'suggested' => KitCatalog::suggest($ws, $fits),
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
