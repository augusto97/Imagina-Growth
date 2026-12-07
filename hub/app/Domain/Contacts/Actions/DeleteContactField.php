<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Actions;

use App\Domain\Contacts\Models\ContactField;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Borra un campo propio del contacto (0.24.0). Lo que ya tenían los contactos queda en su perfil como dato suelto (no se
 * pierde); la IA deja de llenarlo. Si un grupo de clientes lo usa, no se borra: primero hay que quitarlo de ahí. Corre
 * con el espacio de trabajo activo.
 */
final class DeleteContactField
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    public function handle(ContactField $field, ?string $userId = null): void
    {
        $segments = self::segmentsUsing($field);
        if ($segments !== []) {
            throw ValidationException::withMessages(['field' => trans_choice('{1} Lo usa el grupo de clientes «:names»: quítalo de ahí primero.|[2,*] Lo usan los grupos de clientes :names: quítalo de ahí primero.',
                count($segments), ['names' => implode(', ', array_map(fn (string $n) => '«'.$n.'»', array_slice($segments, 0, 3)))])]);
        }
        $field->delete();
        $this->audit->handle('contact.field_deleted', $field, ['key' => $field->key, 'label' => $field->label], $field->workspace_id, null, $userId);
    }

    /** @return list<string> los nombres de los grupos de clientes que usan el campo */
    public static function segmentsUsing(ContactField $field): array
    {
        return array_values(array_map('strval', DB::table('segments')->where('workspace_id', $field->workspace_id)->whereNull('deleted_at')
            ->where('definition', 'like', '%"custom.'.str_replace(['%', '_'], ['\\%', '\\_'], $field->key).'"%')
            ->orderBy('name')->pluck('name')->all()));
    }
}
