<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Flows\Support\TriggerOrder;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Support\Ids\PrefixedId;
use Carbon\CarbonImmutable;

/**
 * Envía WhatsApp, correo o SMS por MessageDispatcher con la clave
 * `run:{run}:{nodo}:{intento}`: un reintento del job devuelve `duplicate` y no
 * reenvía. Si la política aplaza, el nodo queda `deferred` y se vuelve a llamar
 * con la misma clave en `until`. Si niega, sigue por la rama `failed` (o por la
 * salida normal si no hay). El grupo de control no recibe nada (espera el mismo horario legal, 0.76.0). Un error
 * transitorio del despachador sube: el job se reintenta con la misma clave.
 *
 * Con el canal caído (0.77.0) el paso espera y vuelve a intentar cada `RETRY_MINUTES` hasta un día; antes seguía por «falló» y el
 * mensaje se perdía. Si una persona quitó el canal o lo puso en pausa, no espera.
 */
final class SendHandler implements NodeHandler
{
    /** Cada cuánto vuelve a mirar si el canal ya funciona. */
    private const RETRY_MINUTES = 30;

    public function handle(RunState $state, array $node): Outcome
    {
        // Pago pendiente (0.75.0): si ese pedido ya no espera el pago, el recorrido termina en vez de escribir.
        if (! $state->isTest() && PurchaseSinceTrigger::orderClosed($state->run)) {
            return Outcome::exit();
        }
        // Cualquier otra que empezó por un pedido cancelado, reembolsado o borrado desde entonces (0.78.0).
        if (TriggerOrder::silences($state->run)) {
            return Outcome::exit(TriggerOrder::REASON);
        }
        $channel = Channel::from((string) NodeTypes::channelOf($node['type']));
        $config = $node['config'];
        $kind = MessageKind::tryFrom((string) ($config['kind'] ?? 'marketing')) ?? MessageKind::Marketing;
        if ($state->isHoldout()) {
            return $state->skipHoldout($channel, $kind);
        }
        $templateId = TemplateRef::resolve($state->workspace->id, $channel->value, $config['template_id'] ?? null, $config['template_key'] ?? null);
        if ($templateId === null) {
            return Outcome::next('failed', 'failed', ['reason' => 'no_template'], fallback: true);
        }

        $to = null;
        if ($state->isTest()) {
            $to = $channel === Channel::Email ? ($state->run->context['_test']['email'] ?? null) : ($state->run->context['_test']['phone'] ?? null);
            if (! is_string($to) || $to === '') {
                return Outcome::next('failed', 'failed', ['reason' => 'no_test_recipient'], fallback: true);
            }
        }

        try {
            $result = app(MessageDispatcher::class)->dispatch(new OutboundMessage(
                workspaceId: $state->workspace->id,
                contactId: $state->run->contact_id,
                channel: $channel,
                kind: $kind,
                sourceType: 'flow',
                sourceId: $state->flow->id,
                templateId: $templateId,
                context: TemplateContext::build($state),
                idempotencyKey: $state->idempotencyKey($node['id']),
                flowId: $state->flow->id,
                to: $to,
                isTest: $state->isTest(),
                channelAccountId: self::number($channel, $config['channel_account_id'] ?? null),
            ));
        } catch (TemplateRenderException $e) {
            // La plantilla no sirve: no se arregla reintentando. Cualquier otro error
            // sube y el job se reintenta con la misma clave (sin reenviar).
            return Outcome::next('failed', 'failed', ['reason' => 'template', 'error' => mb_substr($e->getMessage(), 0, 300)], fallback: true);
        }

        if ($result->status === DispatchResult::DENIED && $result->reason === PolicyDecision::CHANNEL_UNAVAILABLE && ! $state->isTest()) {
            $since = $state->stepDetails()['channel_down_since'] ?? null;
            $since = is_int($since) ? CarbonImmutable::createFromTimestamp($since) : $state->now;
            if (ChannelHealth::stillHolds($since) && self::channelDown($channel, self::number($channel, $config['channel_account_id'] ?? null))) {
                return Outcome::deferred($state->now->addMinutes(self::RETRY_MINUTES), PolicyDecision::CHANNEL_PROBLEM, ['channel_down_since' => $since->getTimestamp()]);
            }
        }

        return match ($result->status) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => Outcome::next(record: 'sent', details: ['message_id' => $result->messageId, 'template_id' => $templateId, 'channel' => $channel->value]),
            DispatchResult::DEFERRED => Outcome::deferred($result->until ?? $state->now->addHour(), (string) $result->reason),
            default => Outcome::next('failed', 'denied', ['reason' => $result->reason, 'channel' => $channel->value], fallback: true),
        };
    }

    /** ¿El canal se cayó solo? El número elegido en el paso o, sin elegir, alguno de ese canal. */
    private static function channelDown(Channel $channel, ?string $accountId): bool
    {
        return ChannelAccount::query()->where('channel', $channel->value)->when($accountId !== null, fn ($q) => $q->whereKey($accountId))->get()
            ->contains(fn (ChannelAccount $a): bool => $a->isDown());
    }

    /** El número de WhatsApp elegido en el paso (0.77.0), o null: automático, el del último chat con la persona. */
    private static function number(Channel $channel, mixed $id): ?string
    {
        return $channel === Channel::WhatsApp && is_string($id) && $id !== '' ? PrefixedId::decode(ChannelAccount::ID_PREFIX, $id) ?? $id : null;
    }
}
