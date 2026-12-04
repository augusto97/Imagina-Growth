<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Actions\SetContactRelationship;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Qué es un contacto para el negocio (lote 0.4.2): cliente, familia o amigos, equipo o proveedor. Se marca desde la
 * bandeja, el perfil, el lead y en lote (lista de personas o una lista de números). Lo puede marcar quien atiende la
 * bandeja, trabaja los leads o edita contactos; el rol agente solo sobre los contactos que puede ver.
 */
final class RelationshipController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SetContactRelationship $set) {}

    /** PUT contacts/{contact}/relationship {relationship: customer|personal|team|supplier|null} */
    public function update(Request $request, string $contact): JsonResponse
    {
        self::authorize();
        $data = $request->validate(['relationship' => ['present', 'nullable', Rule::in(ContactRelationship::keys())]]);
        $model = ContactAccess::find($contact);
        $result = $this->set->handle($model, $data['relationship'], (string) $request->user()?->getAuthIdentifier());

        return response()->json(['id' => $model->publicId()] + $result);
    }

    /**
     * POST contacts/relationship {relationship, contact_ids?: [ct_…], phones?: [texto]} — en lote: los contactos
     * elegidos en la lista o una lista de números (de la familia, del equipo). Los números que no son contactos se
     * cuentan aparte; nunca se crea un contacto.
     */
    public function bulk(Request $request): JsonResponse
    {
        self::authorize();
        $data = $request->validate([
            'relationship' => ['present', 'nullable', Rule::in(ContactRelationship::keys())],
            'contact_ids' => ['nullable', 'array', 'max:500'],
            'contact_ids.*' => ['string', 'max:40'],
            'phones' => ['nullable', 'array', 'max:500'],
            'phones.*' => ['string', 'max:40'],
        ]);
        $ws = $this->current->get();
        $ids = array_values(array_filter(array_map(fn ($p) => PrefixedId::decode(Contact::ID_PREFIX, (string) $p), (array) ($data['contact_ids'] ?? []))));
        $bidx = [];
        $invalid = 0;
        $country = (string) $ws->setting('default_phone_country', $ws->country);
        foreach ((array) ($data['phones'] ?? []) as $raw) {
            $e164 = Phone::toE164((string) $raw, $country);
            $e164 !== null ? $bidx[] = BlindIndex::phone($ws->id, $e164) : $invalid++;
        }
        if ($ids === [] && $bidx === []) {
            return response()->json(['message' => __('Elige contactos o escribe al menos un número válido.'), 'errors' => ['phones' => [__('Elige contactos o escribe al menos un número válido.')]]], 422);
        }
        $query = Contact::query()->whereNull('merged_into_id')->where(function ($q) use ($ids, $bidx): void {
            $q->whereIn('id', $ids)->orWhereIn('phone_bidx', $bidx);
        });
        ContactAccess::scope($query);
        $contacts = $query->limit(1000)->get();
        $dismissed = 0;
        $userId = (string) $request->user()?->getAuthIdentifier();
        foreach ($contacts as $contact) {
            $dismissed += $this->set->handle($contact, $data['relationship'], $userId)['dismissed_leads'];
        }
        $found = $contacts->filter(fn (Contact $c) => in_array($c->phone_bidx, $bidx, true))->count();

        return response()->json([
            'updated' => $contacts->count(),
            'dismissed_leads' => $dismissed,
            'phones_not_found' => max(0, count(array_unique($bidx)) - $found),
            'phones_invalid' => $invalid,
        ]);
    }

    private static function authorize(): void
    {
        abort_unless(Gate::any(['ws.editContacts', 'ws.useInbox', 'ws.useLeads']), 403);
    }
}
