<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Portable\AgencyKits;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Portable\PortableStrategy;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Las plantillas de la agencia y quién las tiene (0.94.0, docs/diseno/para-la-agencia.md §2): al guardar una pieza, al aplicarla, al copiarla de un
 * cliente a otro o al armar un kit queda dicho de dónde salió cada copia. Sin eso no se sabría a quién le falta una mejora.
 */
final class TemplateShelf
{
    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly PortableExporter $exporter,
        private readonly PortableStrategy $strategies,
        private readonly TemplateVersions $versions,
        private readonly Installs $installs,
        private readonly RecordAuditLog $audit,
    ) {}

    /** Guarda una pieza de un cliente en la biblioteca, con su primera versión, y anota que ese cliente la tiene. */
    public function save(Workspace $source, string $kind, string $pieceId, User $user, ?string $name = null, ?string $description = null): AgencyTemplate
    {
        $bundle = $this->exporter->export($source, $kind, $pieceId);
        $name = trim((string) $name) !== '' ? trim((string) $name) : $bundle['name'];

        return DB::transaction(function () use ($source, $kind, $pieceId, $user, $bundle, $name, $description): AgencyTemplate {
            $template = AgencyTemplate::query()->create(['account_id' => $source->account_id, 'kind' => $kind, 'name' => mb_substr($name, 0, 160), 'description' => $description ?? $bundle['description'],
                'payload' => $bundle, 'source_workspace_id' => $source->id, 'source_piece_id' => $pieceId, 'created_by' => $user->id]);
            $this->installs->record($this->versions->current($template), $source, TemplateUnits::MAIN, $kind, $pieceId, source: true);
            $this->audit->handle('agency.template_saved', $template, ['kind' => $template->kind, 'name' => $template->name], $source->id, (string) $source->account_id, $user->id);

            return $template;
        });
    }

    /**
     * La plantilla de una pieza que se copia directo a otro cliente: la que ya había, con lo de hoy, o una nueva. Así también a esas copias se les
     * puede llevar después una mejora.
     *
     * @return array{template: AgencyTemplate, created: bool}
     */
    public function keep(Workspace $source, string $kind, string $pieceId, User $user): array
    {
        $template = AgencyTemplate::query()->where('account_id', $source->account_id)->where('kind', $kind)->where('source_workspace_id', $source->id)->where('source_piece_id', $pieceId)->orderByDesc('updated_at')->first();
        if ($template === null) {
            return ['template' => $this->save($source, $kind, $pieceId, $user), 'created' => true];
        }
        $this->improve($template, $user, quiet: true);

        return ['template' => $template, 'created' => false];
    }

    /** Este cliente recibió la plantilla y quedó en esta pieza. */
    public function given(AgencyTemplate $template, Workspace $target, string $pieceId): void
    {
        $this->installs->record($this->versions->current($template), $target, TemplateUnits::MAIN, $template->kind, $pieceId);
    }

    /**
     * Las plantillas de las piezas de una estrategia que se copia.
     *
     * @return list<AgencyTemplate>
     */
    public function keepStrategy(Workspace $source, string $key, User $user): array
    {
        $pieces = array_column($this->strategies->copyable($source), 'pieces', 'key')[$key] ?? [];

        return array_map(fn (array $piece): AgencyTemplate => $this->keep($source, $piece['kind'], $piece['id'], $user)['template'], $pieces);
    }

    /**
     * @param  list<AgencyTemplate>  $templates
     * @param  list<array{kind: string, id: string, name: string}>  $pieces  las que quedaron en su cuenta
     */
    public function strategyGiven(array $templates, Workspace $target, array $pieces): void
    {
        $left = [];
        foreach ($templates as $template) {
            $left[$template->id] = (array) $template->payload;
        }
        foreach ($pieces as $piece) {
            $id = $this->unitOf($left, $target, $piece['kind'], $piece['id']);
            $template = array_find($templates, fn (AgencyTemplate $t): bool => $t->id === $id);
            if ($template !== null) {
                $this->given($template, $target, $piece['id']);
                unset($left[$template->id]);
            }
        }
    }

    /** Un kit recién guardado: el cliente de donde salió ya tiene todas sus piezas. */
    public function kit(AgencyTemplate $kit, Workspace $source): void
    {
        $version = $this->versions->current($kit);
        foreach ($this->origin($kit, $source) as $unit => [$kind, $id]) {
            $this->installs->record($version, $source, (string) $unit, $kind, $id, source: true);
        }
    }

    /**
     * Un cliente que recibió un kit, con las piezas que quedaron en su cuenta.
     *
     * @param  list<array{kind: string, id: string}>  $pieces
     */
    public function kitGiven(AgencyTemplate $kit, Workspace $target, array $pieces): void
    {
        $version = $this->versions->current($kit);
        $units = TemplateUnits::of($version->payload);
        foreach ($pieces as $piece) {
            $unit = $this->unitOf($units, $target, $piece['kind'], $piece['id']);
            if ($unit !== null) {
                $this->installs->record($version, $target, $unit, $piece['kind'], $piece['id']);
                unset($units[$unit]);
            }
        }
    }

    /**
     * «Guardar esta mejora»: una versión nueva con lo que hoy tiene esa pieza. Puede salir de otro cliente que la tenga, si la tiene al día: si no, la
     * versión nueva echaría atrás lo de la anterior.
     *
     * @throws ValidationException si no hay nada nuevo o no se puede leer
     */
    public function improve(AgencyTemplate $template, User $user, ?Workspace $from = null, ?string $pieceId = null, bool $quiet = false): ?AgencyTemplateVersion
    {
        $before = $this->versions->current($template);
        $source = $from ?? $this->versions->source($template) ?? throw RolloutWorker::because('source_gone');
        if ($from !== null && $from->id !== $template->source_workspace_id) {
            $install = AgencyInstall::query()->ofAccount($template->account_id)->where('template_id', $template->id)->where('workspace_id', $from->id)->orderBy('version')->first();
            if ($install !== null && $install->version < $before->number) {
                throw ValidationException::withMessages(['source_workspace' => __('agency_rollout.errors.behind', ['client' => $from->name])]);
            }
            $pieceId ??= $template->kind === AgencyKits::KIND ? null : $install?->piece_id;
        }
        $payload = $this->versions->read($template, $source, $pieceId);
        $piece = $template->kind === AgencyKits::KIND ? null : ($pieceId ?? $template->source_piece_id ?? 'agent');

        return DB::transaction(function () use ($template, $payload, $user, $source, $piece, $before, $quiet): ?AgencyTemplateVersion {
            $version = $this->versions->save($template, $payload, $user, $source->id, $piece);
            if ($version === null) {
                return $quiet ? null : throw RolloutWorker::because('nothing_new');
            }
            Installs::versioned($template, $before, $version);
            if ($piece !== null) {
                $this->installs->record($version, $source, TemplateUnits::MAIN, $template->kind, $piece, source: true);
            } else {
                $this->kit($template, $source);
            }
            $this->audit->handle('agency.template_improved', $template, ['name' => $template->name, 'version' => $version->number], null, $template->account_id, $user->id);

            return $version;
        });
    }

    /**
     * De qué pieza del cliente de origen salió cada una de las del kit.
     *
     * @return array<string, array{0: string, 1: string}> pieza del kit => [tipo, ID]
     */
    private function origin(AgencyTemplate $kit, Workspace $source): array
    {
        $payload = (array) $kit->payload;
        $units = TemplateUnits::of($payload);
        $out = is_array($payload['agent'] ?? null) ? ['agent' => ['agent', 'agent']] : [];
        $found = array_column($this->strategies->copyable($source), 'pieces', 'key');
        unset($units['agent']);
        foreach ((array) ($payload['strategies'] ?? []) as $package) {
            foreach ($found[((array) $package)['key'] ?? ''] ?? [] as $piece) {
                $unit = $this->unitOf($units, $source, $piece['kind'], $piece['id']);
                if ($unit !== null) {
                    $out[$unit] = [$piece['kind'], $piece['id']];
                    unset($units[$unit]);
                }
            }
        }

        return $out;
    }

    /**
     * Cuál de las piezas del kit es esta: la de su misma clave de la biblioteca o su mismo tipo.
     *
     * @param  array<string, array<string, mixed>>  $units  las que faltan por asignar
     */
    private function unitOf(array $units, Workspace $workspace, string $kind, string $pieceId): ?string
    {
        if ($kind === 'agent') {
            return isset($units['agent']) ? 'agent' : null;
        }
        $model = $this->current->run($workspace, fn () => Piece::of($kind)->find($pieceId));
        if ($model === null) {
            return null;
        }
        // Un flujo se reconoce por su clave de la biblioteca; una ventana, por su tipo.
        $by = ['flow' => 'template_key', 'widget' => 'kind'][$kind] ?? null;
        $mine = $by === null ? '' : (string) $model->getAttribute($by);
        $same = array_filter($units, fn (array $b): bool => $b['kind'] === $kind && ($by === null || (string) ($b['item'][$by] ?? '') === $mine));
        $named = array_filter($same, fn (array $b): bool => ($b['name'] ?? null) === $model->getAttribute('name'));
        $found = array_key_first($named) ?? array_key_first($same);

        return $found === null ? null : (string) $found;
    }
}
