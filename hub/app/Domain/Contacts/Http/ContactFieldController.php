<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Http;

use App\Domain\Contacts\Actions\DeleteContactField;
use App\Domain\Contacts\Actions\SaveContactField;
use App\Domain\Contacts\Models\ContactField;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Los campos propios del contacto (0.24.0): talla, barrio, mascota… con su tipo y si los llena el agente con IA. Ver:
 * quien ve contactos o atiende la bandeja; crear, cambiar y borrar: dueño y administración o quien configura la bandeja
 * y el agente.
 */
final class ContactFieldController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET contacts/fields */
    public function index(): JsonResponse
    {
        abort_unless(Gate::any(['ws.editContacts', 'ws.useInbox', 'ws.manageInbox', 'ws.viewAllContacts', 'ws.viewAssignedContacts']), 403);

        return response()->json([
            'data' => ContactField::query()->orderBy('position')->orderBy('label')->get()->map(fn (ContactField $f) => self::present($f))->values(),
            'can_manage' => self::canManage(), 'max' => ContactField::MAX, 'types' => ContactField::TYPES,
        ]);
    }

    /** POST contacts/fields {label, type, options?, sensitive, ai_fill, ai_hint?} */
    public function store(Request $request, SaveContactField $save): JsonResponse
    {
        abort_unless(self::canManage(), 403);
        $data = $this->validated($request, true);
        $field = $save->handle($this->current->id(), $data, null, (string) $request->user()?->getAuthIdentifier());

        return response()->json(self::present($field), 201);
    }

    /** PATCH contacts/fields/{id} (el tipo y la clave no cambian) */
    public function update(Request $request, string $id, SaveContactField $save): JsonResponse
    {
        abort_unless(self::canManage(), 403);
        $field = $this->find($id);
        $field = $save->handle($this->current->id(), $this->validated($request, false), $field, (string) $request->user()?->getAuthIdentifier());

        return response()->json(self::present($field));
    }

    /** DELETE contacts/fields/{id} */
    public function destroy(Request $request, string $id, DeleteContactField $delete): JsonResponse
    {
        abort_unless(self::canManage(), 403);
        $delete->handle($this->find($id), (string) $request->user()?->getAuthIdentifier());

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    public static function present(ContactField $f): array
    {
        return ['id' => $f->publicId(), 'key' => $f->key, 'label' => $f->label, 'type' => $f->type, 'options' => $f->type === 'enum' ? $f->optionList() : null,
            'sensitive' => $f->is_sensitive, 'ai_fill' => $f->fillableByAi(), 'ai_hint' => $f->ai_hint];
    }

    private static function canManage(): bool
    {
        return Gate::any(['ws.manageWorkspace', 'ws.manageInbox']);
    }

    /** @return array{label: string, type?: string, options?: list<string>|null, sensitive?: bool, ai_fill?: bool, ai_hint?: string|null} */
    private function validated(Request $request, bool $creating): array
    {
        /** @var array{label: string, type?: string, options?: list<string>|null, sensitive?: bool, ai_fill?: bool, ai_hint?: string|null} $data */
        $data = $request->validate([
            'label' => ['required', 'string', 'max:'.ContactField::LABEL_MAX],
            'type' => [$creating ? 'required' : 'sometimes', Rule::in(ContactField::TYPES)],
            'options' => ['sometimes', 'nullable', 'array', 'max:'.ContactField::OPTIONS_MAX],
            'options.*' => ['string', 'max:'.ContactField::OPTION_MAX],
            'sensitive' => ['sometimes', 'boolean'],
            'ai_fill' => ['sometimes', 'boolean'],
            'ai_hint' => ['sometimes', 'nullable', 'string', 'max:'.ContactField::HINT_MAX],
        ], [], ['label' => __('el nombre del campo'), 'options' => __('las opciones'), 'ai_hint' => __('qué guardar aquí')]);

        return $data;
    }

    private function find(string $id): ContactField
    {
        return ContactField::findByPublicId($id) ?? abort(404);
    }
}
