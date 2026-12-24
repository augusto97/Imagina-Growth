<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Http;

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Providers\ProviderRegistry;
use App\Domain\Sheets\Contracts\SheetsApi;
use App\Domain\Sheets\Data\SheetColumn;
use App\Domain\Sheets\Data\SheetFile;
use App\Domain\Sheets\Data\SheetTab;
use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;
use App\Domain\Sheets\Support\SheetsError;
use App\Domain\Sheets\Support\SheetsPicker;
use App\Support\Tenancy\CurrentWorkspace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Elegir una hoja y una pestaña (0.90.0, docs/diseno/conexiones-abiertas.md §2.1): si hay cuenta conectada, las hojas que ya se usan
 * aquí, las pestañas de una y sus primeras filas, para elegir columnas viéndolas. Solo quien administra el negocio (`ws.manageWorkspace`).
 *
 * Una falla de Google contesta 422 con su motivo (`reason`, `SheetsError::REASONS`) y qué hacer.
 */
final class SheetsController
{
    /** Filas de ejemplo y columnas que se muestran para elegir. */
    private const SAMPLE = 5;

    private const COLUMNS_MAX = 30;

    public function __construct(private readonly CurrentWorkspace $current, private readonly SheetsApi $sheets) {}

    /** GET sheets */
    public function index(Request $request, ProviderRegistry $providers): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $workspace = $this->current->get();
        $connection = SheetsConnection::of($workspace->id);
        $uses = SheetLink::query()->whereIn('status', ['on', 'broken'])->selectRaw("`use`, COUNT(*) AS n, SUM(status = 'broken') AS broken")->groupBy('use')->toBase()->get()->keyBy('use');
        $files = SheetLink::query()->orderByDesc('updated_at')->orderByDesc('id')->get(['file_id', 'file_name'])->unique('file_id')->take(50);

        return response()->json([
            'connected' => $this->sheets->connected($workspace->id),
            'status' => match (true) {
                $connection === null => 'none',
                $connection->isActive() && $connection->hasScope(SheetsConnection::SCOPE) => 'active',
                default => 'expired',
            },
            'configured' => $providers->for(ConnectionProvider::Google)->missing() === [],
            'picker' => SheetsPicker::offered($request),
            'account' => $connection?->account_name,
            // Lo que deja de funcionar al desconectar: las hojas que se están llenando y las acciones del agente que usan una.
            'uses' => ['exports' => (int) ($uses['export']->n ?? 0), 'broken' => (int) ($uses['export']->broken ?? 0), 'actions' => (int) ($uses['lookup']->n ?? 0) + (int) ($uses['append']->n ?? 0)],
            'files' => $files->map(fn (SheetLink $l): array => ['id' => $l->file_id, 'name' => $l->file_name])->values(),
        ]);
    }

    /** GET sheets/files/{file} */
    public function show(string $file): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->answer(fn (string $ws): array => ['file' => self::present($this->sheets->open($ws, $file))]);
    }

    /** GET sheets/files/{file}/tabs/{tab}: los títulos (la fila 1) y las primeras filas, como se ven. */
    public function tab(string $file, int $tab): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return $this->answer(function (string $ws) use ($file, $tab): array {
            $rows = $this->sheets->rows($ws, $file, $tab, self::SAMPLE + 1, self::COLUMNS_MAX);

            return ['titles' => $rows[0] ?? [], 'rows' => array_slice($rows, 1)];
        });
    }

    /** POST sheets/files {name, tab?, columns?: [{title, kind?}]}: una hoja nueva con sus títulos. */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'tab' => ['sometimes', 'nullable', 'string', 'max:90'],
            'columns' => ['sometimes', 'array', 'max:'.self::COLUMNS_MAX],
            'columns.*.title' => ['required', 'string', 'max:100'],
            'columns.*.kind' => ['sometimes', Rule::in(SheetColumn::KINDS)],
        ]);
        $columns = array_map(fn (array $c): SheetColumn => new SheetColumn(trim((string) $c['title']), (string) ($c['kind'] ?? 'text')), array_values((array) ($data['columns'] ?? [])));

        return $this->answer(fn (string $ws): array => ['file' => self::present($this->sheets->create($ws, (string) $data['name'], (string) ($data['tab'] ?? __('Hoja 1')), $columns))], 201);
    }

    /** @param Closure(string): array<string, mixed> $do */
    private function answer(Closure $do, int $status = 200): JsonResponse
    {
        try {
            return response()->json($do($this->current->get()->id), $status);
        } catch (SheetsError $e) {
            return response()->json(['message' => $e->forPerson(), 'code' => 'sheets_'.$e->reason, 'reason' => $e->reason], 422);
        }
    }

    /** @return array{id: string, name: string, url: string, tabs: list<array{id: int, name: string}>} */
    private static function present(SheetFile $file): array
    {
        return ['id' => $file->id, 'name' => $file->name, 'url' => $file->url, 'tabs' => array_map(fn (SheetTab $t): array => ['id' => $t->id, 'name' => $t->name], $file->tabs)];
    }
}
