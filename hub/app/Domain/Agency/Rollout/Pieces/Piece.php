<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Lo que sabe hacer cada tipo de pieza cuando la agencia le lleva una mejora (0.94.0, docs/diseno/para-la-agencia.md §2): cómo está, cómo se
 * pone, qué falta para que quede andando y cómo se devuelve. Todo dentro del contexto de ese negocio, y nada se prende solo.
 *
 * Las que tienen borrador (una automatización, el agente) reciben la mejora ahí y lo publicado sigue igual. Las que no (un grupo, un mensaje, un
 * popup) se cambian de una vez solo si nadie las está usando; si las usan, la mejora espera del lado de la agencia (`held`) hasta que alguien
 * la publique.
 */
abstract class Piece
{
    /** Con qué empieza el ID de cada tipo. */
    public const PREFIXES = ['flow' => Flow::ID_PREFIX, 'segment' => Segment::ID_PREFIX, 'widget' => OnsiteWidget::ID_PREFIX, 'template' => Template::ID_PREFIX, 'campaign' => Campaign::ID_PREFIX];

    public static function of(string $kind): self
    {
        return app(match ($kind) {
            'flow' => FlowPiece::class,
            'agent' => AgentPiece::class,
            'segment' => SegmentPiece::class,
            'widget' => WidgetPiece::class,
            'template' => MessagePiece::class,
            'campaign' => CampaignPiece::class,
            default => throw new \InvalidArgumentException("Tipo de pieza desconocido: {$kind}"),
        });
    }

    /**
     * La pieza como está ahora; null si la borraron o la archivaron.
     *
     * @phpstan-impure
     */
    abstract public function find(string $id): ?Model;

    abstract public function name(Model $piece): string;

    /**
     * Cómo está, para devolverla igual.
     *
     * @return array<string, mixed>
     */
    abstract public function before(Workspace $workspace, Model $piece): array;

    /** Pone el resultado (en su borrador, si tiene). */
    abstract public function write(Arrival $arrival, Model $piece): void;

    /**
     * Vuelve a como estaba.
     *
     * @param  array<string, mixed>  $before
     */
    abstract public function restore(Workspace $workspace, Model $piece, User $user, array $before): void;

    /** Quita una que la agencia agregó; si ya se usó, la archiva: sus cifras y sus mensajes no se pierden. */
    abstract public function remove(Workspace $workspace, Model $piece, User $user): void;

    /** ¿La mejora tiene que esperar? No tiene borrador y alguien la está usando. */
    public function held(Workspace $workspace, Model $piece): bool
    {
        return false;
    }

    /**
     * Una que se está usando y no tiene borrador le sale a la gente apenas se cambia: a medias no se pone.
     *
     * @throws ValidationException con lo que le falta, en palabras
     */
    public function assertWhole(Workspace $workspace, Model $piece): void {}

    /** ¿Ya está andando en su cuenta? Antes de quitar una que la agencia agregó, se pregunta. */
    public function running(Workspace $workspace, Model $piece): bool
    {
        return false;
    }

    /**
     * Lo que le falta para poder publicarse, para no ofrecer una suma que quedaría rota.
     *
     * @return list<string>
     */
    public function problems(Workspace $workspace, Model $piece): array
    {
        return [];
    }

    /** ¿Quedó algo por publicar? Lo apagado sigue apagado: no cuenta. */
    public function unpublished(Workspace $workspace, Model $piece): bool
    {
        return false;
    }

    /** ¿Su equipo dejó cambios a medias? Con ellos, la agencia nunca la publica. */
    public function hasOwnDraft(Workspace $workspace, Model $piece): bool
    {
        return false;
    }

    /**
     * Lo que hay que hablar con Meta antes de publicar. Va fuera de la transacción.
     *
     * @throws ValidationException si un mensaje no se puede mandar, en palabras
     */
    public function prepare(Workspace $workspace, Model $piece): void {}

    /**
     * Lo publica con las mismas revisiones de publicar a mano.
     *
     * @param  array<string, mixed>  $later
     */
    public function publish(Workspace $workspace, Model $piece, User $user, array $later): Outcome
    {
        return Outcome::live();
    }

    /**
     * Cuántos mensajes ya salieron con la nueva: esos no se recogen.
     *
     * @param  array<string, mixed>  $before
     */
    public function sent(Workspace $workspace, Model $piece, array $before): int
    {
        return 0;
    }

    /**
     * Los mensajes y grupos que se crearon para la mejora y ya nadie usa.
     *
     * @param  list<array{kind: string, id: string}>  $created
     */
    public static function discard(Workspace $workspace, array $created): void
    {
        $ids = fn (string $kind): array => array_values(array_column(array_filter($created, fn (array $c): bool => $c['kind'] === $kind), 'id'));
        NewMessages::discard($workspace->id, array_map(fn (string $id): string => Template::ID_PREFIX.'_'.$id, $ids('template')));
        foreach (Segment::query()->whereKey($ids('segment'))->get() as $segment) {
            if (SegmentUsage::of($segment) === []) {
                $segment->delete();
                DependencyIndex::forget($workspace->id);
            }
        }
    }
}
