<?php

declare(strict_types=1);

namespace App\Domain\Onboarding\Kits\Parts;

use App\Domain\Contacts\Actions\DeleteContactField;
use App\Domain\Contacts\Actions\SaveContactField;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Onboarding\Kits\KitItem;
use App\Domain\Onboarding\Kits\KitRun;
use App\Domain\Onboarding\Kits\KitText;
use Illuminate\Database\Eloquent\Model;

/**
 * Los datos que se guardan de cada persona (0.89.0). Un dato sensible (salud) nunca lo llena la IA. Si el negocio todavía no tenía
 * datos para la IA, en el borrador del agente queda prendido «guarda los datos que le dicen»; si lo tenía apagado, sigue así.
 *
 * @extends RecordsPart<ContactField>
 */
final class FieldsPart extends RecordsPart
{
    /** El interruptor del agente que prende esta parte (`KitLedger`). */
    private const SWITCH = '_enabled';

    public function __construct(private readonly SaveContactField $save, private readonly DeleteContactField $delete) {}

    public function key(): string
    {
        return 'fields';
    }

    protected function wanted(KitRun $run): array
    {
        return array_map(fn (array $f): array => [
            'item' => self::slug($f['label']), 'title' => $f['label'], 'names' => [KitText::name($f['label'])], 'needs' => [],
            'detail' => self::detail([
                __('kits.detail.options') => $f['options'] !== null ? implode(', ', $f['options']) : null,
                __('kits.detail.fill') => $f['sensitive'] ? null : $f['ai_hint'],
                __('kits.detail.filled_by') => $f['sensitive'] ? (string) __('kits.detail.sensitive') : null,
            ]),
            'data' => $f,
        ], $run->kit->fields);
    }

    protected function existing(KitRun $run): array
    {
        return array_values(ContactField::query()->orderBy('position')->get()->all());
    }

    protected function find(string $id): ?ContactField
    {
        return ContactField::query()->find($id);
    }

    protected function names(Model $model): array
    {
        return [KitText::name($model->label)];
    }

    protected function title(Model $model): string
    {
        return $model->label;
    }

    protected function content(Model $model): mixed
    {
        return $model->only(['label', 'type', 'options', 'is_sensitive', 'ai_fill', 'ai_hint']);
    }

    protected function create(KitRun $run, array $data): ContactField
    {
        return $this->save->handle($run->workspace->id, ['label' => (string) $data['label'], 'type' => (string) $data['type'], 'options' => $data['options'],
            'sensitive' => (bool) $data['sensitive'], 'ai_fill' => (bool) $data['ai_fill'], 'ai_hint' => $data['ai_hint']], null, $run->userId);
    }

    protected function remove(KitRun $run, Model $model): bool
    {
        if (DeleteContactField::segmentsUsing($model) !== [] || Contact::query()->whereNotNull('custom_attributes->'.$model->key)->exists()) {
            return false;
        }
        $this->delete->handle($model, $run->userId);

        return true;
    }

    protected function room(KitRun $run): array
    {
        return ['left' => ContactField::MAX - ContactField::query()->count(), 'reason' => __('kits.full.fields', ['max' => ContactField::MAX])];
    }

    public function apply(KitRun $run): array
    {
        $had = ContactField::query()->where('ai_fill', true)->exists();
        $items = parent::apply($run);
        $added = array_filter($items, fn (KitItem $i): bool => $i->state === KitItem::NEW) !== [];
        if ($added && ! $had && $run->context->module('ai_agent') && ! $run->agent()->organizeRules()['fields']['enabled'] && ContactField::query()->where('ai_fill', true)->exists()) {
            $run->editAgent(function ($agent): void {
                $agent->organize = array_replace_recursive($agent->organizeRules(), ['fields' => ['enabled' => true]]);
            });
            $run->ledger->put($this->key(), self::SWITCH, 'setting', null, '');
        }

        return $items;
    }

    public function undo(KitRun $run, array $entries): array
    {
        $kept = parent::undo($run, array_values(array_filter($entries, fn (array $e): bool => $e['item'] !== self::SWITCH)));
        if (in_array(self::SWITCH, array_column($entries, 'item'), true) && ! ContactField::query()->where('ai_fill', true)->exists()) {
            $run->editAgent(function ($agent): void {
                $agent->organize = array_replace_recursive($agent->organizeRules(), ['fields' => ['enabled' => false]]);
            });
        }

        return $kept;
    }
}
