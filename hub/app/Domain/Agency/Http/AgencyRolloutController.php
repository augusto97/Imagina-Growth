<?php

declare(strict_types=1);

namespace App\Domain\Agency\Http;

use App\Domain\Agency\Http\Concerns\ResolvesAgency;
use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Rollout\RolloutDetail;
use App\Domain\Agency\Rollout\RolloutEngine;
use App\Domain\Agency\Rollout\RolloutJoin;
use App\Domain\Agency\Rollout\RolloutTable;
use App\Domain\Agency\Rollout\RolloutView;
use App\Domain\Agency\Rollout\TemplateShelf;
use App\Domain\Agency\Rollout\TemplateUnits;
use App\Domain\Agency\Rollout\TemplateVersions;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * «Llevar a mis clientes» (0.94.0, docs/diseno/para-la-agencia.md §2): la tabla antes de tocar nada, llevarla, publicarla y deshacerla. Solo para
 * quien es de la agencia y solo en los clientes de la cuenta de esa plantilla: lo de otra cuenta es 404. Sirve igual para una pieza y para un kit.
 */
final class AgencyRolloutController
{
    use ResolvesAgency;

    /** GET agency/templates/{template}/clients[?only=ws_…,ws_…] */
    public function table(Request $request, string $template, RolloutTable $table, RolloutView $view, TemplateVersions $versions): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $only = $this->only($request, $model);
        $data = $table->of($model, $only);

        return response()->json(['template' => self::head($model, $versions)] + $data + ($only === null ? ['rollouts' => $view->recent($model)] : []));
    }

    /** GET agency/templates/{template}/clients/{client}?unit= — lo que cambió él, lo que trae la nueva y cómo quedaría. */
    public function client(Request $request, string $template, string $client, RolloutDetail $detail): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $unit = (string) ($request->validate(['unit' => ['nullable', 'string', 'max:80']])['unit'] ?? TemplateUnits::MAIN);
        $data = $detail->of($model, $unit, $this->ownClient($user, $model, $client), $user);

        return $data === null ? abort(404) : response()->json($data);
    }

    /** GET agency/templates/{template}/improvement — ¿la pieza de donde salió tiene algo que la plantilla no? */
    public function improvement(Request $request, string $template, TemplateVersions $versions): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $found = $versions->improvement($model);

        return response()->json(['improvement' => $found === null ? null : ['client' => ['id' => $found['workspace']->publicId(), 'name' => $found['workspace']->name], 'rows' => $found['rows']]]);
    }

    /** POST agency/templates/{template}/versions {source_workspace?, id?} — «Guardar esta mejora». */
    public function improve(Request $request, string $template, TemplateShelf $shelf, TemplateVersions $versions): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $data = $request->validate(['source_workspace' => ['nullable', 'string', 'max:40'], 'id' => ['nullable', 'string', 'max:40']]);
        $from = isset($data['source_workspace']) ? $this->ownClient($user, $model, (string) $data['source_workspace']) : null;
        $shelf->improve($model, $user, $from, $data['id'] ?? null);

        return response()->json(['template' => self::head($model->refresh(), $versions)], 201);
    }

    /** POST agency/templates/{template}/rollouts {publish, clients: [{id, unit?, action}]} — llevarla. */
    public function store(Request $request, string $template, RolloutEngine $engine, RolloutView $view): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $data = $request->validate([
            'publish' => ['required', 'boolean'],
            'clients' => ['required', 'array', 'min:1', 'max:'.(RolloutEngine::MAX * 14)],
            'clients.*.id' => ['required', 'string', 'max:40'],
            'clients.*.unit' => ['nullable', 'string', 'max:80'],
            'clients.*.action' => ['required', Rule::in([Row::UPDATE, Row::MERGE, Row::REPLACE, Row::ADD])],
        ]);
        $clients = $this->ownClients($model, array_column($data['clients'], 'id'));
        $rollout = $engine->start($model, array_map(fn (array $c): array => ['workspace' => $clients[$c['id']], 'unit' => (string) ($c['unit'] ?? TemplateUnits::MAIN), 'action' => (string) $c['action']], array_values($data['clients'])), (bool) $data['publish'], $user);

        return response()->json(['rollout' => $view->one($rollout)], 202);
    }

    /** GET agency/rollouts/{rollout} */
    public function show(Request $request, string $rollout, RolloutEngine $engine, RolloutView $view): JsonResponse
    {
        $model = $this->rollout($this->agencyUser($request), $rollout);
        $engine->resume($model); // si el proceso murió y alguien está mirando, no espera al siguiente repaso

        return response()->json(['rollout' => $view->one($model)]);
    }

    /** POST agency/rollouts/{rollout}/publish {clients?: [ws_…]} — sin clientes, solo donde nadie cambió nada. */
    public function publish(Request $request, string $rollout, RolloutEngine $engine, RolloutView $view): JsonResponse
    {
        return $this->act($request, $rollout, $view, fn (AgencyRollout $model, ?array $clients, User $user): int => $engine->publish($model, $clients, $user));
    }

    /** POST agency/rollouts/{rollout}/retry {clients?: [ws_…]} */
    public function retry(Request $request, string $rollout, RolloutEngine $engine, RolloutView $view): JsonResponse
    {
        return $this->act($request, $rollout, $view, fn (AgencyRollout $model, ?array $clients, User $user): int => $engine->retry($model, $clients, $user));
    }

    /** POST agency/rollouts/{rollout}/undo {clients?: [ws_…], force?} */
    public function undo(Request $request, string $rollout, RolloutEngine $engine, RolloutView $view): JsonResponse
    {
        $force = (bool) ($request->validate(['force' => ['nullable', 'boolean']])['force'] ?? false);

        return $this->act($request, $rollout, $view, fn (AgencyRollout $model, ?array $clients, User $user): int => $engine->undo($model, $clients, $user, $force && $clients !== null));
    }

    /** POST agency/templates/{template}/join {clients: [{id, unit?, piece}]} — las copias de antes que son esta misma pieza. */
    public function join(Request $request, string $template, RolloutJoin $join): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $data = $request->validate(['clients' => ['required', 'array', 'min:1', 'max:400'], 'clients.*.id' => ['required', 'string', 'max:40'], 'clients.*.unit' => ['nullable', 'string', 'max:80'], 'clients.*.piece' => ['required', 'string', 'max:40']]);
        $clients = $this->ownClients($model, array_column($data['clients'], 'id'));

        return response()->json($join->handle($model, array_map(fn (array $c): array => ['workspace' => $clients[$c['id']], 'unit' => (string) ($c['unit'] ?? TemplateUnits::MAIN), 'piece' => (string) $c['piece']], array_values($data['clients'])), $user));
    }

    /** POST agency/templates/{template}/clients/{client}/detach — «Que siga por su lado». */
    public function detach(Request $request, string $template, string $client, RecordAuditLog $audit): JsonResponse
    {
        return $this->side($request, $template, $client, $audit, away: true);
    }

    /** POST agency/templates/{template}/clients/{client}/attach — unirlo de nuevo. */
    public function attach(Request $request, string $template, string $client, RecordAuditLog $audit): JsonResponse
    {
        return $this->side($request, $template, $client, $audit, away: false);
    }

    private function side(Request $request, string $template, string $client, RecordAuditLog $audit, bool $away): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->template($user, $template);
        $workspace = $this->ownClient($user, $model, $client);
        $unit = $request->validate(['unit' => ['nullable', 'string', 'max:80']])['unit'] ?? null;
        $found = AgencyInstall::query()->ofAccount($model->account_id)->where('template_id', $model->id)->where('workspace_id', $workspace->id)->when(is_string($unit), fn ($q) => $q->where('unit', $unit))->get();
        abort_if($found->isEmpty(), 404);
        foreach ($found as $install) {
            $install->forceFill(['detached_at' => $away ? ($install->detached_at ?? now()) : null])->save();
        }
        $audit->handle($away ? 'agency.install_detached' : 'agency.install_attached', $model, ['name' => $model->name], null, $model->account_id, $user->id);

        return response()->json(['ok' => true]);
    }

    /** GET agency/clients/{client}/pieces — lo que tiene de la agencia, en qué versión y si la cambió. */
    public function pieces(Request $request, string $client, RolloutView $view): JsonResponse
    {
        $workspace = $this->clientWorkspace($this->agencyUser($request), $client);

        return response()->json(['pieces' => $view->client($workspace, (string) $workspace->account_id)]);
    }

    /** GET agency/rollouts/outdated — a cuántos clientes les falta la última versión de cada plantilla. */
    public function outdated(Request $request, RolloutView $view): JsonResponse
    {
        return response()->json(['templates' => $view->outdated($this->agencyAccountIds($this->agencyUser($request)))]);
    }

    /** GET agency/pieces?workspace=&kind=&id= — de qué plantilla es esta pieza, a cuántos más les serviría y si tiene algo nuevo. */
    public function piece(Request $request, TemplateVersions $versions): JsonResponse
    {
        $user = $this->agencyUser($request);
        $data = $request->validate(['workspace' => ['required', 'string', 'max:40'], 'kind' => ['required', 'string', 'max:16'], 'id' => ['required', 'string', 'max:40']]);
        $workspace = $this->clientWorkspace($user, $data['workspace']);

        return response()->json(['templates' => $versions->having($workspace, $data['kind'], $data['id'])]);
    }

    /** @param  callable(AgencyRollout, list<string>|null, User): int  $do */
    private function act(Request $request, string $rollout, RolloutView $view, callable $do): JsonResponse
    {
        $user = $this->agencyUser($request);
        $model = $this->rollout($user, $rollout);
        $ids = $request->validate(['clients' => ['nullable', 'array', 'max:'.RolloutEngine::MAX], 'clients.*' => ['string', 'max:40']])['clients'] ?? null;
        $done = $do($model, $ids === null ? null : array_values(array_map(fn (string $id): string => $this->clientWorkspace($user, $id)->id, $ids)), $user);

        return response()->json(['queued' => $done, 'rollout' => $view->one($model)], 202);
    }

    private function template(User $user, string $publicId): AgencyTemplate
    {
        $model = AgencyTemplate::findByPublicId($publicId);

        return $model !== null && in_array($model->account_id, $this->agencyAccountIds($user), true) ? $model : abort(404);
    }

    private function rollout(User $user, string $publicId): AgencyRollout
    {
        $model = AgencyRollout::findByPublicId($publicId);

        return $model !== null && in_array($model->account_id, $this->agencyAccountIds($user), true) ? $model : abort(404);
    }

    /** Un cliente de la misma cuenta de la plantilla: quien es de dos agencias no cruza lo de una a la otra. */
    private function ownClient(User $user, AgencyTemplate $template, string $publicId): Workspace
    {
        $workspace = $this->clientWorkspace($user, $publicId);

        return (string) $workspace->account_id === $template->account_id ? $workspace : abort(404);
    }

    /**
     * Varios de una vez, en una consulta.
     *
     * @param  list<string>  $publicIds
     * @return array<string, Workspace> por su ID público
     */
    private function ownClients(AgencyTemplate $template, array $publicIds): array
    {
        $publicIds = array_values(array_unique($publicIds));
        $ids = array_values(array_filter(array_map(fn (string $id): ?string => str_starts_with($id, Workspace::ID_PREFIX.'_') ? substr($id, strlen(Workspace::ID_PREFIX) + 1) : null, $publicIds)));
        $found = Workspace::query()->where('account_id', $template->account_id)->whereKey($ids)->get()->keyBy(fn (Workspace $w): string => $w->publicId())->all();
        abort_if(count($found) !== count($publicIds), 404);

        return $found;
    }

    /** @return Collection<int, Workspace>|null */
    private function only(Request $request, AgencyTemplate $template): ?Collection
    {
        $only = $request->query('only');

        return is_string($only) && $only !== '' ? collect(array_values($this->ownClients($template, array_slice(explode(',', $only), 0, RolloutEngine::MAX)))) : null;
    }

    /** @return array<string, mixed> */
    private static function head(AgencyTemplate $template, TemplateVersions $versions): array
    {
        $version = $versions->current($template);

        return ['id' => $template->publicId(), 'name' => $template->name, 'kind' => $template->kind, 'version' => $template->version, 'saved_at' => $version->created_at?->toIso8601String(),
            'source' => $versions->source($template)?->only(['name']) === null ? null : ['id' => (string) $versions->source($template)?->publicId(), 'name' => (string) $versions->source($template)?->name]];
    }
}
