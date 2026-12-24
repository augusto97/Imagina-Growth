<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Portable\AgencyKits;
use App\Domain\Agency\Portable\PortableStrategy;
use App\Domain\Agency\Rollout\RolloutView;
use App\Domain\Agency\Rollout\TemplateShelf;
use App\Domain\Agency\Support\AgencyAccess;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * «Copiar esta estrategia a…» y los kits de la agencia (0.31.0, revisión de módulos A3, M22). Como las plantillas
 * maestras: solo quien ve la agencia y solo entre clientes de la misma cuenta de agencia; todo llega en borrador.
 */
final class AgencyStrategyController
{
    use ResolvesAgency;

    /** GET agency/clients/{client}/strategies — las estrategias prendidas que se pueden copiar. */
    public function strategies(Request $request, string $client, PortableStrategy $strategies): JsonResponse
    {
        $user = $this->agencyUser($request);

        return response()->json(['strategies' => $strategies->copyable($this->clientWorkspace($user, $client))]);
    }

    /** POST agency/strategies/copy {source_workspace, strategy, workspaces: [ws_…]} */
    public function copy(Request $request, PortableStrategy $strategies, TemplateShelf $shelf, RecordAuditLog $audit): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate([
            'source_workspace' => ['required', 'string', 'max:40'],
            'strategy' => ['required', 'string', 'max:60'],
            'workspaces' => ['required', 'array', 'min:1', 'max:50'],
            'workspaces.*' => ['string', 'max:40'],
        ]);
        $source = $this->clientWorkspace($user, $data['source_workspace']);
        $targets = array_map(fn (string $id) => $this->clientWorkspace($user, $id), array_values(array_unique($data['workspaces'])));
        foreach ($targets as $target) {
            if ($target->account_id !== $source->account_id) {
                throw ValidationException::withMessages(['workspaces' => __('Solo se copia entre clientes de la misma agencia.')]);
            }
            if ($target->id === $source->id) {
                throw ValidationException::withMessages(['workspaces' => __('Elige otros clientes: este es el de origen.')]);
            }
        }
        $package = $strategies->export($source, $data['strategy']);
        // Cada pieza queda en la biblioteca: así, si después la mejoras, se la puedes llevar a estos mismos clientes (0.94.0).
        $kept = $shelf->keepStrategy($source, $data['strategy'], $user);
        $results = [];
        foreach ($targets as $target) {
            try {
                $result = $strategies->import($target, $package, $user);
                $shelf->strategyGiven($kept, $target, $result['items']);
                $results[] = ['workspace_id' => $target->publicId(), 'workspace' => $target->name, 'ok' => true] + $result;
            } catch (ValidationException $e) {
                $results[] = ['workspace_id' => $target->publicId(), 'workspace' => $target->name, 'ok' => false, 'error' => collect($e->errors())->flatten()->first()];
            }
        }
        $copied = array_values(array_map(fn (array $r) => $r['workspace_id'], array_filter($results, fn (array $r) => $r['ok'])));
        $audit->handle('agency.strategy_copied', null, ['strategy' => $package['key'], 'to' => $copied], $source->id, (string) $source->account_id, $user->id);

        return response()->json(['results' => $results]);
    }

    /** GET agency/kits */
    public function kits(Request $request, RolloutView $view): JsonResponse
    {
        $user = $this->agencyUser($request);
        $accounts = $this->agencyAccountIds($user);
        $kits = AgencyTemplate::query()->whereIn('account_id', $accounts)->where('kind', AgencyKits::KIND)
            ->orderBy('name')->limit(200)->get();
        $names = Workspace::query()->whereIn('id', $kits->pluck('source_workspace_id')->filter()->unique())->pluck('name', 'id');

        $standing = $kits->isEmpty() ? [] : $view->standing($accounts);

        return response()->json(['kits' => $kits->map(fn (AgencyTemplate $k) => AgencyKits::present($k, $names->get((string) $k->source_workspace_id)) + ($standing[$k->id] ?? ['clients' => 0, 'behind' => 0]))->values()]);
    }

    /** POST agency/kits {source_workspace, name, description?, business, agent, strategies: [clave]} — «Guardar como kit». */
    public function storeKit(Request $request, AgencyKits $kits, TemplateShelf $shelf, RecordAuditLog $audit): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate([
            'source_workspace' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'description' => ['nullable', 'string', 'max:1000'],
            'business' => ['required', Rule::in(AgencyKits::BUSINESS)],
            'agent' => ['required', 'boolean'],
            'strategies' => ['present', 'array', 'max:'.AgencyKits::MAX_STRATEGIES],
            'strategies.*' => ['string', 'max:60'],
        ]);
        $source = $this->clientWorkspace($user, $data['source_workspace']);
        $payload = $kits->build($source, (bool) $data['agent'], array_values(array_map('strval', $data['strategies'])), (string) $data['business']);
        $kit = AgencyTemplate::query()->create([
            'account_id' => $source->account_id,
            'kind' => AgencyKits::KIND,
            'name' => mb_substr(trim((string) $data['name']), 0, 160),
            'description' => $data['description'] ?? null,
            'payload' => $payload,
            'source_workspace_id' => $source->id,
            'created_by' => $user->id,
        ]);
        $shelf->kit($kit, $source);
        $audit->handle('agency.kit_saved', $kit, ['name' => $kit->name, 'agent' => $payload['agent'] !== null, 'strategies' => count($payload['strategies'])],
            $source->id, (string) $source->account_id, $user->id);

        return response()->json(['kit' => AgencyKits::present($kit, $source->name)], 201);
    }

    /** DELETE agency/kits/{kit} — el dueño de la agencia o quien lo creó. */
    public function destroyKit(Request $request, string $kit, RecordAuditLog $audit): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = self::findKit($kit, $this->agencyAccountIds($user));
        if ($model->created_by !== $user->id && ! AgencyAccess::isOwner($user, $model->account_id)) {
            abort(403, __('Solo el dueño de la agencia o quien creó el kit puede borrarlo.'));
        }
        $audit->handle('agency.kit_deleted', $model, ['name' => $model->name], null, $model->account_id, $user->id);
        $model->delete();

        return response()->json(['ok' => true]);
    }

    /** @param  list<string>  $accountIds */
    public static function findKit(string $publicId, array $accountIds): AgencyTemplate
    {
        $model = AgencyTemplate::findByPublicId($publicId);
        if ($model === null || $model->kind !== AgencyKits::KIND || ! in_array($model->account_id, $accountIds, true)) {
            abort(404);
        }

        return $model;
    }
}
