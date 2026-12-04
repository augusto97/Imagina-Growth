<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Actions\DeleteRelationshipType;
use App\Domain\Contacts\Actions\SaveRelationshipType;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Los tipos de contacto de «¿Quién es?» (0.11.0): los de fábrica y los propios con sus opciones y cuántos contactos
 * tienen cada uno. Ver: quien marca contactos (personas, bandeja o leads); crear, cambiar y borrar: dueño y
 * administración (`ws.manageWorkspace`).
 */
final class RelationshipTypeController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET contacts/relationship-types */
    public function index(): JsonResponse
    {
        abort_unless(Gate::any(['ws.editContacts', 'ws.useInbox', 'ws.useLeads', 'ws.viewAllContacts', 'ws.viewAssignedContacts']), 403);
        $counts = Contact::query()->whereNotNull('relationship')->whereNull('merged_into_id')
            ->groupBy('relationship')->selectRaw('relationship, COUNT(*) AS n')->pluck('n', 'relationship');
        $data = [];
        foreach (ContactRelationship::VALUES as $key) {
            $data[] = ['key' => $key, 'builtin' => true, 'name' => null, 'icon' => null] + ContactRelationship::flags($key) + ['contacts' => (int) ($counts[$key] ?? 0)];
        }
        foreach (ContactRelationshipType::query()->orderBy('position')->orderBy('created_at')->get() as $type) {
            $data[] = $this->present($type) + ['contacts' => (int) ($counts[$type->key] ?? 0)];
        }

        return response()->json(['data' => $data, 'can_manage' => Gate::allows('ws.manageWorkspace'), 'max' => ContactRelationshipType::MAX, 'icons' => ContactRelationshipType::ICONS]);
    }

    /** POST contacts/relationship-types {name, icon, business, marketing, ai, alerts} */
    public function store(Request $request, SaveRelationshipType $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $type = $save->handle($this->current->id(), $this->validated($request), null, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->present($type) + ['contacts' => 0], 201);
    }

    /** PATCH contacts/relationship-types/{key} */
    public function update(Request $request, string $key, SaveRelationshipType $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $type = $this->find($key);
        $type = $save->handle($this->current->id(), $this->validated($request), $type, (string) $request->user()?->getAuthIdentifier());

        return response()->json($this->present($type) + ['contacts' => Contact::query()->where('relationship', $type->key)->count()]);
    }

    /** DELETE contacts/relationship-types/{key} */
    public function destroy(Request $request, string $key, DeleteRelationshipType $delete): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $released = $delete->handle($this->find($key), (string) $request->user()?->getAuthIdentifier());

        return response()->json(['released' => $released]);
    }

    /** @return array{name: string, icon: string|null, business: bool, marketing: bool, ai: bool, alerts: bool} */
    private function validated(Request $request): array
    {
        /** @var array{name: string, icon: string|null, business: bool, marketing: bool, ai: bool, alerts: bool} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:60'],
            'icon' => ['nullable', 'string', Rule::in(ContactRelationshipType::ICONS)],
            'business' => ['required', 'boolean'],
            'marketing' => ['required', 'boolean'],
            'ai' => ['required', 'boolean'],
            'alerts' => ['required', 'boolean'],
        ]);

        return $data;
    }

    private function find(string $key): ContactRelationshipType
    {
        return ContactRelationshipType::query()->where('key', $key)->first() ?? abort(404);
    }

    /** @return array<string, mixed> */
    private function present(ContactRelationshipType $type): array
    {
        return ['key' => $type->key, 'builtin' => false, 'name' => $type->name, 'icon' => $type->icon,
            'business' => $type->is_business, 'marketing' => $type->marketing, 'ai' => $type->ai_replies, 'alerts' => $type->alerts];
    }
}
