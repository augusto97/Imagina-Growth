<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout;

use App\Domain\Agency\Models\AgencyInstall;
use App\Domain\Agency\Models\AgencyRollout;
use App\Domain\Agency\Models\AgencyRolloutClient as Row;
use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Agency\Portable\PortableImporter;
use App\Domain\Agency\Rollout\Pieces\AgentPiece;
use App\Domain\Agency\Rollout\Pieces\Outcome;
use App\Domain\Agency\Rollout\Pieces\Piece;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Strategies\Support\StrategyCache;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\AuditSubjects;
use App\Support\Cache\RequestMemo;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Text\PendingMarks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Una mejora en un cliente (0.94.0, docs/diseno/para-la-agencia.md §2): la pone, la publica o la devuelve. Cada paso va en una transacción junto
 * con su fila: si el proceso muere a la mitad no queda nada a medias, y repetirlo no la aplica dos veces.
 *
 * Todo dentro del contexto de ese cliente, y todo lo que hace queda en su registro de actividad con la persona, sin nombrar a otro cliente ni
 * a la plantilla.
 */
final class RolloutWorker
{
    /** Lo que se guarda de una instalación para devolverla. */
    private const INSTALL = ['piece_id', 'version', 'delta', 'aliases', 'names', 'detached_at'];

    public function __construct(
        private readonly CurrentWorkspace $current,
        private readonly Installs $installs,
        private readonly PortableImporter $importer,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * La pone en el cliente: en su borrador o, si la pieza no tiene y alguien la usa, la deja esperando.
     *
     * @param  array<string, mixed>  $new  la pieza en la versión que se lleva
     *
     * @throws ValidationException con el motivo en palabras
     */
    public function apply(Row $row, AgencyTemplateVersion $version, array $new, Workspace $workspace, User $user): void
    {
        $this->current->run($workspace, fn () => DB::transaction(function () use ($row, $version, $new, $workspace, $user): void {
            $row->setRawAttributes(Row::query()->whereKey($row->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            if ($row->doing !== Row::APPLY || $row->status !== Row::PENDING) {
                return; // ya la puso otro proceso
            }
            $install = $this->install($version->template_id, $row);
            if ($install?->detached_at !== null) {
                $this->done($row, Row::SKIPPED, [__('agency_rollout.notes.detached')]);

                return;
            }
            $trace = $install === null && $row->kind !== 'agent' ? null : $this->installs->read($workspace, $row->kind, $install->piece_id ?? null, $install?->names);
            if ($trace === null) {
                if ($row->action !== Row::ADD) {
                    throw self::because('piece_gone');
                }
                $this->add($row, $version, $new, $install, $workspace, $user);

                return;
            }
            $this->land($row, $version, $new, $install, $trace, $workspace, $user);
        }));
    }

    /**
     * Una que no tenía, o que borró: llega como siempre, en borrador y apagada.
     *
     * @param  array<string, mixed>  $new
     */
    private function add(Row $row, AgencyTemplateVersion $version, array $new, ?AgencyInstall $gone, Workspace $workspace, User $user): void
    {
        $before = ['install' => $gone?->only(self::INSTALL)]; // si la había borrado, deshacer lo deja otra vez así
        $result = $this->importer->import($workspace, $new, $user);
        $created = $this->importer->left()['created'];
        $install = $this->installs->record($version, $workspace, $row->unit, $row->kind, $result['id']);
        $piece = Piece::of($row->kind);
        $model = $piece->find($result['id']);
        $open = $model !== null && $piece->unpublished($workspace, $model);
        $row->forceFill(['piece_id' => $result['id'], 'piece_name' => $result['name'], 'before' => $before, 'after' => array_filter(['created' => $created, 'added' => true, 'drafted' => $open]),
            'after_hash' => $this->print($row->kind, $result['id'], $install, $workspace)]);
        $this->done($row, $open ? Row::DRAFT : Row::LIVE, [...($open ? [] : [__('agency_rollout.notes.arrived_off')]), ...array_values(array_unique($result['warnings']))]);
        StrategyCache::bump($workspace->id);
    }

    /**
     * Una que ya tenía: entra lo que él no cambió, o todo si se eligió la nueva.
     *
     * @param  array<string, mixed>  $new
     * @param  array{bundle: array<string, mixed>, raw: array<string, mixed>, templates: array<string, array<string, mixed>>, ids: array<string, string>, who: array<string, list<string>>}  $trace
     */
    private function land(Row $row, AgencyTemplateVersion $version, array $new, ?AgencyInstall $install, array $trace, Workspace $workspace, User $user, bool $publishing = false): void
    {
        $landing = Landing::of($trace, $this->received($version->template_id, $install, $row), $new, $install?->delta, (array) ($install->aliases ?? []));
        $action = $row->action === Row::ADD ? Row::MERGE : $row->action;
        $plan = $landing->plan($action === Row::REPLACE);
        $notes = [];
        if ($action === Row::UPDATE && $plan['mine'] !== []) {
            $action = Row::MERGE;
            $notes[] = __('agency_rollout.notes.became_merge');
        }
        $pieceId = $install->piece_id ?? 'agent';
        $piece = Piece::of($row->kind);
        $model = $piece->find($pieceId) ?? throw self::because('piece_gone');
        $row->forceFill(['action' => $action, 'piece_id' => $pieceId, 'piece_name' => $piece->name($model), 'kept' => array_column($landing->kept($plan), 'text') ?: null,
            'before' => ['install' => $install?->only(self::INSTALL)]]);
        if ($plan['take'] === []) {
            $this->join($install, $row, $version, $landing, $plan, $pieceId, $workspace);
            $row->forceFill(['before' => null]);
            $this->done($row, Row::SKIPPED, [...$notes, __('agency_rollout.notes.had_it')]);

            return;
        }
        if (! $publishing && $piece->held($workspace, $model)) {
            // No tiene borrador y alguien la usa: no se toca hasta que la publiquen.
            $row->forceFill(['after' => ['hold' => true], 'after_hash' => null]);
            $earlier = $this->earlier($row, $version->template_id, $pieceId, '');
            if ($earlier !== null) {
                $earlier->forceFill(['before' => null, 'after' => null]);
                $this->done($earlier, Row::SKIPPED, [__('agency_rollout.notes.replaced')]);
            }
            $this->done($row, Row::DRAFT, [...$notes, __('agency_rollout.notes.held', ['uses' => self::uses($model)])]);

            return;
        }

        $print = PieceParts::print(PieceParts::hashes($trace['bundle']));
        $earlier = $this->earlier($row, $version->template_id, $pieceId, $print);
        $old = $earlier === null || self::holds($earlier) ? [] : (array) $earlier->after;
        $own = $earlier === null || self::holds($earlier) ? $piece->hasOwnDraft($workspace, $model) : ($old['own'] ?? false) === true;
        $off = in_array($row->kind, ['flow', 'agent', 'widget'], true) && ! $piece->running($workspace, $model);
        $before = ['install' => $install?->only(self::INSTALL), 'piece' => $piece->before($workspace, $model), 'hash' => $print];
        $said = PieceWords::line($landing->changes($plan));
        $arrival = $this->write($landing, $plan, $action === Row::MERGE, $piece, $pieceId, $workspace, $user);
        $model = $piece->find($pieceId) ?? throw self::because('piece_gone');
        $this->join($install, $row, $version, $landing, $plan, $pieceId, $workspace);
        if (isset($arrival->later['done'])) {
            $before['piece']['knowledge'] = $arrival->later['done'];
        }
        $waits = AgentPiece::stillWaiting((array) ($old['later']['knowledge'] ?? []), (array) ($arrival->later['knowledge'] ?? []), $landing->new);
        $drafted = $piece->unpublished($workspace, $model);
        $row->forceFill([
            // Encima de otra que nadie había publicado: deshacer vuelve a lo de antes de las dos.
            'before' => $old === [] ? $before : (array) $earlier?->before,
            'after' => array_filter(['created' => [...(array) ($old['created'] ?? []), ...$arrival->created()], 'later' => $waits === [] ? [] : ['knowledge' => $waits], 'own' => $own, 'drafted' => $drafted, 'said' => $said]),
            'after_hash' => $this->print($row->kind, $pieceId, $install, $workspace),
        ]);
        if ($earlier !== null) {
            $earlier->forceFill(['before' => null, 'after' => null, 'after_hash' => null, 'ask' => null]);
            $this->done($earlier, Row::SKIPPED, [__('agency_rollout.notes.replaced')]);
            $notes[] = $old === [] ? null : __('agency_rollout.notes.with_earlier');
        }
        $this->done($row, $drafted || $waits !== [] ? Row::DRAFT : Row::LIVE, [...array_filter($notes), ...($own ? [__('agency_rollout.notes.own_draft')] : []), ...($off ? [__('agency_rollout.notes.is_off')] : []), ...$arrival->warnings()]);
        if (! $publishing) {
            $this->tell('agency.rollout_applied', $row, $model, $workspace, $user, ['improvement' => $said]);
        }
        StrategyCache::bump($workspace->id);
    }

    /**
     * La mejora anterior de esta plantilla que sigue sin publicarse y nadie tocó desde que llegó: la nueva va encima y la reemplaza. Si su
     * equipo le cambió algo, no: cada una se deshace aparte.
     */
    private function earlier(Row $row, string $templateId, string $pieceId, string $print): ?Row
    {
        $found = Row::query()->whereIn('rollout_id', AgencyRollout::query()->where('template_id', $templateId)->select('id'))->where('workspace_id', $row->workspace_id)->where('unit', $row->unit)
            ->whereKeyNot($row->id)->where('piece_id', $pieceId)->whereIn('status', [Row::DRAFT, Row::WAITING])->whereNull('doing')->orderByDesc('id')->first();

        return $found !== null && (self::holds($found) || ($found->after_hash === $print && $found->before !== null)) ? $found : null;
    }

    /** ¿Espera del lado de la agencia, sin nada puesto todavía? */
    private static function holds(Row $row): bool
    {
        return ($row->after['hold'] ?? false) === true;
    }

    /**
     * Escribe el resultado. Una suma que deja algo que no se puede publicar no se pone, salvo que a la nueva sola le falte lo mismo.
     *
     * @param  array{take: list<string>, kept: list<string>, mine: list<string>, brings: list<string>}  $plan
     */
    private function write(Landing $landing, array $plan, bool $merge, Piece $piece, string $pieceId, Workspace $workspace, User $user): Arrival
    {
        $put = function (array $bundle) use ($landing, $piece, $pieceId, $workspace, $user): Arrival {
            $model = $piece->find($pieceId) ?? throw self::because('piece_gone');
            $used = $piece->held($workspace, $model);
            $arrival = new Arrival($workspace, $user, $pieceId, $landing->trace, $bundle, $this->importer);
            $piece->write($arrival, $model);
            $open = PendingMarks::words($arrival->missing());
            if ($used) {
                // Le sale a la gente apenas se cambia: si falta algo de ese negocio, sigue como estaba.
                if ($open !== '') {
                    throw self::because('held_missing', ['what' => $open]);
                }
                $piece->assertWhole($workspace, $piece->find($pieceId) ?? $model);
            }
            if ($open !== '') {
                $arrival->notes[] = __('agency_rollout.notes.missing', ['what' => $open]);
            }

            return $arrival;
        };
        $wrong = fn (): array => ($model = $piece->find($pieceId)) === null ? [] : $piece->problems($workspace, $model);
        $was = $merge ? $wrong() : [];
        try {
            return DB::transaction(function () use ($put, $landing, $plan, $merge, $wrong, $was): Arrival {
                $arrival = $put($landing->merged($plan));
                if ($merge && ($new = array_values(array_diff($wrong(), $was))) !== []) {
                    throw new MergeBreaks($new);
                }

                return $arrival;
            });
        } catch (MergeBreaks $e) {
            $alone = [];
            try {
                DB::transaction(function () use ($put, $landing, $wrong, &$alone): never {
                    $put($landing->merged($landing->plan(true)));
                    $alone = $wrong();
                    throw new MergeBreaks([]);
                });
            } catch (MergeBreaks) {
                // Solo era para mirar: no quedó nada puesto.
            }
            if (array_diff($e->problems, $alone) !== []) {
                throw self::because('merge_breaks');
            }

            return $put($landing->merged($plan));
        }
    }

    /**
     * Cómo quedaría, sin dejar nada puesto: lo que cambia en su cuenta, lo que falta completar y si se puede.
     *
     * @param  array<string, mixed>  $new
     * @return array{landing: Landing, plan: array{take: list<string>, kept: list<string>, mine: list<string>, brings: list<string>}, ok: bool, why: string|null, notes: list<string>}|null null si ese negocio no la tiene
     */
    public function rehearse(Row $row, AgencyTemplateVersion $version, array $new, ?AgencyInstall $install, Workspace $workspace, User $user): ?array
    {
        return $this->current->run($workspace, function () use ($row, $version, $new, $install, $workspace, $user): ?array {
            $trace = $this->installs->read($workspace, $row->kind, $install->piece_id ?? null, $install?->names);
            if ($trace === null) {
                return null;
            }
            $landing = Landing::of($trace, $this->received($version->template_id, $install, $row), $new, $install?->delta, (array) ($install->aliases ?? []));
            $plan = $landing->plan($row->action === Row::REPLACE);
            $out = ['landing' => $landing, 'plan' => $plan, 'ok' => true, 'why' => null, 'notes' => []];
            // Un grupo no se ensaya: guardarlo manda a contar a su gente. Lo demás se pone y se quita en la misma transacción.
            if ($plan['take'] === [] || $row->kind === 'segment') {
                return $out;
            }
            $piece = Piece::of($row->kind);
            try {
                DB::transaction(function () use ($landing, $plan, $row, $piece, $install, $workspace, $user, &$out): never {
                    $arrival = $this->write($landing, $plan, $row->action !== Row::REPLACE, $piece, $install->piece_id ?? 'agent', $workspace, $user);
                    $out['notes'] = $arrival->warnings();
                    throw new MergeBreaks([]);
                });
            } catch (MergeBreaks) {
                // Todo volvió a como estaba.
            } catch (ValidationException $e) {
                $out['ok'] = false;
                $out['why'] = self::words($e);
            } finally {
                $memo = RequestMemo::current();
                if ($memo->enabled()) {
                    $memo->disable(); // lo que se leyó durante el ensayo ya no es cierto
                    $memo->enable();
                }
            }

            return $out;
        });
    }

    /**
     * La publica con las mismas revisiones de publicar a mano. Lo que no se pueda queda dicho en la fila y sigue por publicar.
     *
     * @param  array<string, mixed>  $new
     *
     * @throws ValidationException con el motivo en palabras
     */
    public function publish(Row $row, AgencyTemplateVersion $version, array $new, Workspace $workspace, User $user): void
    {
        $this->current->run($workspace, function () use ($row, $version, $new, $workspace, $user): void {
            $piece = Piece::of($row->kind);
            $model = $row->piece_id === null ? null : $piece->find($row->piece_id);
            if (! in_array($row->status, [Row::DRAFT, Row::WAITING], true)) {
                throw self::because('not_ready');
            }
            if ($model === null) {
                throw self::because('piece_gone');
            }
            if (($row->after['own'] ?? false) === true) {
                throw ValidationException::withMessages(['piece' => __('agency_rollout.notes.own_draft')]);
            }
            $install = $this->install($version->template_id, $row);
            if (self::holds($row)) {
                $trace = $this->installs->read($workspace, $row->kind, $row->piece_id, $install?->names) ?? throw self::because('piece_gone');
                DB::transaction(function () use ($row, $version, $new, $install, $trace, $workspace, $user): void {
                    $this->land($row, $version, $new, $install, $trace, $workspace, $user, publishing: true);
                });
                if ($row->status === Row::SKIPPED) {
                    return; // ya la tenía
                }
                $model = $piece->find((string) $row->piece_id) ?? throw self::because('piece_gone');
                $row->forceFill(['doing' => Row::PUBLISH])->save();
            } elseif ($this->print($row->kind, $row->piece_id, $install, $workspace) !== $row->after_hash) {
                throw self::because('changed_before_publishing');
            }
            $waiting = $row->status === Row::WAITING;
            $piece->prepare($workspace, $model);
            DB::transaction(function () use ($row, $piece, $version, $waiting, $workspace, $user): void {
                $model = $piece->find((string) $row->piece_id) ?? throw self::because('piece_gone');
                $outcome = $piece->publish($workspace, $model, $user, (array) ($row->after['later'] ?? []) + ['waiting' => $waiting]);
                $this->published($row, $outcome, $version, $model, $workspace, $user);
            });
        });
    }

    private function published(Row $row, Outcome $outcome, AgencyTemplateVersion $version, Model $model, Workspace $workspace, User $user): void
    {
        $notes = $row->notes ?? [];
        if ($outcome->status === Row::LIVE) {
            if (isset($outcome->done['knowledge'])) {
                $before = (array) $row->before;
                $before['piece']['knowledge'] = $outcome->done['knowledge'];
                $row->forceFill(['before' => $before, 'after' => array_diff_key((array) $row->after, ['later' => 1])]);
                if (($outcome->done['knowledge']['full'] ?? 0) > 0) {
                    $notes[] = __('agency_rollout.notes.knowledge_full');
                }
            }
            $install = $this->install($version->template_id, $row);
            if ($install !== null) {
                $this->installs->compare($install, $workspace);
            }
            $row->after_hash = $this->print($row->kind, $row->piece_id, $install, $workspace);
            $row->published_at = now();
            $notes = self::settled($notes);
            $this->tell('agency.rollout_published', $row, $model, $workspace, $user, array_filter(['improvement' => $row->after['said'] ?? null]));
        }
        $this->done($row, $outcome->status, $notes, $outcome->status === Row::DRAFT ? $outcome->why : null);
    }

    /**
     * Vuelve a lo de antes. Si el cliente ya la cambió otra vez o la prendió, primero se pregunta (`ask`).
     *
     * @throws ValidationException con el motivo en palabras
     */
    public function undo(Row $row, ?string $templateId, Workspace $workspace, User $user): void
    {
        $this->current->run($workspace, fn () => DB::transaction(function () use ($row, $templateId, $workspace, $user): void {
            $row->setRawAttributes(Row::query()->whereKey($row->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            if ($row->doing !== Row::UNDO) {
                return;
            }
            if (! $row->canUndo()) {
                throw $row->status === Row::UNDONE || ! in_array($row->status, Row::APPLIED, true) ? self::because('nothing_to_undo') : self::because('too_late', ['days' => AgencyRollout::UNDO_DAYS]);
            }
            if ($this->newer($row)) {
                throw self::because('newer_first');
            }
            $piece = Piece::of($row->kind);
            $model = $row->piece_id === null ? null : $piece->find($row->piece_id);
            $install = $templateId === null ? null : $this->install($templateId, $row); // si borraron la plantilla, la pieza se puede devolver igual
            $before = (array) $row->before;
            $after = (array) $row->after;
            $added = ($after['added'] ?? false) === true;
            if ($model === null) {
                $this->undone($row, [__('agency_rollout.notes.deleted_there')]);

                return;
            }
            if (self::holds($row)) {
                $this->undone($row, []); // no se había puesto nada

                return;
            }
            if (! $row->forced) {
                $ask = $added && $piece->running($workspace, $model) ? 'turned_on' : ($this->print($row->kind, $row->piece_id, $install, $workspace) !== $row->after_hash ? 'changed_since' : null);
                if ($ask !== null) {
                    $row->ask = $ask;
                    $this->done($row, $row->status, $row->notes ?? [], $row->error);

                    return;
                }
            }
            $sent = $added ? 0 : $piece->sent($workspace, $model, (array) ($before['piece'] ?? []));
            $this->tell('agency.rollout_undone', $row, $model, $workspace, $user);
            if ($added) {
                $piece->remove($workspace, $model, $user);
            } else {
                $piece->restore($workspace, $model, $user, (array) ($before['piece'] ?? []));
            }
            $this->putBack($install, $before, $workspace);
            Piece::discard($workspace, (array) ($after['created'] ?? []));
            $this->undone($row, $sent > 0 ? [trans_choice('agency_rollout.notes.sent', $sent, ['count' => $sent])] : []);
            StrategyCache::bump($workspace->id);
        }));
    }

    /** Lo que su equipo hizo desde su cuenta con lo que le llegó: lo publicó, lo descartó o borró la pieza. Se mira al abrir la pantalla. */
    public function catchUp(Row $row, string $templateId, Workspace $workspace): void
    {
        $this->current->run($workspace, function () use ($row, $templateId, $workspace): void {
            $piece = Piece::of($row->kind);
            $model = $row->piece_id === null ? null : $piece->find($row->piece_id);
            if ($model === null) {
                $this->undone($row, [__('agency_rollout.notes.deleted_there')]);

                return;
            }
            $after = (array) $row->after;
            if (($after['drafted'] ?? false) !== true || $piece->unpublished($workspace, $model)) {
                return; // sigue ahí, o lo que falta espera de este lado
            }
            $install = $this->install($templateId, $row);
            if ($this->print($row->kind, $row->piece_id, $install, $workspace) === ($row->before['hash'] ?? null)) {
                DB::transaction(function () use ($row, $install, $after, $workspace): void {
                    $this->putBack($install, (array) $row->before, $workspace);
                    Piece::discard($workspace, (array) ($after['created'] ?? []));
                    $this->undone($row, [__('agency_rollout.notes.discarded_there')]);
                });

                return;
            }
            // Lo que esperaba a que se publicara va con lo que publicaron.
            $waits = (array) ($after['later']['knowledge'] ?? []);
            $user = $waits === [] ? null : User::query()->find($row->asked_by);
            if ($user !== null) {
                $before = (array) $row->before;
                $before['piece']['knowledge'] = app(AgentPiece::class)->learn($workspace, $waits, $user);
                $row->forceFill(['before' => $before, 'after' => array_diff_key($after, ['later' => 1])]);
            }
            if ($install !== null) {
                $this->installs->compare($install, $workspace);
            }
            $row->forceFill(['published_at' => now(), 'after_hash' => $this->print($row->kind, $row->piece_id, $install, $workspace)]);
            $this->done($row, Row::LIVE, [...self::settled($row->notes ?? []), __('agency_rollout.notes.published_there')]);
        });
    }

    /** ¿A esa pieza le llegó otra mejora después? Se deshace primero la última. */
    private function newer(Row $row): bool
    {
        return Row::query()->where('workspace_id', $row->workspace_id)->where('kind', $row->kind)->where('piece_id', $row->piece_id)->where('id', '>', $row->id)->whereIn('status', Row::APPLIED)->exists();
    }

    /**
     * La instalación como estaba antes de la mejora.
     *
     * @param  array<string, mixed>  $before
     */
    private function putBack(?AgencyInstall $install, array $before, Workspace $workspace): void
    {
        if ($install === null) {
            return;
        }
        if (! is_array($before['install'] ?? null)) {
            $install->delete();

            return;
        }
        $install->forceFill($before['install'])->save();
        $this->installs->compare($install, $workspace);
    }

    /**
     * Desde ahora tiene esta versión, y lo que sigue siendo suyo se sabe.
     *
     * @param  array{take: list<string>, kept: list<string>, mine: list<string>, brings: list<string>}  $plan
     */
    private function join(?AgencyInstall $install, Row $row, AgencyTemplateVersion $version, Landing $landing, array $plan, string $pieceId, Workspace $workspace): void
    {
        $install ??= new AgencyInstall(['account_id' => $version->account_id, 'template_id' => $version->template_id, 'workspace_id' => $workspace->id, 'unit' => $row->unit, 'kind' => $row->kind]);
        $trace = $this->installs->read($workspace, $row->kind, $pieceId, $landing->trace['who']);
        $install->forceFill(['piece_id' => $pieceId, 'version' => $version->number, 'aliases' => $landing->aliases ?: null, 'names' => $landing->trace['who'],
            'delta' => $landing->delta($plan, $trace === null ? [] : PieceParts::hashes($trace['bundle']))])->save();
        $this->installs->settle($install, $trace, null);
    }

    private function install(string $templateId, Row $row): ?AgencyInstall
    {
        return AgencyInstall::query()->where('template_id', $templateId)->where('workspace_id', $row->workspace_id)->where('unit', $row->unit)->lockForUpdate()->first();
    }

    /**
     * La versión que ese cliente recibió.
     *
     * @return array<string, mixed>
     */
    private function received(string $templateId, ?AgencyInstall $install, Row $row): array
    {
        if ($install === null) {
            return $row->kind === 'agent' ? PieceBundle::factoryAgent() : PieceBundle::blank($row->kind);
        }
        $version = $this->installs->version($templateId, $install->version);

        return ($version === null ? null : (TemplateUnits::of($version->payload)[$row->unit] ?? null)) ?? PieceBundle::blank($row->kind);
    }

    /** La huella de como está hoy. */
    private function print(string $kind, ?string $pieceId, ?AgencyInstall $install, Workspace $workspace): ?string
    {
        $trace = $this->installs->read($workspace, $kind, $pieceId, $install?->names);

        return $trace === null ? null : PieceParts::print(PieceParts::hashes($trace['bundle']));
    }

    /** @param list<string> $notes */
    private function done(Row $row, string $status, array $notes, ?string $error = null): void
    {
        $row->forceFill(['status' => $status, 'doing' => null, 'forced' => false, 'notes' => array_values(array_unique($notes)) ?: null, 'error' => $error === null ? null : mb_substr($error, 0, 500),
            'applied_at' => $row->applied_at ?? (in_array($status, Row::APPLIED, true) ? now() : null)])->save();
    }

    /** @param list<string> $notes */
    private function undone(Row $row, array $notes): void
    {
        $row->forceFill(['undone_at' => now(), 'before' => null, 'after' => null, 'after_hash' => null, 'ask' => null]);
        $this->done($row, Row::UNDONE, $notes);
    }

    /** @param array<string, mixed> $changes */
    private function tell(string $action, Row $row, Model $model, Workspace $workspace, User $user, array $changes = []): void
    {
        // El agente no tiene página propia con su nombre: va escrito.
        $subject = $row->kind === 'agent' ? null : $model;
        $this->audit->handle($action, $subject, $changes + ($subject === null ? [AuditSubjects::NAME => $row->piece_name] : []), $workspace->id, (string) $workspace->account_id, $user->id);
    }

    /**
     * Las de una que ya se publicó, sin lo que dejó de ser cierto: que esperaba, que estaba en uso o que faltaba completar algo.
     *
     * @param  list<string>  $notes
     * @return list<string>
     */
    private static function settled(array $notes): array
    {
        $past = array_map(fn (string $key): string => (string) str(__('agency_rollout.notes.'.$key))->before(':'), ['knowledge_waits', 'held', 'missing', 'own_draft']);

        return array_values(array_filter($notes, fn (string $note): bool => ! str($note)->startsWith($past)));
    }

    /** «2 campañas y 1 automatización». */
    public static function uses(Model $model): string
    {
        return self::counted($model instanceof Segment ? array_count_values(array_column(SegmentUsage::of($model), 'kind')) : []);
    }

    /** @param array<string, int> $count lugar => cuántas */
    public static function counted(array $count): string
    {
        $list = array_map(fn (int $n, string $kind): string => trans_choice('agency_rollout.uses.'.$kind, $n, ['count' => $n]), $count, array_keys($count));
        if ($list === []) {
            return (string) __('agency_rollout.uses.somewhere');
        }
        $last = array_pop($list);

        return $list === [] ? $last : (string) __('agency_rollout.uses.and', ['list' => implode(', ', $list), 'last' => $last]);
    }

    /** @param array<string, string|int> $with */
    public static function because(string $key, array $with = []): ValidationException
    {
        return ValidationException::withMessages(['piece' => __('agency_rollout.errors.'.$key, $with)]);
    }

    public static function words(ValidationException $e): string
    {
        return mb_substr((string) collect($e->errors())->flatten()->first(), 0, 500);
    }
}
