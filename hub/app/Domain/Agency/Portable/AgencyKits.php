<?php

declare(strict_types=1);

namespace App\Domain\Agency\Portable;

use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Onboarding\Models\WorkspaceOnboarding;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Validation\ValidationException;

/**
 * «Cliente nuevo con un kit» (0.31.0, revisión de módulos A3, M22): un kit es el agente y unas estrategias de un cliente,
 * para un tipo de negocio, guardado en la biblioteca de la agencia como `agency_templates` de `kind = kit` (fuera de las
 * plantillas maestras: `AgencyTemplateController` no los lista ni los abre). Al aplicarlo, el agente llega al borrador
 * del cliente sin prenderse ({@see PortableAgent}) y cada estrategia con sus piezas en borrador ({@see PortableStrategy});
 * lo que no entra queda como advertencia, no detiene lo demás.
 *
 * Payload: {format, business, agent: paquete portable|null, strategies: [paquete de estrategia], warnings}.
 */
final class AgencyKits
{
    public const FORMAT = 'igr.kit/1';

    public const KIND = 'kit';

    public const BUSINESS = ['store', 'services', 'both'];

    public const MAX_STRATEGIES = 12;

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly PortableExporter $exporter,
        private readonly PortableImporter $importer,
        private readonly PortableStrategy $strategies,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * El kit armado con lo de un cliente.
     *
     * @param  list<string>  $strategyKeys
     * @return array{format: string, business: string, agent: array<string, mixed>|null, strategies: list<array<string, mixed>>, warnings: list<string>}
     */
    public function build(Workspace $source, bool $agent, array $strategyKeys, string $business): array
    {
        $keys = array_values(array_unique($strategyKeys));
        if (! $agent && $keys === []) {
            throw ValidationException::withMessages(['strategies' => __('Elige el agente o al menos una estrategia para el kit.')]);
        }
        if (count($keys) > self::MAX_STRATEGIES) {
            throw ValidationException::withMessages(['strategies' => __('Un kit lleva hasta :max estrategias.', ['max' => self::MAX_STRATEGIES])]);
        }
        $warnings = [];
        $agentBundle = null;
        if ($agent) {
            $agentBundle = $this->exporter->export($source, 'agent', 'agent');
            $warnings = [...$warnings, ...$agentBundle['warnings']];
        }
        $packages = [];
        foreach ($keys as $key) {
            $package = $this->strategies->export($source, $key);
            $packages[] = $package;
            $warnings = [...$warnings, ...$package['warnings']];
        }

        return ['format' => self::FORMAT, 'business' => in_array($business, self::BUSINESS, true) ? $business : 'both', 'agent' => $agentBundle,
            'strategies' => $packages, 'warnings' => array_values(array_unique($warnings))];
    }

    /**
     * El kit en un cliente. Si el cliente no dijo aún a qué se dedica, el kit de tienda o de servicios se lo deja dicho.
     *
     * @return array{name: string, items: list<array{kind: string, name: string}>, pieces: list<array{kind: string, id: string}>, warnings: list<string>}
     */
    public function apply(Workspace $target, AgencyTemplate $kit, User $user): array
    {
        $payload = (array) $kit->payload;
        if ($kit->kind !== self::KIND || ($payload['format'] ?? null) !== self::FORMAT) {
            throw ValidationException::withMessages(['kit_id' => __('El kit no tiene un formato válido.')]);
        }
        $this->declareBusiness($target, (string) ($payload['business'] ?? 'both'), $user);
        $items = $pieces = [];
        $warnings = [];
        if (is_array($payload['agent'] ?? null)) {
            try {
                $result = $this->importer->import($target, $payload['agent'], $user);
                $items[] = ['kind' => 'agent', 'name' => $result['name']];
                $pieces[] = ['kind' => 'agent', 'id' => $result['id']];
                $warnings = [...$warnings, ...$result['warnings']];
            } catch (ValidationException $e) {
                $warnings[] = __('El agente no se copió: :reason', ['reason' => (string) collect($e->errors())->flatten()->first()]);
            }
        }
        foreach ((array) ($payload['strategies'] ?? []) as $package) {
            $package = (array) $package;
            try {
                $result = $this->strategies->import($target, $package, $user);
                $items[] = ['kind' => 'strategy', 'name' => $result['name']];
                $pieces = [...$pieces, ...array_map(fn (array $i): array => ['kind' => $i['kind'], 'id' => $i['id']], $result['items'])];
                $warnings = [...$warnings, ...$result['warnings']];
            } catch (ValidationException $e) {
                $warnings[] = __('«:name» no se copió: :reason', ['name' => (string) ($package['name'] ?? ''), 'reason' => (string) collect($e->errors())->flatten()->first()]);
            }
        }
        // El nombre del kit lo puso la agencia y puede nombrar a otro cliente: en el registro de este queda qué recibió (0.94.0).
        $this->audit->handle('agency.kit_applied', null, ['items' => count($items)], $target->id, (string) $target->account_id, $user->id);

        return ['name' => $kit->name, 'items' => $items, 'pieces' => $pieces, 'warnings' => array_values(array_unique($warnings))];
    }

    /** @return array<string, mixed> */
    public static function present(AgencyTemplate $kit, ?string $sourceName): array
    {
        $payload = (array) $kit->payload;

        return [
            'id' => $kit->publicId(),
            'account_id' => 'acc_'.$kit->account_id,
            'name' => $kit->name,
            'description' => $kit->description,
            'business' => in_array($payload['business'] ?? null, self::BUSINESS, true) ? $payload['business'] : 'both',
            'agent' => is_array($payload['agent'] ?? null),
            'strategies' => array_values(array_map(fn ($s) => (string) ((array) $s)['name'], array_filter((array) ($payload['strategies'] ?? []), fn ($s) => is_array($s) && isset($s['name'])))),
            'warnings' => array_values(array_filter((array) ($payload['warnings'] ?? []), 'is_string')),
            'source_workspace' => $sourceName,
            'version' => $kit->version,
            'created_at' => $kit->created_at?->toIso8601String(),
        ];
    }

    private function declareBusiness(Workspace $target, string $business, User $user): void
    {
        if (! in_array($business, ['store', 'services'], true)) {
            return;
        }
        $this->current->run($target, function () use ($target, $business, $user): void {
            $row = WorkspaceOnboarding::query()->firstOrNew(['workspace_id' => $target->id]);
            if ($row->business_type === null) {
                $row->business_type = $business;
                $row->updated_by = $user->id;
                $row->save();
            }
        });
    }
}
