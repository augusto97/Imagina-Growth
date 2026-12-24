<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyTemplate;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Portable\PortableExporter;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Collection;

/**
 * Qué pieza de cada cliente salió de una plantilla, en qué versión y si después la cambió (0.94.0, docs/diseno/para-la-agencia.md §2).
 *
 * Se guarda como quedó al llegar, no como se mandó: lo que el importador ajusta no parece un cambio del cliente. Saber si la cambió cuesta poco
 * aunque sean doscientos: primero el sello ({@see PieceStamps}), y solo donde algo se movió se vuelve a comparar entera, hasta gastar unos
 * segundos; lo que falte sale como `CHECKING` y la pantalla vuelve a preguntar.
 *
 * @phpstan-import-type Trace from Landing
 */
final class Installs
{
    public const SAME = 'same';

    public const CHANGED = 'changed';

    /** La borraron o la archivaron. */
    public const GONE = 'gone';

    public const CHECKING = 'checking';

    /** Cuánto se compara en una sola petición. */
    public const SECONDS = 3.0;

    /** @var array<string, AgencyTemplateVersion|null> */
    private array $versions = [];

    public function __construct(private readonly CurrentWorkspace $current, private readonly PortableExporter $exporter) {}

    /**
     * La pieza de un cliente como está hoy; null si ya no existe.
     *
     * @param  array<string, list<string>>|null  $was  cómo se llamaba antes ese negocio
     * @return Trace|null
     */
    public function read(Workspace $workspace, string $kind, ?string $pieceId, ?array $was = null): ?array
    {
        return $this->current->run($workspace, fn (): ?array => $kind !== 'agent' && ($pieceId === null || Piece::of($kind)->find($pieceId) === null) ? null
            : $this->exporter->trace($workspace, $kind, $pieceId ?? 'agent', draft: true, was: $was ?? []));
    }

    /**
     * Esta pieza de este cliente vino de esta plantilla, en esta versión. Con `$source`, es la pieza de donde salió la versión: lo que tenga
     * distinto (un borrador sin publicar) ya es un cambio.
     */
    public function record(AgencyTemplateVersion $version, Workspace $workspace, string $unit, string $kind, string $pieceId, bool $source = false): AgencyInstall
    {
        $install = AgencyInstall::query()->firstOrNew(['template_id' => $version->template_id, 'workspace_id' => $workspace->id, 'unit' => $unit]);
        $trace = $this->read($workspace, $kind, $pieceId);
        $now = $trace === null ? [] : PieceParts::hashes($trace['bundle']);
        $install->forceFill(['account_id' => $version->account_id, 'kind' => $kind, 'piece_id' => $pieceId, 'version' => $version->number, 'aliases' => null, 'detached_at' => null,
            'delta' => $source ? [] : PieceMerge::delta((array) ($version->parts[$unit] ?? []), $now)])->save();
        $this->settle($install, $trace, $source ? null : false);

        return $install;
    }

    /**
     * Las piezas que ya se compararon y las que faltan.
     *
     * @param  Collection<int, AgencyInstall>  $installs
     * @param  Collection<string, Workspace>  $workspaces  por su ID
     * @return array<string, string> instalación => cómo está
     */
    public function check(Collection $installs, Collection $workspaces, float $seconds = self::SECONDS): array
    {
        if ($installs->isEmpty()) {
            return [];
        }
        $stamps = PieceStamps::of($installs);
        $until = microtime(true) + $seconds;
        $out = [];
        foreach ($installs as $install) {
            $workspace = $workspaces->get($install->workspace_id);
            $stamp = $stamps[$install->id] ?? null;
            $out[$install->id] = match (true) {
                $stamp === null || $workspace === null => self::GONE,
                $install->stamp === $stamp && $install->changed !== null => $install->changed ? self::CHANGED : self::SAME,
                microtime(true) > $until => self::CHECKING,
                default => $this->compare($install, $workspace),
            };
        }

        return $out;
    }

    /** La compara entera con lo que recibió. */
    public function compare(AgencyInstall $install, Workspace $workspace): string
    {
        $trace = $this->read($workspace, $install->kind, $install->piece_id, $install->names);
        if ($trace === null) {
            return self::GONE;
        }
        $this->settle($install, $trace, null);

        return $install->changed ? self::CHANGED : self::SAME;
    }

    /**
     * Anota cómo está: si cambió, qué mensajes y grupos usa y su sello.
     *
     * @param  Trace|null  $trace
     * @param  bool|null  $changed  null: hay que compararla
     */
    public function settle(AgencyInstall $install, ?array $trace, ?bool $changed): void
    {
        if ($trace !== null) {
            $changed ??= $this->differs($install, $trace['bundle']);
            $uses = ['templates' => [], 'segments' => []];
            foreach ($trace['ids'] as $key => $id) {
                $uses[isset($trace['bundle']['segments'][$key]) ? 'segments' : 'templates'][] = $id;
            }
            $install->forceFill(['changed' => $changed, 'uses' => $uses, 'names' => $trace['who']]);
            $install->stamp = PieceStamps::of(collect([$install]))[$install->id] ?? null;
        }
        $install->checked_at = now();
        $install->save();
    }

    /** @param array<string, mixed> $bundle */
    private function differs(AgencyInstall $install, array $bundle): bool
    {
        [$base, $now] = PieceParts::align(PieceMerge::base($this->received($install), $install->delta), PieceParts::hashes($bundle));

        return PieceMerge::changed($base, $now) !== [];
    }

    /**
     * Las huellas de la versión que recibió, con los pasos como se llaman en su cuenta.
     *
     * @return array<string, string>
     */
    private function received(AgencyInstall $install): array
    {
        $version = $this->version($install->template_id, $install->version);
        if ($version === null) {
            return [];
        }

        return ($install->aliases ?? []) === [] ? (array) ($version->parts[$install->unit] ?? [])
            : PieceParts::hashes(PieceBundle::renamed(TemplateUnits::of($version->payload)[$install->unit] ?? [], (array) $install->aliases));
    }

    public function version(string $templateId, int $number): ?AgencyTemplateVersion
    {
        return $this->versions[$templateId.'|'.$number] ??= AgencyTemplateVersion::query()->where('template_id', $templateId)->where('number', $number)->first();
    }

    /**
     * Se guardó una versión nueva: a quien tiene una pieza que no cambió en ella no le falta nada, y la que ya no está en el kit deja de estar
     * unida (en el cliente se queda).
     */
    public static function versioned(AgencyTemplate $template, AgencyTemplateVersion $from, AgencyTemplateVersion $to): void
    {
        foreach ($from->parts as $unit => $parts) {
            $installs = AgencyInstall::query()->where('template_id', $template->id)->where('unit', $unit);
            if (! isset($to->parts[$unit])) {
                $installs->delete();
            } elseif (PieceParts::print($parts) === PieceParts::print($to->parts[$unit])) {
                $installs->where('version', $from->number)->update(['version' => $to->number]);
            }
        }
    }
}
