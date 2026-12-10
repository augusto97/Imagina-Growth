<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Actions\AddContactManually;
use App\Domain\Contacts\Models\Contact;
use App\Support\Phone\Phone;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST contacts — agregar una persona a mano (K1, modulos.md M03): desde Personas («Nueva persona»), «Nueva cita» y
 * «Nuevo lead». Lo puede hacer quien edita contactos o quien usa los leads (también el agente, que después ve a las
 * personas que agregó). Si ya existía alguien con ese WhatsApp o correo, se une con esa persona; a quien no ve todos
 * los contactos no se le devuelven los datos que ya tenía.
 */
final class ManualContactController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    public function store(Request $request, AddContactManually $add): JsonResponse
    {
        if (! Gate::any(['ws.editContacts', 'ws.useLeads'])) {
            abort(403);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40', 'required_without:email'],
            'email' => ['nullable', 'email:rfc', 'max:190', 'required_without:phone'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*.channel' => ['required', 'string', Rule::in(AddContactManually::CHANNELS)],
            'permissions.*.how' => ['required', 'string', Rule::in(AddContactManually::HOW)],
            'permissions.*.note' => ['nullable', 'string', 'max:500'],
        ]);
        $workspace = $this->current->get();
        $phone = isset($data['phone']) && trim((string) $data['phone']) !== '' ? (string) $data['phone'] : null;
        if ($phone !== null && Phone::toE164($phone, (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO')) === null) {
            throw ValidationException::withMessages(['phone' => __('Escribe el WhatsApp con el indicativo del país, por ejemplo +57 300 123 4567.')]);
        }
        $permissions = [];
        foreach ($data['permissions'] ?? [] as $p) {
            $permissions[(string) $p['channel']] = ['how' => (string) $p['how'], 'note' => $p['note'] ?? null];
        }
        $userId = $request->user()?->getAuthIdentifier();
        $result = $add->handle($workspace, (string) $data['name'], $phone, $data['email'] ?? null, $permissions,
            $userId !== null ? (string) $userId : null, Gate::allows('ws.manageWorkspace'));
        /** @var Contact $contact */
        $contact = $result['contact'];
        $sees = $result['created'] || Gate::allows('ws.viewAllContacts');

        return response()->json([
            'id' => $contact->publicId(),
            'name' => $sees ? ($contact->displayName() !== '' ? $contact->displayName() : (string) $data['name']) : (string) $data['name'],
            'email' => $sees ? ContactAccess::email($contact->email) : null,
            'phone' => $sees ? ContactAccess::phone($contact->phone) : null,
            'created' => $result['created'],
            'consents' => $result['consents'],
            'skipped' => $result['skipped'],
        ], $result['created'] ? 201 : 200);
    }
}
