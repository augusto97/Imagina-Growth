<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Tools;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Http\RequirePlanModule;
use App\Domain\Contacts\Actions\AddContactManually;
use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Mcp\Leads\LeadCards;
use App\Domain\Mcp\Leads\McpLeads;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Actions\AddLead;
use App\Domain\Services\Leads\Actions\AddLeadNote;
use App\Domain\Services\Leads\Actions\EditLead;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** «Agregar al embudo» del panel: la persona nunca queda repetida ni con permiso para recibir promociones. */
#[Title('Crear un lead')]
#[Description('Agrega a alguien al embudo de leads: una persona nueva, con su nombre y su WhatsApp o correo, o una que ya está en los clientes (contact_id). Si ya tenía un lead abierto se actualiza ese, y la respuesta lo dice. No le da permiso de promociones. Corren las automatizaciones que el negocio tenga para un lead nuevo, que pueden escribirle a la persona.')]
#[IsReadOnly(false)]
#[IsDestructive]
#[IsOpenWorld]
final class CreateLeadTool extends Tool
{
    protected string $name = 'create_lead';

    public function handle(Request $request, Entitlements $entitlements, AddContactManually $people, AddLead $add, EditLead $edit, AddLeadNote $note): Response
    {
        if (($denied = McpContext::deny('leads:write')) !== null) {
            return $denied;
        }
        $data = $request->validate([
            'contact_id' => ['nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:160', 'required_without:contact_id'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'service' => ['nullable', 'string', 'max:160'],
            'value' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'funnel' => ['nullable', 'string', 'max:120'],
            'stage' => ['nullable', 'string', 'max:80'],
            'owner' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:'.AddLeadNote::MAX],
        ]);
        $workspace = McpContext::workspace();
        if (! $entitlements->allows($workspace, 'services')) {
            return Response::error(RequirePlanModule::message('services'));
        }
        // Todo se comprueba antes de guardar algo.
        $who = McpLeads::viewer();
        $stage = null;
        $funnel = filled($data['funnel'] ?? null) ? McpLeads::funnel($data['funnel']) : null;
        if (filled($data['stage'] ?? null)) {
            $funnel ??= Pipelines::forNew($workspace->id, 'manual', $data['service'] ?? null);
            $stage = McpLeads::stage($funnel, $data['stage']);
            if ($funnel->kindOf($stage) !== 'open') {
                McpLeads::fail('stage', __('Un lead nuevo empieza en una etapa abierta. Créalo sin etapa y después pásalo con update_lead.'));
            }
        }
        $owner = filled($data['owner'] ?? null) ? McpLeads::member($who, $data['owner']) : null;
        if ($owner !== null && ! $who->seesAll && $owner->id !== $who->userId) {
            McpLeads::fail('owner', __('Solo un dueño, administrador o mercadeo puede reasignar leads.'));
        }
        $contact = $this->contact($data, $who, $people);
        $known = Lead::query()->where('contact_id', $contact->id)->pluck('id')->all();
        $added = $add->handle($workspace, $who, $contact, $data['service'] ?? null, isset($data['value']) ? (string) $data['value'] : null, $funnel, $stage);
        if ($added === null) {
            return Response::error(RequirePlanModule::message('services'));
        }
        $lead = $added['lead'];
        if ($owner !== null && $owner->id !== $lead->owner_id) {
            $edit->handle($workspace, $who, $lead, ['owner_id' => $owner->publicId()]);
        }
        if (filled($data['note'] ?? null)) {
            $note->handle($who, $lead, $data['note']);
        }
        $created = ! in_array($lead->id, $known, true);

        return McpLeads::json([
            'created' => $created,
            'already_open' => $added['already_open'],
            'message' => match (true) {
                $created => null,
                $added['already_open'] => __('Ya tenía un lead abierto: se actualizó ese.'),
                default => __('Tenía un lead perdido hace poco: se volvió a abrir.'),
            },
            'lead' => LeadCards::rows($who, [$lead->refresh()])[0],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function contact(array $data, LeadViewer $who, AddContactManually $people): Contact
    {
        $workspace = McpContext::workspace();
        $visible = function (string $id) use ($who): ?Contact {
            $query = Contact::query()->whereKey($id);
            ContactAccess::scopeFor($query, $who->seesAll, $who->userId);

            return $query->first();
        };
        if (filled($data['contact_id'] ?? null)) {
            return $visible(PrefixedId::decode(Contact::ID_PREFIX, trim((string) $data['contact_id'])) ?? '-')
                ?? McpLeads::fail('contact_id', __('No encontramos a esa persona entre los clientes que puedes ver.'));
        }
        [$phone, $email] = [trim((string) ($data['phone'] ?? '')), trim((string) ($data['email'] ?? ''))];
        if ($phone === '' && $email === '') {
            McpLeads::fail('phone', __('Falta su WhatsApp o su correo: con uno de los dos se reconoce a la persona si ya es cliente.'));
        }
        if ($phone !== '' && Phone::toE164($phone, (string) ($workspace->setting('default_phone_country', $workspace->country) ?? 'CO')) === null) {
            McpLeads::fail('phone', __('Escribe el WhatsApp con el indicativo del país, por ejemplo +57 300 123 4567.'));
        }
        $result = $people->handle($workspace, (string) $data['name'], $phone !== '' ? $phone : null, $email !== '' ? $email : null, [], $who->userId, false);

        // Ya existía y es de otra persona del equipo: no se le muestra nada de ella.
        return $result['created'] ? $result['contact'] : ($visible($result['contact']->id)
            ?? McpLeads::fail('phone', __('Esa persona ya está entre los clientes del negocio y no la llevas tú. Pídele a un administrador que te la pase.')));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->max(160)->description('El nombre de la persona, si es nueva.'),
            'phone' => $schema->string()->description('Su WhatsApp, con el indicativo del país si no es del país del negocio.'),
            'email' => $schema->string()->description('Su correo.'),
            'contact_id' => $schema->string()->description('En vez del nombre y el teléfono: el id de una persona que ya está en los clientes (ct_…).'),
            'service' => $schema->string()->max(160)->description('Lo que le interesa, con las palabras del negocio.'),
            'value' => $schema->number()->description('De cuánto sería la venta, en la moneda del negocio.'),
            'stage' => $schema->string()->description('La etapa abierta donde empieza, por su nombre. Sin ella, la primera.'),
            'funnel' => $schema->string()->description('El embudo, por su nombre o su id. Sin él, el que le toca según las reglas del negocio.'),
            'owner' => $schema->string()->description('Quién lo lleva: me, su nombre o su id (usr_…). Sin él, según el reparto del negocio.'),
            'note' => $schema->string()->max(AddLeadNote::MAX)->description('Una nota para el equipo.'),
        ];
    }
}
