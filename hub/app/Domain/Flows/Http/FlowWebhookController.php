<?php

declare(strict_types=1);

namespace App\Domain\Flows\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Flows\Actions\EnrollContacts;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Support\EventProps;
use App\Domain\Flows\Support\FlowSecrets;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /webhooks/flows/{token}` con `{email | phone | contact_id, data?}`:
 * hace entrar a un contacto que ya existe a un flujo con disparador de webhook.
 * No crea contactos (eso es la API pública, Fase 5); `data` llega a las
 * plantillas sin datos personales.
 *
 * 0.67.0 (auditoría C15): con el token bueno la respuesta es siempre `202 {"ok":true}`, exista o no el contacto y entre
 * o no al flujo: ya no sirve para averiguar si un correo o un teléfono es cliente del negocio. Un token malo responde 404
 * y cuenta por red (`WebhookGuard`); los buenos tienen tope por flujo (`igr-hooks.per_minute.flows`). El token se
 * regenera desde el constructor (`FlowSecrets`).
 */
final class FlowWebhookController
{
    public function __invoke(Request $request, string $token, CurrentWorkspace $current, EnrollContacts $enroll): Response
    {
        $flow = FlowSecrets::flowFor($token);
        if (! $flow instanceof Flow || ($flow->trigger['type'] ?? null) !== 'webhook') {
            return WebhookGuard::reject($request, 'flows', response()->json(['ok' => false, 'error' => ['code' => 'not_found']], 404));
        }
        if (($limited = WebhookGuard::overAccount($request, 'flows', (string) $flow->id)) !== null) {
            return $limited;
        }
        $workspace = Workspace::query()->findOrFail($flow->workspace_id);
        $data = $request->validate([
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'],
            'contact_id' => ['nullable', 'string', 'max:40'],
            'data' => ['nullable', 'array'],
        ]);

        return $current->run($workspace, function () use ($flow, $workspace, $data, $enroll) {
            if (! $flow->isActive()) {
                return response()->json(['ok' => false, 'error' => ['code' => 'flow_inactive']], 409);
            }
            $contact = null;
            if (isset($data['contact_id'])) {
                $contact = Contact::query()->find(PrefixedId::decode(Contact::ID_PREFIX, (string) $data['contact_id']) ?? '-');
            } elseif (isset($data['email'])) {
                $contact = Contact::query()->where('email_bidx', BlindIndex::email($workspace->id, (string) $data['email']))->first();
            } elseif (isset($data['phone'])) {
                $e164 = Phone::toE164((string) $data['phone'], $workspace->country ?: 'CO');
                $contact = $e164 === null ? null : Contact::query()->where('phone_bidx', BlindIndex::phone($workspace->id, $e164))->first();
            }
            if ($contact !== null) {
                $enroll->handle($flow, [$contact->id], 'webhook', EventProps::sanitize((array) ($data['data'] ?? [])));
            }

            return response()->json(['ok' => true], 202);
        });
    }
}
