<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Crea o cambia un tipo de contacto propio (0.11.0): nombre, ícono y sus cuatro opciones. La clave (`c_` + 10 letras)
 * se crea una vez y no cambia: es lo que guardan los contactos. Cambiar las opciones rige desde ese momento para todos
 * los contactos de ese tipo (no saca del embudo los leads que ya tenían: eso pasa al marcar a alguien). Corre con el
 * espacio de trabajo activo.
 */
final class SaveRelationshipType
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @param array{name: string, icon?: string|null, business?: bool, marketing?: bool, ai?: bool, alerts?: bool} $data */
    public function handle(string $workspaceId, array $data, ?ContactRelationshipType $type = null, ?string $userId = null): ContactRelationshipType
    {
        $name = trim(preg_replace('/\s+/u', ' ', $data['name']) ?? '');
        $sameName = ContactRelationshipType::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)]);
        if ($type !== null) {
            $sameName->whereKeyNot($type->id);
        }
        if ($sameName->exists()) {
            throw ValidationException::withMessages(['name' => __('Ya tienes un tipo con ese nombre.')]);
        }
        if ($type === null && ContactRelationshipType::query()->count() >= ContactRelationshipType::MAX) {
            throw ValidationException::withMessages(['name' => __('Puedes tener hasta :max tipos propios.', ['max' => ContactRelationshipType::MAX])]);
        }
        $values = [
            'name' => mb_substr($name, 0, 60),
            'icon' => in_array($data['icon'] ?? null, ContactRelationshipType::ICONS, true) ? $data['icon'] : 'tag',
            'is_business' => (bool) ($data['business'] ?? false),
            'marketing' => (bool) ($data['marketing'] ?? false),
            'ai_replies' => (bool) ($data['ai'] ?? false),
            'alerts' => (bool) ($data['alerts'] ?? false),
        ];
        if ($type === null) {
            $type = ContactRelationshipType::query()->create($values + [
                'workspace_id' => $workspaceId,
                'key' => ContactRelationship::CUSTOM_PREFIX.Str::lower(Str::random(10)),
                'position' => (int) ContactRelationshipType::query()->max('position') + 1,
                'created_by' => $userId,
            ]);
            $this->audit->handle('contact.relationship_type_created', $type, ['key' => $type->key] + $values, $workspaceId, null, $userId);
        } else {
            $before = $type->only(array_keys($values));
            $type->forceFill($values)->save();
            $this->audit->handle('contact.relationship_type_updated', $type, ['key' => $type->key, 'from' => $before, 'to' => $values], $workspaceId, null, $userId);
        }
        ContactRelationship::forget($workspaceId);

        return $type;
    }
}
