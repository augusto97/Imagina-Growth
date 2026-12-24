<?php

declare(strict_types=1);

namespace App\Domain\Flows\Engine\Handlers;

use App\Domain\Commerce\Models\Cart;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Flows\Engine\NodeHandler;
use App\Domain\Flows\Engine\Outcome;
use App\Domain\Flows\Engine\RunState;
use App\Domain\Flows\Support\MoneyReminder;
use App\Domain\Flows\Support\TemplateContext;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Messaging\Push\PushText;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Messaging\Push\ShopperPushAccounts;
use App\Domain\Sites\Models\Site;
use App\Support\Ids\PrefixedId;
use InvalidArgumentException;

/**
 * «Aviso del navegador» (`send_push`, 0.57.0, modulos.md M09): un push web a la suscripción más nueva de la persona
 * en el sitio del disparador (o en cualquiera del espacio de trabajo si el evento no trae sitio), con
 * `ShopperPush::forContact`.
 *
 * - **Config:** `{title, body, link: cart|product|store|url, url?}`. Título y texto con Liquid (`carrito`, `producto`,
 *   `tienda` y de `contacto` solo `nombre`: el aviso se ve en la pantalla bloqueada), recortados a 60 y 140. El enlace
 *   es el del carrito para restaurarlo, la ficha del producto, la tienda o una https propia; el despachador lo vuelve
 *   rastreado. El del carrito vale 12 horas (`ShopperPush::CART_TTL`) y reemplaza al anterior del mismo carrito.
 * - **Nunca frena el flujo:** sin suscripción (o con el push apagado) sigue por la salida normal con el paso `skipped`
 *   (`details.reason = no_push`); si el tope propio del push (1 al día, 3 a la semana) lo aplaza, también sigue
 *   (`push_cap`): el WhatsApp o el correo que vienen después no esperan al push. El horario legal sí lo aplaza.
 * - Por el despachador con la clave del paso (un reintento no duplica). El grupo de control y las pruebas no mandan.
 */
final class SendPushHandler implements NodeHandler
{
    public const LINKS = ['cart', 'product', 'store', 'url'];

    /** Las raíces de Liquid que entiende el aviso (de `contacto`, solo `nombre`). */
    public const ROOTS = ['carrito', 'producto', 'tienda', 'contacto'];

    public function __construct(private readonly PushText $text, private readonly MessageDispatcher $dispatcher) {}

    public function handle(RunState $state, array $node): Outcome
    {
        if ($state->isHoldout()) {
            return Outcome::next(record: 'skipped_holdout');
        }
        $config = (array) ($node['config'] ?? []);
        $vars = TemplateContext::build($state);
        try {
            $title = $this->text->render($state->workspace, $state->contact, trim((string) ($config['title'] ?? '')), $vars, PushPayload::TITLE_MAX);
            $body = $this->text->render($state->workspace, $state->contact, trim((string) ($config['body'] ?? '')), $vars, PushPayload::BODY_MAX);
        } catch (InvalidArgumentException $e) {
            return Outcome::next('failed', 'failed', ['reason' => 'template', 'error' => mb_substr($e->getMessage(), 0, 300)], fallback: true);
        }
        if ($title === '' || $body === '') {
            return Outcome::next('failed', 'failed', ['reason' => 'no_text'], fallback: true);
        }
        if ($state->isTest()) {
            return Outcome::next(details: ['test' => true, 'channel' => 'push']);
        }
        if ($state->contact === null) {
            return Outcome::next(record: 'skipped', details: ['reason' => 'no_push']);
        }
        $sub = ShopperPush::forContact($state->contact, $this->siteId($state))->first();
        $site = $sub !== null ? Site::query()->withoutGlobalScopes()->where('workspace_id', $state->workspace->id)->whereKey($sub->site_id)->first() : null;
        if (! $sub instanceof ShopperPushSubscription || $site === null || ! ShopperPush::enabledFor($site, $state->workspace)) {
            return Outcome::next(record: 'skipped', details: ['reason' => 'no_push']);
        }
        $link = (string) ($config['link'] ?? 'store');
        $props = (array) (((array) ($state->run->context ?? []))['props'] ?? []);
        $cartId = is_string($props['cart_id'] ?? null) ? $props['cart_id'] : null;

        $key = $state->idempotencyKey($node['id']);
        $result = MoneyReminder::send($state, $key, fn (bool $reminder): DispatchResult => $this->dispatcher->dispatch(new OutboundMessage(
            workspaceId: $state->workspace->id,
            contactId: $state->run->contact_id,
            channel: Channel::Push,
            kind: MessageKind::Marketing,
            sourceType: 'flow',
            sourceId: $state->flow->id,
            context: $vars + ['push' => [
                'title' => $title,
                'body' => $body,
                'url' => self::url($link, $config, $vars, $site),
                'image' => self::image($link, $vars),
                'ttl' => $link === 'cart' ? ShopperPush::CART_TTL : ShopperPush::DEFAULT_TTL,
                'topic' => $link === 'cart' && $cartId !== null ? 'cart-'.strtolower(substr($cartId, -8)) : 'flow-'.strtolower(substr($state->flow->id, -8)),
            ]],
            idempotencyKey: $key,
            channelAccountId: ShopperPushAccounts::for($site)->id,
            flowId: $state->flow->id,
            to: $sub->publicId(),
            reminder: $reminder,
        )));

        return match (true) {
            in_array($result->status, [DispatchResult::QUEUED, DispatchResult::DUPLICATE], true) => Outcome::next(record: 'sent', details: ['message_id' => $result->messageId, 'channel' => 'push']),
            $result->status === DispatchResult::DEFERRED && in_array($result->reason, [PolicyDecision::FREQUENCY_DAY, PolicyDecision::FREQUENCY_WEEK], true) => Outcome::next(record: 'skipped', details: ['reason' => 'push_cap', 'channel' => 'push']),
            $result->status === DispatchResult::DEFERRED => Outcome::deferred($result->until ?? $state->now->addHour(), (string) $result->reason),
            $result->reason === PolicyDecision::PUSH_NOT_SUBSCRIBED => Outcome::next(record: 'skipped', details: ['reason' => 'no_push']),
            default => Outcome::next('failed', 'denied', ['reason' => $result->reason, 'channel' => 'push'], fallback: true),
        };
    }

    /**
     * Las variables del texto que no existen en un aviso del navegador (`{{ cliente.nombre }}`, `{{ contacto.correo }}`).
     *
     * @return list<string>
     */
    public static function unknown(string $text): array
    {
        preg_match_all('/\{\{-?\s*([a-zA-Z_][a-zA-Z0-9_]*)((?:\.[a-zA-Z0-9_]+)*)/u', $text, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $match) {
            if (! in_array($match[1], self::ROOTS, true) || ($match[1] === 'contacto' && $match[2] !== '.nombre')) {
                $out[] = $match[1].$match[2];
            }
        }

        return array_values(array_unique($out));
    }

    /** El sitio del disparador: `site_id` del evento o el del carrito; null si no lo trae. */
    private function siteId(RunState $state): ?string
    {
        $props = (array) ($state->run->context['props'] ?? []);
        if (is_string($props['site_id'] ?? null)) {
            $id = PrefixedId::decode(Site::ID_PREFIX, $props['site_id']);
            if ($id !== null) {
                return $id;
            }
        }
        $cart = is_string($props['cart_id'] ?? null) ? Cart::findByPublicId($props['cart_id']) : null;

        return $cart?->site_id;
    }

    /**
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $vars
     */
    private static function url(string $link, array $config, array $vars, Site $site): ?string
    {
        $url = match ($link) {
            'cart' => (string) ($vars['carrito']['url_restaurar'] ?? ''),
            'product' => (string) ($vars['producto']['url'] ?? ''),
            'url' => (string) ($config['url'] ?? ''),
            default => '',
        };
        if (preg_match('#^https?://#i', $url) !== 1) {
            $url = rtrim((string) $site->url, '/'); // sin el enlace pedido, la tienda
        }

        return preg_match('#^https?://#i', $url) === 1 ? $url : null;
    }

    /** @param array<string, mixed> $vars */
    private static function image(string $link, array $vars): ?string
    {
        $image = match ($link) {
            'product' => (string) ($vars['producto']['imagen'] ?? ''),
            'cart' => (string) ($vars['carrito']['items'][0]['imagen'] ?? ''),
            default => '',
        };

        return str_starts_with(strtolower($image), 'https://') ? $image : null;
    }
}
