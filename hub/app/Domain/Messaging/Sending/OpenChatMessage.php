<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Sending;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Messaging\Support\ConversationWindow;
use App\Domain\Messaging\Support\LinkRewriter;
use App\Domain\Messaging\Support\WaTemplateChat;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * «Con el chat abierto, como mensaje del chat» (0.94.0, docs/diseno/reglas-y-ritmo.md §7): el WhatsApp de una automatización con esa opción
 * sale con el mismo texto y los mismos botones, sin pasar por la plantilla, si la persona escribió en las últimas 24 horas. Llega igual y Meta
 * lo cobra como un mensaje del chat.
 *
 * Se decide cuando ya va a salir (`SendMessageJob`), no al armarlo: si el chat se cerró mientras esperaba, sale la plantilla; si se abrió, el
 * mensaje del chat. Lo que no cabe (`WaTemplateChat`) sale como plantilla. Sigue siendo lo que era: `kind` no cambia, así que el consentimiento,
 * el horario, la frecuencia y los resultados son los mismos. Solo cambian el costo y lo que queda guardado: el texto que recibió la persona.
 *
 * Es el mismo mensaje y sale una vez: si Meta no lo recibe como mensaje del chat, vuelve a la fila como plantilla y ya no se intenta de otra
 * forma (`backToTemplate`).
 */
final class OpenChatMessage
{
    /** El chat tiene que seguir abierto dentro de estos minutos: el reloj de Meta puede ir un poco adelante. */
    public const MARGIN_MINUTES = 5;

    /** Meta: pasaron más de 24 horas desde el último mensaje de la persona. */
    public const CLOSED = '131047';

    public function __construct(private readonly DriverRegistry $drivers) {}

    /** Lo deja como le toca salir ahora. */
    public function decide(Message $message, ChannelAccount $account, ?Contact $contact): void
    {
        $wanted = (($message->payload ?? [])['chat_when_open'] ?? false) === true;
        if (! $wanted && ! $message->as_chat) {
            return;
        }
        $open = $wanted && $contact !== null && $this->drivers->capabilitiesOf($account)->official
            && ConversationWindow::forContact($message->workspace_id, $contact->id, $account, CarbonImmutable::now()->addMinutes(self::MARGIN_MINUTES)) === ConversationWindow::OPEN;
        if (! $open && $message->as_chat) {
            $this->asTemplate($message, $account, $contact);
        } elseif ($open && ! $message->as_chat) {
            try {
                $this->asChat($message, $account, $contact);
            } catch (Throwable $e) {
                report($e); // la plantilla sigue lista
            }
        }
    }

    /**
     * Meta no lo recibió como mensaje del chat: vuelve a la fila como plantilla. Devuelve si lo hizo; quien llama encola el trabajo.
     * `$accepted`: Meta lo había recibido y avisó después, así que ya contó como enviado.
     */
    public function backToTemplate(Message $message, ?ChannelAccount $account, bool $accepted = false): bool
    {
        if (! $message->as_chat || $account === null || ! is_array(($message->payload ?? [])['as_template'] ?? null)) {
            return false;
        }
        $this->asTemplate($message, $account, $message->contact_id !== null ? Contact::query()->find($message->contact_id) : null, [
            'chat_when_open' => false, 'attempts' => 0,
        ] + ($accepted ? ['sent_before' => true] : []), ['status' => 'queued', 'provider_message_id' => null, 'sent_at' => null]);

        return true;
    }

    private function asChat(Message $message, ChannelAccount $account, Contact $contact): void
    {
        $payload = $message->payload ?? [];
        $wa = is_array($payload['wa'] ?? null) ? $payload['wa'] : [];
        $template = WaTemplate::query()->where('channel_account_id', $account->id)->where('name', (string) ($wa['name'] ?? ''))->where('language', (string) ($wa['language'] ?? 'es'))->first();
        $chat = $template !== null
            ? WaTemplateChat::of($template->components, array_values(array_filter((array) ($wa['components'] ?? []), 'is_array')), new LinkRewriter($message->workspace_id, $message->id, $contact->id)) : null;
        if ($chat === null) {
            return;
        }
        $message->forceFill([
            'as_chat' => true,
            'payload' => ['wa' => null, 'as_template' => $wa, 'text' => $chat['text']] + array_filter(['interactive' => $chat['interactive'], 'media' => $chat['media']]) + $payload,
        ] + $this->cost($message, $account, $contact, MessageKind::Service))->save();
    }

    /**
     * @param  array<string, mixed>  $payload  lo que cambia además en `payload`
     * @param  array<string, mixed>  $columns
     */
    private function asTemplate(Message $message, ChannelAccount $account, ?Contact $contact, array $payload = [], array $columns = []): void
    {
        $was = $message->payload ?? [];
        $message->forceFill(['as_chat' => false, 'payload' => $payload + ['wa' => $was['as_template'] ?? null, 'text' => null] + array_diff_key($was, array_flip(['as_template', 'interactive', 'media']))]
            + $columns + $this->cost($message, $account, $contact, $message->kind))->save();
    }

    /**
     * Lo que cuesta de esa forma. En la ventana gratis de un anuncio (`free_entry`), nada de las dos.
     *
     * @return array{cost_estimated: float|null, cost_currency: string|null}
     */
    private function cost(Message $message, ChannelAccount $account, ?Contact $contact, MessageKind $as): array
    {
        $country = strtoupper((string) ($contact?->getAttribute('country') ?: Workspace::query()->find($message->workspace_id)?->country ?: 'CO'));
        $cost = ! empty(($message->payload ?? [])['free_entry']) ? 0.0 : $this->drivers->for($account->provider)->estimateCost($account, $country, $as);

        return ['cost_estimated' => $cost, 'cost_currency' => $cost !== null ? 'USD' : null];
    }
}
