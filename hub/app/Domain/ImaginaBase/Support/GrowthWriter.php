<?php

declare(strict_types=1);

namespace App\Domain\ImaginaBase\Support;

use App\Domain\Contacts\Actions\AddContactManually;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Segments\Support\SegmentSignals;
use App\Domain\Services\Leads\Actions\ChangeLeadStage;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Services\Leads\Support\LeadMoney;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * **Lo** que un cambio en Base puede escribir en Growth (0.64.0): solo los datos de ida y vuelta de `GrowthFields`
 * (`both`), con las mismas reglas que el panel (largo, fechas pasadas, etiquetas, campos propios con su tipo, etapas que
 * existen en el embudo del lead). Lo que no pasa las reglas no se escribe y vuelve en `rejected`: el envío siguiente
 * deja en Base el valor de Growth.
 */
final class GrowthWriter
{
    public const ACTOR = 'imagina_base';

    public const TAGS_MAX = 50;

    public const TAG_MAX = 40;

    public function __construct(private readonly RecordAuditLog $audit, private readonly ChangeLeadStage $stages) {}

    /**
     * @param  array<string, mixed>  $values  valor de Growth por clave del catálogo (`ValueCodec::fromBase`)
     * @return array{applied: list<string>, rejected: list<string>}
     */
    public function contact(Contact $contact, array $values): array
    {
        $applied = [];
        $rejected = [];
        $attributes = (array) $contact->getAttribute('custom_attributes');
        foreach ($values as $key => $value) {
            switch (true) {
                case $key === 'name':
                    [$first, $last] = AddContactManually::splitName(is_string($value) ? $value : null);
                    $this->set($contact, 'first_name', self::short($first, 120));
                    $this->set($contact, 'last_name', self::short($last, 120));
                    $applied[] = $key;
                    break;
                case in_array($key, ['first_name', 'last_name', 'city'], true):
                    $this->set($contact, $key, self::short(is_scalar($value) ? (string) $value : null, 120));
                    $applied[] = $key;
                    break;
                case $key === 'birthday':
                    if ($value !== null && (! is_string($value) || $value >= now()->format('Y-m-d'))) {
                        $rejected[] = $key;
                        break;
                    }
                    $current = $contact->getAttribute('birthday');
                    if (($current instanceof CarbonInterface ? $current->format('Y-m-d') : null) !== $value) {
                        $contact->setAttribute('birthday', $value);
                    }
                    $applied[] = $key;
                    break;
                case $key === 'tags':
                    $tags = array_values(array_unique(array_filter(array_map(fn ($t) => trim(mb_substr((string) $t, 0, self::TAG_MAX)), (array) $value), fn ($t) => $t !== '')));
                    if (count($tags) > self::TAGS_MAX) {
                        $rejected[] = $key;
                        break;
                    }
                    if ($tags !== array_values((array) $contact->getAttribute('tags'))) {
                        $contact->setAttribute('tags', $tags);
                    }
                    $applied[] = $key;
                    break;
                case str_starts_with($key, GrowthFields::CUSTOM_PREFIX):
                    $field = ContactField::query()->where('key', substr($key, strlen(GrowthFields::CUSTOM_PREFIX)))->where('is_sensitive', false)->first();
                    $check = $field !== null ? ContactFieldValues::normalize($field, is_bool($value) ? ($value ? '1' : '0') : $value) : ['ok' => false];
                    if ($field === null || ! $check['ok']) {
                        $rejected[] = $key;
                        break;
                    }
                    if ($check['value'] === null) {
                        unset($attributes[$field->key]);
                    } else {
                        $attributes[$field->key] = $check['value'];
                    }
                    $applied[] = $key;
                    break;
                default:
                    $rejected[] = $key;
            }
        }
        if ($attributes !== (array) $contact->getAttribute('custom_attributes')) {
            $contact->setAttribute('custom_attributes', $attributes === [] ? null : $attributes);
        }
        if ($contact->isDirty('first_name') || $contact->isDirty('last_name')) {
            $contact->setAttribute('name_source', null);
            $contact->setAttribute('name_prefix_bidx', IdentityResolver::namePrefixes($contact->workspace_id, ($contact->first_name ?? '').' '.($contact->last_name ?? '')));
        }
        $dirty = array_values(array_diff(array_keys($contact->getDirty()), ['name_source', 'name_prefix_bidx', 'first_name_bidx', 'last_name_bidx']));
        if ($dirty !== []) {
            $contact->save();
            $this->audit->handle('contact.updated', $contact, ['fields' => $dirty, 'via' => self::ACTOR], $contact->workspace_id);
            SegmentSignals::profileChanged($contact->workspace_id, $contact->id);
        }

        return ['applied' => $applied, 'rejected' => $rejected];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array{applied: list<string>, rejected: list<string>}
     */
    public function lead(Workspace $workspace, Lead $lead, array $values): array
    {
        $applied = [];
        $rejected = [];
        if (array_key_exists('stage', $values)) {
            $key = self::stageKey($lead, $values['stage']);
            if ($key === null) {
                $rejected[] = 'stage';
            } else {
                if ($key !== $lead->stage) {
                    try {
                        $lead = $this->stages->handle($workspace, $lead, $key, 'api', self::ACTOR);
                    } catch (Throwable) {
                        $rejected[] = 'stage';
                    }
                }
                if (! in_array('stage', $rejected, true)) {
                    $applied[] = 'stage';
                }
            }
            unset($values['stage']);
        }
        $lead->refresh();
        foreach ($values as $key => $value) {
            switch ($key) {
                case 'service':
                case 'next_step':
                    $lead->{$key} = self::short(is_scalar($value) ? (string) $value : null, $key === 'service' ? 160 : 255);
                    $applied[] = $key;
                    break;
                case 'value':
                    if ($value !== null && (! is_numeric($value) || (float) $value < 0 || (float) $value > 999999999999)) {
                        $rejected[] = $key;
                        break;
                    }
                    $money = $value !== null ? number_format((float) $value, 2, '.', '') : null;
                    if (LeadMoney::paidOver($lead, $money) !== null) {
                        $rejected[] = $key; // ya pagó más que eso (0.85.0)
                        break;
                    }
                    if ($money !== $lead->value_ws) {
                        LeadActivity::log($lead, 'value', self::ACTOR, ['value' => $money]);
                        $lead->value_ws = $money;
                    }
                    $applied[] = $key;
                    break;
                case 'next_step_at':
                    $lead->next_step_at = $value instanceof CarbonInterface ? Carbon::instance($value) : null;
                    $applied[] = $key;
                    break;
                default:
                    $rejected[] = $key;
            }
        }
        if ($lead->isDirty()) {
            $lead->save();
        }

        return ['applied' => $applied, 'rejected' => $rejected];
    }

    /** La etapa del embudo del lead que corresponde a una palabra de Base (por su nombre o su clave), o null. */
    public static function stageKey(Lead $lead, mixed $word): ?string
    {
        $wanted = is_scalar($word) ? GrowthFields::slug((string) $word) : '';
        if ($wanted === '') {
            return null;
        }
        foreach ((array) Pipelines::for($lead)->stages as $stage) {
            if (GrowthFields::slug((string) ($stage['label'] ?? '')) === $wanted || GrowthFields::slug((string) ($stage['key'] ?? '')) === $wanted) {
                return (string) $stage['key'];
            }
        }

        return null;
    }

    private function set(Contact $contact, string $attribute, ?string $value): void
    {
        if (($contact->{$attribute} ?? null) !== $value) {
            $contact->{$attribute} = $value;
        }
    }

    private static function short(?string $value, int $max): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', (string) $value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
