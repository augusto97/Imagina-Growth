<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Models\ContactNotDuplicate;
use App\Domain\Contacts\Queries\ContactList;
use App\Domain\Contacts\Queries\PossibleDuplicates;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Posibles duplicados en el perfil (0.33.0, revisión de módulos K15, modulos.md M03): quién puede ser la misma
 * persona, con «Fusionar» (el `POST contacts/{id}/merge` de siempre) y «No es la misma persona». Solo para quien
 * puede fusionar.
 */
final class DuplicateController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET contacts/{contact}/duplicates */
    public function index(string $contact): JsonResponse
    {
        Gate::authorize('ws.mergeContacts');
        $model = ContactAccess::find($contact);
        $workspace = $this->current->get();
        $found = PossibleDuplicates::for($workspace, $model);
        $rows = ContactList::rows($workspace, $found->map(fn (array $f) => $f['contact']));
        $sameCity = $found->mapWithKeys(fn (array $f) => [$f['contact']->publicId() => $f['same_city']]);
        foreach ($rows as $i => $row) {
            $rows[$i]['same_city'] = (bool) ($sameCity[$row['id']] ?? false);
        }

        return response()->json(['data' => $rows]);
    }

    /** POST contacts/{contact}/duplicates/dismiss {other_id} — «No es la misma persona». */
    public function dismiss(Request $request, string $contact, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.mergeContacts');
        $model = ContactAccess::find($contact);
        $data = $request->validate(['other_id' => ['required', 'string', 'max:40']]);
        $other = ContactAccess::find((string) $data['other_id']);
        if ($other->id === $model->id) {
            throw ValidationException::withMessages(['other_id' => __('Elige a otra persona.')]);
        }
        [$a, $b] = ContactNotDuplicate::pair($model->id, $other->id);
        $pair = ContactNotDuplicate::query()->firstOrCreate(['contact_id' => $a, 'other_id' => $b], ['user_id' => auth()->id()]);
        if ($pair->wasRecentlyCreated) {
            $audit->handle('contact.not_duplicate', $model, ['other' => $other->publicId()], $this->current->get()->id, null, (string) auth()->id());
        }

        return response()->json(['ok' => true]);
    }
}
