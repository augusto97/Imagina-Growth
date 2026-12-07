<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Crea o cambia un campo propio del contacto (0.24.0). La clave sale del nombre al crearlo y no cambia (los contactos y
 * los segmentos la guardan); el tipo tampoco cambia. Un campo sensible no lo llena la IA ni entra en segmentos de
 * marketing. Corre con el espacio de trabajo activo.
 */
final class SaveContactField
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /**
     * @param  array{label: string, type?: string, options?: list<string>|null, sensitive?: bool, ai_fill?: bool, ai_hint?: string|null}  $data
     */
    public function handle(string $workspaceId, array $data, ?ContactField $field = null, ?string $userId = null): ContactField
    {
        $label = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $data['label'])), 0, ContactField::LABEL_MAX);
        $type = $field->type ?? (in_array($data['type'] ?? null, ContactField::TYPES, true) ? (string) $data['type'] : 'text');
        $same = ContactField::query()->whereRaw('LOWER(label) = ?', [mb_strtolower($label)]);
        if ($field !== null) {
            $same->whereKeyNot($field->id);
        }
        if ($label === '' || $same->exists()) {
            throw ValidationException::withMessages(['label' => $label === '' ? __('Escribe el nombre del campo.') : __('Ya tienes un campo con ese nombre.')]);
        }
        if ($field === null && ContactField::query()->count() >= ContactField::MAX) {
            throw ValidationException::withMessages(['label' => __('Puedes tener hasta :max campos propios.', ['max' => ContactField::MAX])]);
        }
        $options = null;
        if ($type === 'enum') {
            $options = [];
            foreach ((array) ($data['options'] ?? []) as $o) {
                $o = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $o)), 0, ContactField::OPTION_MAX);
                if ($o !== '' && ! in_array(mb_strtolower($o), array_map('mb_strtolower', $options), true)) {
                    $options[] = $o;
                }
            }
            if (count($options) < 2 || count($options) > ContactField::OPTIONS_MAX) {
                throw ValidationException::withMessages(['options' => __('Una lista necesita entre 2 y :max opciones.', ['max' => ContactField::OPTIONS_MAX])]);
            }
        }
        $sensitive = (bool) ($data['sensitive'] ?? false);
        $hint = trim((string) ($data['ai_hint'] ?? ''));
        $values = [
            'label' => $label,
            'options' => $options,
            'is_sensitive' => $sensitive,
            // Un dato sensible (salud, religión…) nunca lo llena la IA.
            'ai_fill' => ! $sensitive && (bool) ($data['ai_fill'] ?? false),
            'ai_hint' => $hint !== '' ? mb_substr($hint, 0, ContactField::HINT_MAX) : null,
        ];
        if ($field === null) {
            $field = ContactField::query()->create($values + [
                'workspace_id' => $workspaceId, 'key' => self::freeKey($label), 'type' => $type, 'source' => 'manual',
                'position' => (int) ContactField::query()->max('position') + 1, 'created_by' => $userId,
            ]);
            $this->audit->handle('contact.field_created', $field, ['key' => $field->key, 'type' => $type] + $values, $workspaceId, null, $userId);
        } else {
            $before = $field->only(array_keys($values));
            $field->forceFill($values)->save();
            $this->audit->handle('contact.field_updated', $field, ['key' => $field->key, 'from' => $before, 'to' => $values], $workspaceId, null, $userId);
        }

        return $field;
    }

    /** La clave del nombre: minúsculas sin tildes, con guion bajo, y un número si ya está tomada. */
    public static function freeKey(string $label): string
    {
        $base = (string) Str::of(Str::ascii($label))->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->limit(36, '');
        $base = trim($base, '_');
        if ($base === '' || preg_match('/^[a-z]/', $base) !== 1) {
            $base = 'campo'.($base !== '' ? '_'.$base : '');
        }
        $taken = ContactField::query()->where('key', 'like', $base.'%')->pluck('key')->all();
        $key = $base;
        for ($i = 2; in_array($key, $taken, true); $i++) {
            $key = $base.'_'.$i;
        }

        return mb_substr($key, 0, 40);
    }
}
