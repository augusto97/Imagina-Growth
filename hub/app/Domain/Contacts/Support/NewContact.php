<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Workspaces\Models\Workspace;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Crear una persona por su teléfono, su BSUID o su ID de Messenger o Instagram sin duplicarla (0.75.0). Dos mensajes de
 * alguien nuevo pueden llegar a la vez: los dos la buscan, ninguno la encuentra y los dos la crean. La identidad es única
 * por espacio de trabajo, así que gana quien la anota primero; el otro descarta la suya y usa la que ya quedó.
 */
final class NewContact
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  Closure(): (Contact|null)  $find
     */
    public static function create(Workspace $workspace, array $attributes, string $type, string $value, Closure $find): Contact
    {
        $attributes = ['workspace_id' => $workspace->id, 'lifecycle_stage' => 'lead', 'first_seen_at' => now(), 'last_seen_at' => now(), ...$attributes];
        $contact = DB::transaction(function () use ($workspace, $attributes, $type, $value): ?Contact {
            $contact = Contact::query()->create($attributes);
            $mine = ContactIdentity::query()->insertOrIgnore([
                'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $workspace->id, 'contact_id' => $contact->id,
                'type' => $type, 'value' => $value, 'first_seen_at' => now(), 'last_seen_at' => now(),
            ]);
            if ($mine === 0) {
                $contact->forceDelete();

                return null;
            }

            return $contact;
        }, 3);

        // Una identidad que quedó de alguien que ya no está no puede dejar a esta persona sin contacto.
        return $contact ?? $find() ?? Contact::query()->create($attributes);
    }
}
