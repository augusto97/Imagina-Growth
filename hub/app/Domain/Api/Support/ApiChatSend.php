<?php

declare(strict_types=1);

namespace App\Domain\Api\Support;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Http\InboxController;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Responder un chat por la API pública (0.80.0): sale por la misma puerta de la bandeja (`SendInboxMessage`), con la ventana
 * de 24 horas, las bajas, el horario legal y el estado del número. Quien escribe es otro sistema, no una persona: en
 * Messenger e Instagram no usa los 7 días que Meta reserva para el equipo.
 */
final class ApiChatSend
{
    public function __construct(private readonly SendInboxMessage $send) {}

    /**
     * @param  array<string, mixed>  $input  lo mismo que la bandeja (`type` y lo propio de cada tipo)
     * @return array{message_id: string, created: bool}|JsonResponse el mensaje, o el error de la API con el motivo
     */
    public function handle(Request $request, Conversation $conversation, array $input): array|JsonResponse
    {
        // La misma `Idempotency-Key` nunca manda dos veces, aunque la respuesta guardada ya no esté.
        $key = trim((string) $request->header('Idempotency-Key'));
        $input['client_id'] = 'api-'.($key !== '' ? sha1(ApiContext::client($request)->id.'|'.$key) : (string) Str::uuid());
        try {
            $result = $this->send->handle($conversation, $input, SendInboxMessage::API);
        } catch (InvalidArgumentException $e) {
            return ApiError::make(422, 'validation_failed', $e->getMessage());
        }
        if ($result['message_id'] !== null && in_array($result['status'], [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true)) {
            return ['message_id' => $result['message_id'], 'created' => $result['status'] === DispatchResult::QUEUED];
        }
        if ($result['status'] === DispatchResult::DEFERRED) {
            $until = $result['until'] !== null ? CarbonImmutable::parse($result['until']) : CarbonImmutable::now()->addHour();

            // Se aplaza por la hora legal, o porque ya recibió los mensajes comerciales que le tocan o está conversando.
            [$code, $message] = in_array($result['reason'], [PolicyDecision::OUTSIDE_HOURS, PolicyDecision::SUNDAY, PolicyDecision::HOLIDAY], true)
                ? ['outside_hours', __('Por la hora legal del contacto, el mensaje no se puede enviar ahora. Intenta después de :at.', ['at' => $until->toIso8601String()])]
                : ['try_later', __('Esta persona ya recibió los mensajes comerciales que le tocan por ahora o está conversando con el negocio. Intenta después de :at.', ['at' => $until->toIso8601String()])];

            return ApiError::make(409, $code, $message,
                headers: ['Retry-After' => (string) max(1, (int) CarbonImmutable::now()->diffInSeconds($until, false))]);
        }
        $reason = (string) $result['reason'];

        return ApiError::make(422, self::code($reason), InboxController::denied($reason, ChannelAccount::query()->find($conversation->channel_account_id)?->channel));
    }

    /** El motivo de la política de envío como código estable de la API (docs/api-publica.md §5). */
    private static function code(string $reason): string
    {
        return match ($reason) {
            'outside_24h_window', 'outside_human_agent_window' => 'window_closed',
            'unsubscribed', 'suppressed', 'excluded_registry' => 'opted_out',
            'no_consent' => 'no_consent',
            'channel_unavailable', 'no_address' => 'channel_unavailable',
            'other_assistant' => 'other_assistant',
            'template_error', 'template_other_number' => 'template_unavailable',
            default => 'not_sent',
        };
    }
}
