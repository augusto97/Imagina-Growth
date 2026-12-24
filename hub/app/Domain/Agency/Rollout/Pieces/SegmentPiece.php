<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Segments\Actions\SaveSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Queries\SegmentUsage;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Un grupo de clientes (0.94.0). Se usa en campañas, automatizaciones y popups: si algo lo usa, el cambio espera a que alguien lo publique
 * viendo a cuántas personas pasa de tener. Quien entra o sale por el cambio no arranca ninguna automatización.
 */
final class SegmentPiece extends Piece
{
    public function __construct(private readonly SaveSegment $save) {}

    public function find(string $id): ?Segment
    {
        $segment = Segment::findByPublicId($id);

        return $segment !== null && $segment->isDynamic() ? $segment : null;
    }

    public function name(Model $piece): string
    {
        return (string) $piece->getAttribute('name');
    }

    public function held(Workspace $workspace, Model $piece): bool
    {
        return $piece instanceof Segment && SegmentUsage::of($piece) !== [];
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $this->held($workspace, $piece);
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        return $piece->only(['description', 'folder', 'definition']);
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        assert($piece instanceof Segment);
        $data = [];
        foreach (['description', 'folder', 'definition'] as $field) {
            if ($arrival->touches($field)) {
                $data[$field] = $arrival->item($field);
            }
        }
        if ($data !== []) {
            $this->save->handle($piece, $data, $arrival->user);
        }
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        assert($piece instanceof Segment);
        $this->save->handle($piece, $before, $user);
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void
    {
        assert($piece instanceof Segment);
        if (SegmentUsage::of($piece) !== []) {
            throw ValidationException::withMessages(['piece' => __('agency_rollout.errors.group_in_use')]);
        }
        $piece->delete();
        DependencyIndex::forget($workspace->id);
    }
}
