<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Sending;

use App\Domain\Campaigns\Actions\HoldCampaign;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Inbox\Realtime\ChatPulse;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Guarda un mensaje que no salió por culpa del canal y no de la persona (0.77.0): antes quedaba fallido y nadie lo recibía.
 *
 * - De una campaña: la campaña queda en pausa con el motivo (`HoldCampaign`) y el mensaje espera sin fecha con los demás.
 * - Automático (un flujo, un aviso de puntos…): se vuelve a intentar cada `health.retry_minutes` hasta `health.hold_hours`
 *   desde la primera vez; después falla, porque un recordatorio de hace dos días ya no sirve.
 * - Lo que se escribe en la bandeja y las pruebas no esperan: quien escribe ve el error al momento.
 * - `pausedTemplate`: lo automático que Meta devolvió porque la plantilla está en pausa (132015) espera igual (0.84.0).
 *
 * Es el mismo mensaje: cuando salga, la persona lo recibe una sola vez.
 */
final class HoldMessage
{
    /** Meta pausó la plantilla unas horas por quejas; después la reactiva sola (o la desactiva, y entonces ya no es este código). */
    private const TEMPLATE_PAUSED = '132015';

    public function __construct(private readonly HoldCampaign $campaigns) {}

    /** Un mensaje automático con la plantilla en pausa: espera a que Meta la reactive. Las campañas se detienen con `HoldCampaign::byTemplate`. */
    public function pausedTemplate(Workspace $workspace, Message $message, ?ChannelAccount $account, ?string $code, ?string $error): bool
    {
        return $code === self::TEMPLATE_PAUSED && $account !== null && $message->provider === 'meta_cloud' && $message->campaign_id === null
            && $this->handle($workspace, $message, $account, PolicyDecision::TEMPLATE_PROBLEM, error: $error, code: $code, rejected: true);
    }

    /**
     * @param  string  $reason  PolicyDecision::CHANNEL_PROBLEM, CHANNEL_RESTRICTED, CHANNEL_UNAVAILABLE o TEMPLATE_PROBLEM
     * @param  bool  $rejected  el proveedor lo rechazó: el próximo intento va con otra clave de idempotencia, o contestaría lo mismo
     */
    public function handle(Workspace $workspace, Message $message, ChannelAccount $account, string $reason, ?CarbonImmutable $until = null, ?string $error = null, ?string $code = null, bool $rejected = false): bool
    {
        $payload = $message->payload ?? [];
        if (($payload['test'] ?? false) || in_array($message->source_type, ChatPulse::LIVE_SOURCES, true)) {
            return false;
        }
        unset($payload['probe']);
        $payload['attempts'] = 0;
        if ($rejected) {
            $payload['round'] = (int) ($payload['round'] ?? 0) + 1;
        }
        $why = ['failed_reason' => $error !== null ? mb_substr($error, 0, 500) : null, 'error_code' => $code];
        // Todavía no se sabe si es de la cuenta (la primera o la segunda falla de una dudosa): se vuelve a intentar un par de
        // veces sin detener la campaña. Si los demás salen, era de este mensaje.
        $doubt = $reason === PolicyDecision::CHANNEL_PROBLEM && $account->problem === null;
        if ($doubt && (int) ($payload['round'] ?? 0) > ChannelHealth::STRIKES) {
            return false;
        }
        if ($message->campaign_id !== null && ! $doubt) {
            if (! $this->campaigns->byAccount($workspace, $message->campaign_id, $reason, $account)) {
                return false; // la cancelaron o ya terminó
            }
            $message->forceFill(['status' => 'deferred', 'deferred_until' => null, 'policy_reason' => PolicyDecision::CAMPAIGN_PAUSED, 'payload' => $payload] + $why)->save();

            return true;
        }
        $since = is_int($payload['held_since'] ?? null) ? CarbonImmutable::createFromTimestamp($payload['held_since']) : CarbonImmutable::now();
        if (! ChannelHealth::stillHolds($since)) {
            return false;
        }
        $payload['held_since'] = $since->getTimestamp();
        $message->forceFill(['status' => 'deferred', 'deferred_until' => $until ?? ChannelHealth::retryAt(), 'payload' => $payload,
            'policy_reason' => in_array($reason, [PolicyDecision::CHANNEL_RESTRICTED, PolicyDecision::TEMPLATE_PROBLEM], true) ? $reason : PolicyDecision::CHANNEL_PROBLEM] + $why)->save();

        return true;
    }
}
