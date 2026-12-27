<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Graph\NodeTypes;
use App\Domain\Flows\Support\MoneyReminder;
use App\Domain\Flows\Support\PurchaseSinceTrigger;
use App\Domain\Flows\Support\RunOver;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Domain\Templates\Exceptions\TemplateRenderException;
use App\Domain\Templates\Support\TemplateNeeds;
use App\Domain\Templates\Support\WhatsAppApproval;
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
 *
 * Con la plantilla de WhatsApp en pausa, rechazada o en revisión en Meta (0.84.0) espera igual, porque suele volver en horas. Si el
 * paso tiene salida «falló» (un correo de respaldo), sigue por ahí de una vez: la persona recibe su mensaje sin esperar.
 *
 * Un mensaje que muestra un cupón no sale con el código en blanco (0.84.0): si la tienda no lo creó, o el recorrido no tiene el paso
 * que lo crea, este paso falla con `no_coupon` y el recorrido sigue.
 *
 * A quien no llevó cupón porque compra sin descuento (0.94.0, `CouponHandler`) el correo, el SMS y el WhatsApp de solo texto le llegan sin
 * lo que habla del cupón. Una plantilla de Meta no se puede recortar: ese paso no le escribe y sigue por «falló» o por la salida normal.
 *
 * `chat_when_open` (0.94.0): si al salir la persona tiene el chat abierto, la plantilla sale como mensaje del chat (`OpenChatMessage`).
 *
 * Lo que recuerda un pago (0.93.0) sale una vez al día por lo que se cobra, en horario legal y nunca a quien se dio de baja (`MoneyReminder`).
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
        // Cualquier otra que ya no hace falta: el pedido por el que empezó se cerró (0.78.0), la cotización ya tuvo respuesta (0.92.0) o ya
        // pasó lo que no pasaba (0.93.0).
        $over = RunOver::silences($state->run);
        if ($over !== null) {
            return Outcome::exit($over);
        }
        $channel = Channel::from((string) NodeTypes::channelOf($node['type']));
        $config = $node['config'];
        $kind = MessageKind::tryFrom((string) ($config['kind'] ?? 'marketing')) ?? MessageKind::Marketing;
        if ($state->isHoldout()) {
            return $state->skipHoldout($channel, $kind);
        }
        // Ya esperaba por la plantilla: se mira antes de volver a armar el mensaje.
        if (isset($state->stepDetails()['template_down_since']) && ($wait = self::waitForTemplate($state, $node, $channel)) !== null) {
            return $wait;
        }
        $templateId = TemplateRef::resolve($state->workspace->id, $channel->value, $config['template_id'] ?? null, $config['template_key'] ?? null);
        if ($templateId === null) {
            return self::waitForTemplate($state, $node, $channel) ?? Outcome::next('failed', 'failed', ['reason' => 'no_template'], fallback: true);
        }

        $context = TemplateContext::build($state);
        $withoutCoupon = null;
        if (! isset($context['cupon'])) {
            $data = TemplateNeeds::forWorkspace($state->workspace->id, [$templateId])[$templateId] ?? ['about' => [], 'needs' => []];
            $spared = ($state->run->context ?? [])['sin_cupon'] ?? null;
            if (is_string($spared) && in_array('cupon', $data['about'], true)) {
                if ($channel === Channel::WhatsApp && ! WhatsAppApproval::textOnly($state->workspace->id)) {
                    return Outcome::next('failed', 'skipped', ['reason' => CouponHandler::FULL_PRICE, 'channel' => $channel->value], fallback: true);
                }
                $withoutCoupon = $spared;
            } elseif (in_array('cupon', $data['needs'], true)) {
                return Outcome::next('failed', 'failed', ['reason' => 'no_coupon'], fallback: true);
            }
        }

        $to = null;
        if ($state->isTest()) {
            $to = $channel === Channel::Email ? ($state->run->context['_test']['email'] ?? null) : ($state->run->context['_test']['phone'] ?? null);
            if (! is_string($to) || $to === '') {
                return Outcome::next('failed', 'failed', ['reason' => 'no_test_recipient'], fallback: true);
            }
        }

        try {
            $key = $state->idempotencyKey($node['id']);
            $result = MoneyReminder::send($state, $key, fn (bool $reminder): DispatchResult => app(MessageDispatcher::class)->dispatch(new OutboundMessage(
                workspaceId: $state->workspace->id,
                contactId: $state->run->contact_id,
                channel: $channel,
                kind: $kind,
                sourceType: 'flow',
                sourceId: $state->flow->id,
                templateId: $templateId,
                context: $context,
                idempotencyKey: $key,
                flowId: $state->flow->id,
                to: $to,
                isTest: $state->isTest(),
                channelAccountId: self::number($channel, $config['channel_account_id'] ?? null),
                withoutCoupon: $withoutCoupon,
                chatWhenOpen: $channel === Channel::WhatsApp && ($config['chat_when_open'] ?? false) === true,
                reminder: $reminder,
            )));
        } catch (TemplateRenderException $e) {
            // La plantilla no sirve: no se arregla reintentando. Cualquier otro error
            // sube y el job se reintenta con la misma clave (sin reenviar).
            return Outcome::next('failed', 'failed', ['reason' => 'template', 'error' => mb_substr($e->getMessage(), 0, 300)], fallback: true);
        }

        if ($result->status === DispatchResult::DENIED && $result->reason === PolicyDecision::CHANNEL_UNAVAILABLE && ! $state->isTest()) {
            $since = self::since($state, 'channel_down_since');
            if (ChannelHealth::stillHolds($since) && self::channelDown($channel, self::number($channel, $config['channel_account_id'] ?? null))) {
                return Outcome::deferred($state->now->addMinutes(self::RETRY_MINUTES), PolicyDecision::CHANNEL_PROBLEM, ['channel_down_since' => $since->getTimestamp()]);
            }
        }
        if ($result->status === DispatchResult::DENIED && in_array($result->reason, ['template_error', PolicyDecision::TEMPLATE_OTHER_NUMBER], true)
            && ($wait = self::waitForTemplate($state, $node, $channel)) !== null) {
            return $wait;
        }

        return match ($result->status) {
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => Outcome::next(record: 'sent', details: ['message_id' => $result->messageId, 'template_id' => $templateId, 'channel' => $channel->value]),
            DispatchResult::DEFERRED => Outcome::deferred($result->until ?? $state->now->addHour(), (string) $result->reason),
            default => Outcome::next('failed', 'denied', array_filter(['reason' => $result->reason, 'channel' => $channel->value, 'error' => $result->detail]), fallback: true),
        };
    }

    /**
     * Espera a que la plantilla de WhatsApp se pueda enviar, o null si no es eso, si ya pasó un día o si el paso tiene por dónde
     * seguir cuando falla.
     *
     * @param  array{id: string, type: string, config: array<string, mixed>, position?: array{x: float, y: float}}  $node
     */
    private static function waitForTemplate(RunState $state, array $node, Channel $channel): ?Outcome
    {
        if ($channel !== Channel::WhatsApp || $state->isTest() || $state->graph->next($node['id'], 'failed') !== null) {
            return null;
        }
        $since = self::since($state, 'template_down_since');
        $problem = ChannelHealth::stillHolds($since) ? TemplateRef::whatsappProblem($state->workspace->id, $node['config']['template_id'] ?? null,
            $node['config']['template_key'] ?? null, $node['config']['channel_account_id'] ?? null) : null;

        return $problem !== null && in_array($problem['code'], WhatsAppApproval::CAN_RECOVER, true)
            ? Outcome::deferred($state->now->addMinutes(self::RETRY_MINUTES), PolicyDecision::TEMPLATE_PROBLEM, ['template_down_since' => $since->getTimestamp()])
            : null;
    }

    /** Desde cuándo espera el paso por ese motivo; si todavía no esperaba, desde ahora. */
    private static function since(RunState $state, string $key): CarbonImmutable
    {
        $since = $state->stepDetails()[$key] ?? null;

        return is_int($since) ? CarbonImmutable::createFromTimestamp($since) : $state->now;
    }

    /** ¿El canal se cayó solo? El número elegido en el paso o, sin elegir, alguno de ese canal. */
    private static function channelDown(Channel $channel, ?string $accountId): bool
    {
        return ChannelAccount::query()->sends()->where('channel', $channel->value)->when($accountId !== null, fn ($q) => $q->whereKey($accountId))->get()
            ->contains(fn (ChannelAccount $a): bool => $a->isDown());
    }

    /** El número de WhatsApp elegido en el paso (0.77.0), o null: automático, el del último chat con la persona. */
    private static function number(Channel $channel, mixed $id): ?string
    {
        return $channel === Channel::WhatsApp && is_string($id) && $id !== '' ? PrefixedId::decode(ChannelAccount::ID_PREFIX, $id) ?? $id : null;
    }
}
