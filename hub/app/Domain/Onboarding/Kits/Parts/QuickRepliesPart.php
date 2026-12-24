<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Inbox\Actions\SaveQuickReply;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use Illuminate\Database\Eloquent\Model;

/**
 * Las respuestas rápidas del equipo (0.89.0): las manda una persona, nunca la app. Una que lleva un dato espera a tenerlo.
 *
 * @extends RecordsPart<QuickReply>
 */
final class QuickRepliesPart extends RecordsPart
{
    public function __construct(private readonly SaveQuickReply $save) {}

    public function key(): string
    {
        return 'quick_replies';
    }

    public function module(): string
    {
        return 'inbox';
    }

    protected function wanted(KitRun $run): array
    {
        return array_map(fn (array $q): array => [
            'item' => $q['shortcut'], 'title' => $q['title'], 'names' => ['/'.$q['shortcut'], KitText::name($q['title'])], 'needs' => KitText::blanksIn($q['body']),
            'detail' => self::detail(['/'.$q['shortcut'] => $q['body']]), 'data' => $q,
        ], $run->kit->quickReplies);
    }

    protected function existing(KitRun $run): array
    {
        return array_values(QuickReply::query()->orderBy('id')->get()->all());
    }

    protected function find(string $id): ?QuickReply
    {
        return QuickReply::query()->find($id);
    }

    protected function names(Model $model): array
    {
        return ['/'.$model->shortcut, KitText::name($model->title)];
    }

    protected function title(Model $model): string
    {
        return $model->title;
    }

    protected function content(Model $model): mixed
    {
        return $model->only(['shortcut', 'title', 'body', 'location', 'attachment']);
    }

    protected function create(KitRun $run, array $data): QuickReply
    {
        return $this->save->save($run->workspace, null, $this->data($run, $data), (string) $run->userId);
    }

    protected function upToDate(KitRun $run, Model $model, array $data): bool
    {
        return $model->body === $this->data($run, $data)['body'];
    }

    protected function update(KitRun $run, Model $model, array $data): void
    {
        $this->save->save($run->workspace, $model, $this->data($run, $data), (string) $run->userId);
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        $this->save->delete($run->workspace, $model);

        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{shortcut: string, title: string, body: string, location: null}
     */
    private function data(KitRun $run, array $data): array
    {
        return ['shortcut' => (string) $data['shortcut'], 'title' => (string) $data['title'], 'body' => $run->text((string) $data['body']), 'location' => null];
    }
}
