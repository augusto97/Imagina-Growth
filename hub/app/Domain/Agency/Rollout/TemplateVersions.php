<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Portable\AgencyKits;
use App\Domain\Agency\Portable\OwnData;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Las versiones de una plantilla de la agencia (0.94.0, docs/diseno/para-la-agencia.md §2): cada «Guardar esta mejora» es una, con lo que cambió
 * en palabras. La primera de las plantillas que ya existían se guarda la primera vez que se miran (`current`), ya limpia de lo propio del
 * negocio de donde salió.
 */
final class TemplateVersions
{
    /** Cuántas se guardan. Las que tiene algún cliente no se borran nunca. */
    public const KEEP = 30;

    public function __construct(private readonly CurrentWorkspace $current, private readonly PortableExporter $exporter, private readonly AgencyKits $kits) {}

    /** La última; la crea si la plantilla es de antes de que hubiera versiones. */
    public function current(AgencyTemplate $template): AgencyTemplateVersion
    {
        $found = $this->find($template, $template->version);
        if ($found !== null) {
            return $found;
        }

        return DB::transaction(function () use ($template): AgencyTemplateVersion {
            $locked = AgencyTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();
            $found = $this->find($locked, $locked->version);
            if ($found !== null) {
                return $found;
            }
            $source = $this->source($locked);
            $payload = TemplateUnits::clean((array) $locked->payload, $source === null ? null : $this->current->run($source, fn (): OwnData => OwnData::of($source)));
            // Sin mover su fecha: no la cambió nadie.
            AgencyTemplate::withoutTimestamps(fn () => $locked->forceFill(['payload' => $payload])->save());
            $template->setAttribute('payload', $payload);

            return $this->write($locked, $locked->version, $payload, null, $locked->source_workspace_id, $locked->created_by);
        });
    }

    public function find(AgencyTemplate $template, int $number): ?AgencyTemplateVersion
    {
        return AgencyTemplateVersion::query()->where('template_id', $template->id)->where('number', $number)->first();
    }

    /**
     * «Guardar esta mejora»: una versión nueva con lo que hay hoy en la pieza de donde sale. Null si no cambió nada.
     *
     * @param  array<string, mixed>  $payload
     */
    public function save(AgencyTemplate $template, array $payload, User $user, ?string $workspaceId = null, ?string $pieceId = null): ?AgencyTemplateVersion
    {
        $this->current($template);

        return DB::transaction(function () use ($template, $payload, $user, $workspaceId, $pieceId): ?AgencyTemplateVersion {
            $locked = AgencyTemplate::query()->whereKey($template->id)->lockForUpdate()->firstOrFail();
            $last = $this->current($locked);
            $units = TemplateUnits::of($payload);
            if (TemplateUnits::hash(TemplateUnits::parts($units)) === $last->hash) {
                // Lo que solo va con una copia nueva (los permisos del agente, un ejemplo) no es una mejora, pero la próxima copia lleva lo de hoy.
                $fresh = TemplateUnits::clean($payload);
                if ($fresh != $locked->payload) {
                    AgencyTemplate::withoutTimestamps(fn () => $locked->forceFill(['payload' => $fresh])->save());
                    $last->forceFill(['payload' => $fresh])->save();
                    $template->setRawAttributes($locked->getAttributes(), true);
                }

                return null;
            }
            $number = $locked->version + 1;
            $locked->forceFill(array_filter(['source_workspace_id' => $workspaceId, 'source_piece_id' => $pieceId], fn (?string $v): bool => $v !== null)
                + ['payload' => TemplateUnits::clean($payload), 'version' => $number])->save();
            $version = $this->write($locked, $number, (array) $locked->payload, TemplateUnits::rows(TemplateUnits::of($last->payload), $units), $workspaceId, $user->id);
            $template->setRawAttributes($locked->getAttributes(), true);
            $this->trim($locked);

            return $version;
        });
    }

    /**
     * Lo que hoy tiene la pieza de donde salió y todavía no está en la plantilla: se ofrece guardarlo. Null si no hay nada nuevo o esa pieza ya
     * no está.
     *
     * @return array{workspace: Workspace, payload: array<string, mixed>, rows: list<array<string, mixed>>}|null
     */
    public function improvement(AgencyTemplate $template): ?array
    {
        $source = $this->source($template);
        if ($source === null) {
            return null;
        }
        try {
            $payload = $this->read($template, $source);
        } catch (ValidationException|HttpException) {
            return null; // la borraron en ese cliente
        }
        $last = $this->current($template);
        $units = TemplateUnits::of($payload);
        if (TemplateUnits::hash(TemplateUnits::parts($units)) === $last->hash) {
            return null;
        }

        return ['workspace' => $source, 'payload' => $payload, 'rows' => TemplateUnits::rows(TemplateUnits::of($last->payload), $units)];
    }

    /**
     * La plantilla vuelta a armar con lo que ese cliente tiene hoy: la misma pieza o, en un kit, las mismas estrategias.
     *
     * @return array<string, mixed>
     */
    public function read(AgencyTemplate $template, Workspace $source, ?string $pieceId = null): array
    {
        if ($template->kind === AgencyKits::KIND) {
            $payload = (array) $template->payload;
            $keys = array_values(array_filter(array_map(fn (mixed $s): string => (string) (((array) $s)['key'] ?? ''), (array) ($payload['strategies'] ?? []))));

            return $this->kits->build($source, is_array($payload['agent'] ?? null), $keys, (string) ($payload['business'] ?? 'both'));
        }
        $piece = $pieceId ?? $template->source_piece_id ?? ($template->kind === 'agent' ? 'agent' : null);
        if ($piece === null) {
            throw ValidationException::withMessages(['id' => __('agency_rollout.errors.source_gone')]);
        }

        return $this->exporter->export($source, $template->kind, $piece);
    }

    /** Cuántos clientes más tiene la agencia: «¿La llevas también a los otros 12?». */
    public function others(Workspace $workspace): int
    {
        return Workspace::query()->where('account_id', $workspace->account_id)->where('status', '!=', WorkspaceClosure::STATUS)->whereKeyNot($workspace->id)->count();
    }

    /**
     * De qué plantillas de la agencia es esta pieza y si tiene algo que la plantilla no: con eso se ofrece llevarla a los demás al guardarla.
     *
     * @return list<array{id: string, name: string, kind: string, version: int, installed: int, news: bool, behind: bool}>
     */
    public function having(Workspace $workspace, string $kind, string $pieceId): array
    {
        $account = (string) $workspace->account_id;
        $installs = AgencyInstall::query()->ofAccount($account)->where('workspace_id', $workspace->id)->where('kind', $kind)->where('piece_id', $pieceId)->whereNull('detached_at')->get();
        if ($installs->isEmpty()) {
            return [];
        }
        $print = PieceParts::print(PieceParts::hashes($this->exporter->export($workspace, $kind, $pieceId)));
        $out = [];
        foreach ($installs as $install) {
            $template = AgencyTemplate::query()->find($install->template_id);
            if ($template === null || $template->kind === AgencyKits::KIND) {
                continue; // un kit se mejora completo, desde Agencia
            }
            $behind = $install->version < $template->version;
            $out[] = ['id' => $template->publicId(), 'name' => $template->name, 'kind' => $template->kind, 'version' => $template->version, 'behind' => $behind,
                'installed' => AgencyInstall::query()->ofAccount($account)->where('template_id', $template->id)->where('workspace_id', '!=', $workspace->id)->whereNull('detached_at')->count(),
                'news' => ! $behind && PieceParts::print($this->current($template)->parts[TemplateUnits::MAIN] ?? []) !== $print];
        }

        return $out;
    }

    /** El cliente de donde salió, si sigue siendo de la agencia. */
    public function source(AgencyTemplate $template): ?Workspace
    {
        return $template->source_workspace_id === null ? null : Workspace::query()->whereKey($template->source_workspace_id)->where('account_id', $template->account_id)->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>|null  $changes
     */
    private function write(AgencyTemplate $template, int $number, array $payload, ?array $changes, ?string $workspaceId, ?string $userId): AgencyTemplateVersion
    {
        $parts = TemplateUnits::parts(TemplateUnits::of($payload));

        return AgencyTemplateVersion::query()->create(['template_id' => $template->id, 'account_id' => $template->account_id, 'number' => $number, 'payload' => $payload, 'parts' => $parts,
            'hash' => TemplateUnits::hash($parts), 'changes' => $changes, 'source_workspace_id' => $workspaceId, 'created_by' => $userId !== null && PrefixedId::isUlid($userId) ? $userId : null]);
    }

    /** Las viejas que nadie tiene. */
    private function trim(AgencyTemplate $template): void
    {
        $keep = DB::table('agency_installs')->where('template_id', $template->id)->distinct()->pluck('version')->all();
        AgencyTemplateVersion::query()->where('template_id', $template->id)->where('number', '<=', $template->version - self::KEEP)->whereNotIn('number', $keep)->delete();
    }
}
