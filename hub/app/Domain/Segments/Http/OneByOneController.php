<?php

declare(strict_types=1);

namespace App\Domain\Segments\Http;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\LostSales\LostSaleWriter;
use App\Domain\Inbox\Support\ChatTaken;
use App\Domain\Intelligence\Ai\Features\Reactivation\ReactivationWriter;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\Message;
use App\Domain\Segments\OneByOne\OneByOneList;
use App\Domain\Segments\OneByOne\OneByOneReach;
use App\Domain\Segments\OneByOne\OneByOneSource;
use App\Domain\Segments\OneByOne\SendOneByOne;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * «Escribirles uno por uno» (0.27.0, K4): la lista de un grupo por páginas, el mensaje sugerido de una persona (bajo
 * demanda, solo de la que se abre) y enviar a una persona. Ver todos los contactos (los grupos son de toda la base) y
 * usar la bandeja (lo que sale queda en su chat).
 */
final class OneByOneController
{
    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET one-by-one?source=sg_…&page=N */
    public function index(Request $request, OneByOneList $list): JsonResponse
    {
        $this->authorize();
        $data = $request->validate(['source' => ['required', 'string', 'max:80'], 'page' => ['nullable', 'integer', 'min:1', 'max:10000']]);
        $source = OneByOneSource::find($data['source']) ?? abort(404);

        return response()->json($list->handle($this->current->get(), $source, (int) ($data['page'] ?? 1)) + ['source' => ['key' => $source->key, 'label' => $source->label()]]);
    }

    /** POST one-by-one/suggest {source, contact}: el mensaje de reactivación para esta persona y por dónde saldría. */
    public function suggest(Request $request, ReactivationWriter $writer, LostSaleWriter $lostWriter): JsonResponse
    {
        $this->authorize();
        [$source, $contact] = $this->resolve($request->validate(['source' => ['required', 'string', 'max:80'], 'contact' => ['required', 'string', 'max:40']]));
        $ws = $this->current->get();
        $route = OneByOneReach::route($ws->id, $contact);
        $reach = ['mode' => $route['mode'], 'channel' => $route['channel'], 'reason' => $route['reason']];
        if ($route['mode'] === 'none') {
            return response()->json(['text' => null, 'source' => 'fallback', 'reason' => $route['reason'], 'reach' => $reach]);
        }
        /** @var 'text'|'template'|'email' $mode */
        $mode = $route['mode'];
        $lost = $source->lost($contact);
        $lastIn = Message::query()->where('contact_id', $contact->id)->where('direction', 'in')->latest('created_at')->value('id');
        if ($lost !== null) {
            // Una venta que se quedó (0.50.0): el mensaje según la causa y el pedido; se guarda con los dos, así un pago
            // o una causa nueva piden otro.
            $useAi = Gate::allows('ws.useAi');
            $lostKey = RedisKey::for($ws->id, 'onebyone:lost:'.sha1(implode('|', [$contact->id, $mode, $route['channel'], $lastIn, $lost['cause'], $lost['order_id'], $lost['pay_url'] ? 1 : 0])));
            $suggestion = $useAi ? Cache::get($lostKey) : null;
            if (! is_array($suggestion)) {
                $suggestion = $lostWriter->write($ws, $contact, ['cause' => (string) $lost['cause'], 'order_id' => $lost['order_id']], $mode, $useAi);
                if ($suggestion['source'] === 'ai') {
                    Cache::put($lostKey, $suggestion, now()->addHours(12));
                }
            }

            return response()->json($suggestion + ['reach' => $reach]);
        }
        if (! Gate::allows('ws.useAi')) {
            $text = ReactivationWriter::fallback(ReactivationWriter::facts($ws, $contact, $mode, null, 365));

            return response()->json(['text' => $text, 'source' => 'fallback', 'reason' => 'not_allowed', 'reach' => $reach]);
        }
        $cacheKey = RedisKey::for($ws->id, 'onebyone:suggest:'.sha1(implode('|', [$contact->id, $mode, $route['channel'], $lastIn, $contact->getAttribute('last_order_at')])));
        $suggestion = Cache::get($cacheKey);
        if (! is_array($suggestion)) {
            $written = $writer->write($ws, $contact, $mode);
            $suggestion = ['text' => $written['text'], 'source' => $written['source'], 'reason' => $written['reason']];
            // Solo se guarda lo que escribió la IA: si no estaba disponible, la próxima vez lo intenta otra vez.
            if ($written['source'] === 'ai') {
                Cache::put($cacheKey, $suggestion, now()->addHours(12));
            }
        }

        return response()->json($suggestion + ['reach' => $reach]);
    }

    /** POST one-by-one/send {source, contact, text, client_id}: a una sola persona, por el despachador. */
    public function send(Request $request, SendOneByOne $send): JsonResponse
    {
        $this->authorize();
        $data = $request->validate([
            'source' => ['required', 'string', 'max:80'], 'contact' => ['required', 'string', 'max:40'],
            'text' => ['required', 'string', 'max:1000'], 'client_id' => ['required', 'uuid'],
        ]);
        [$source, $contact] = $this->resolve($data);
        try {
            $result = $send->handle($this->current->get(), $source, $contact, $data['text'], (string) $request->user()?->getAuthIdentifier(), $data['client_id']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (ChatTaken) {
            return response()->json(['message' => __('Este chat lo atiende otra persona del equipo. Pídele que te lo asigne.')], 403);
        }
        if (in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            return response()->json($result, $result['status'] === DispatchResult::QUEUED ? 201 : 200);
        }
        if ($result['status'] === DispatchResult::DEFERRED) {
            return response()->json($result + ['message' => __('Por la hora legal del contacto, el mensaje no se puede enviar ahora. Intenta después de :at.', ['at' => (string) $result['until']])], 409);
        }

        return response()->json($result + ['message' => self::denied((string) $result['reason'], $result['channel'])], $result['reason'] === 'already_sent' ? 409 : 422);
    }

    private function authorize(): void
    {
        Gate::authorize('ws.viewAllContacts');
        Gate::authorize('ws.useInbox');
    }

    /**
     * La fuente y la persona, que debe estar en ella (si no, 404 sin decir por qué).
     *
     * @param  array<string, mixed>  $data
     * @return array{0: OneByOneSource, 1: Contact}
     */
    private function resolve(array $data): array
    {
        $source = OneByOneSource::find((string) $data['source']) ?? abort(404);
        $contact = Contact::findByPublicId((string) $data['contact']) ?? abort(404);
        abort_unless($source->has($contact), 404);

        return [$source, $contact];
    }

    private static function denied(string $reason, ?string $channel): string
    {
        return match ($reason) {
            'already_sent' => __('Ya le escribiste a esta persona desde esta lista hace poco: espera su respuesta en el chat.'),
            'no_template' => __('Pasaron más de 24 horas desde el último mensaje de esta persona y no hay una plantilla de WhatsApp de marketing aprobada para escribirle.'),
            'no_account' => __('Tu negocio todavía no tiene WhatsApp ni correo conectados: conéctalos en Conexiones para escribirle desde aquí.'),
            'no_channel', 'no_contact' => __('Esta persona no tiene WhatsApp ni correo para escribirle.'),
            'window_closed' => __('Ventana cerrada: pasaron más de 24 horas desde el último mensaje de esta persona y este canal no permite plantillas.'),
            'no_consent' => $channel === 'email'
                ? __('Esta persona no aceptó recibir mensajes comerciales por correo.')
                : __('Esta persona no aceptó mensajes de marketing por WhatsApp: espera a que vuelva a escribir para responderle.'),
            default => InboxController::denied($reason, Channel::tryFrom((string) $channel)),
        };
    }
}
