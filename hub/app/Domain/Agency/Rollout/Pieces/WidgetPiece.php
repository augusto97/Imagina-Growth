<?php

declare(strict_types=1);

namespace App\Domain\Agency\Rollout\Pieces;

use App\Domain\Agency\Rollout\Arrival;
use App\Domain\Onsite\Actions\ChangeWidgetStatus;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\Quiz;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Support\WidgetValidator;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Una ventana, un formulario o un botón del sitio (0.94.0). No tiene borrador: el que se está viendo en el sitio espera a que alguien publique la
 * mejora, y entonces se revisa como al prenderlo. Las páginas, los horarios y el cupón son siempre los del cliente.
 */
final class WidgetPiece extends Piece
{
    private const COLUMNS = ['targeting', 'design', 'content', 'variants', 'consent_config', 'coupon_config'];

    public function __construct(private readonly WidgetValidator $validator, private readonly ChangeWidgetStatus $status) {}

    public function find(string $id): ?OnsiteWidget
    {
        $widget = OnsiteWidget::findByPublicId($id);

        return $widget === null || $widget->status === 'archived' ? null : $widget;
    }

    public function name(Model $piece): string
    {
        return (string) $piece->getAttribute('name');
    }

    public function held(Workspace $workspace, Model $piece): bool
    {
        return $piece->getAttribute('status') === 'active';
    }

    public function running(Workspace $workspace, Model $piece): bool
    {
        return $piece->getAttribute('status') === 'active';
    }

    public function before(Workspace $workspace, Model $piece): array
    {
        assert($piece instanceof OnsiteWidget);

        return ['row' => $piece->only([...self::COLUMNS, 'priority']), 'quiz' => $piece->quiz?->only(['questions', 'outcomes'])];
    }

    public function write(Arrival $arrival, Model $piece): void
    {
        assert($piece instanceof OnsiteWidget);
        $data = [];
        foreach ([...self::COLUMNS, 'priority'] as $field) {
            if ($arrival->touches($field)) {
                $data[$field] = $arrival->item($field) ?: null;
            }
        }
        $piece->forceFill($data)->save();
        if ($arrival->touches('quiz') && is_array($quiz = $arrival->item('quiz'))) {
            Quiz::query()->updateOrCreate(['widget_id' => $piece->id], ['workspace_id' => $arrival->workspace->id, 'questions' => $quiz['questions'] ?? [], 'outcomes' => $quiz['outcomes'] ?? []]);
        }
    }

    public function assertWhole(Workspace $workspace, Model $piece): void
    {
        assert($piece instanceof OnsiteWidget);
        $this->validator->assertActivatable($piece->load('quiz'));
    }

    public function restore(Workspace $workspace, Model $piece, User $user, array $before): void
    {
        assert($piece instanceof OnsiteWidget);
        $piece->forceFill((array) $before['row'])->save();
        if (is_array($before['quiz'] ?? null)) {
            Quiz::query()->updateOrCreate(['widget_id' => $piece->id], ['workspace_id' => $workspace->id] + $before['quiz']);
        }
    }

    public function remove(Workspace $workspace, Model $piece, User $user): void
    {
        assert($piece instanceof OnsiteWidget);
        if ($piece->status === 'active' || WidgetCapture::query()->where('widget_id', $piece->id)->exists()) {
            $this->status->handle($piece, 'archived');

            return;
        }
        Quiz::query()->where('widget_id', $piece->id)->delete();
        $piece->delete();
    }
}
