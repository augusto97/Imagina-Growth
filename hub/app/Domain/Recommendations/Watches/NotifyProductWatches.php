<?php

declare(strict_types=1);

namespace App\Domain\Recommendations\Watches;

use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\PushPayload;
use App\Domain\Messaging\Push\PushText;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\ProductWatch;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Liquid\TemplateFilters;
use App\Domain\Templates\Models\Template;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\HubEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Avisa a quienes pidieron «avísame» cuando el producto volvió a tener stock o
 * su precio quedó por debajo del que tenía al suscribirse (modulos.md M16).
 *
 * - El aviso sale por MessageDispatcher como marketing: respeta consentimiento,
 *   ventana legal, festivos y frecuencia. Si la política lo aplaza, la
 *   suscripción sigue activa con `next_attempt_at` y el barrido la retoma.
 * - Una suscripción se avisa una sola vez (`notified`). Además, a una misma
 *   persona no se le avisa del mismo producto más de una vez cada 7 días
 *   (`frequency_cap_days`), aunque tenga las dos suscripciones o se vuelva a suscribir.
 * - Plantilla: la elegida en el panel por tipo y canal; si no hay, la de la
 *   biblioteca para correo y SMS. WhatsApp necesita una plantilla aprobada elegida.
 * - Si el canal de la suscripción no sirve (sin consentimiento, sin cuenta), prueba
 *   los otros canales de la persona.
 * - Por el navegador (0.57.0): una vigilancia `push` sale por el despachador con `Channel::Push` a su suscripción
 *   (`to`), con el título y el texto de los ajustes (Liquid con `producto`), la imagen del producto y el enlace a la
 *   ficha; puede no tener persona (`contactId` null) y entonces el tope de 7 días va por la suscripción. Sin persona no
 *   hay otros canales que probar.
 */
final class NotifyProductWatches
{
    /** Negaciones de la política que no cambian solas: ese canal no sirve para esta persona. */
    private const PERMANENT = [PolicyDecision::NO_CONSENT, PolicyDecision::NO_ADDRESS, PolicyDecision::SUPPRESSED, PolicyDecision::UNSUBSCRIBED, PolicyDecision::EXCLUDED_REGISTRY,
        PolicyDecision::PUSH_NOT_SUBSCRIBED, PolicyDecision::CONTACT_BLOCKED];

    private const AVAILABLE = ['instock', 'onbackorder'];

    /** Avisos por tanda y por corrida; lo que quede sigue en la siguiente (cada 10 minutos). */
    private const BATCH = 500;

    private const MAX_PER_RUN = 5000;

    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly HubEvents $events, private readonly PushText $pushText) {}

    /**
     * Revisa las suscripciones activas y vencidas de un producto (o de todo el sitio).
     *
     * @return array{notified: int, deferred: int, waiting: int, cancelled: int}
     */
    public function forProduct(Workspace $workspace, Site $site, ?string $productId = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $stats = ['notified' => 0, 'deferred' => 0, 'waiting' => 0, 'cancelled' => 0];
        $settings = CommerceSettings::current()->watchSettings();
        $expireDays = (int) config('igr-commerce.watches.expire_days', 120);

        // Por tandas, en orden y solo los que hay que mover hoy (0.84.0): antes se miraban siempre los 2.000 más viejos, y con
        // tantos esperando un producto que no volvía, los que ya se cumplían no salían nunca.
        $last = null;
        for ($seen = 0; $seen < self::MAX_PER_RUN; $seen += $watches->count()) {
            $watches = $this->due($workspace, $site, $productId, $now, $now->subDays($expireDays))
                ->when($last !== null, fn (Builder $q) => $q->where('product_watches.id', '>', $last))
                ->orderBy('product_watches.id')->limit(self::BATCH)->get();
            if ($watches->isEmpty()) {
                break;
            }
            $last = $watches->last()->id;
            $products = DB::table('products')->where('workspace_id', $workspace->id)->where('site_id', $site->id)
                ->whereIn('external_id', $watches->pluck('external_product_id')->unique()->values()->all())
                ->get(['external_id', 'name', 'price', 'regular_price', 'sale_price', 'permalink', 'image_url', 'stock_status', 'status', 'deleted_at', 'currency', 'plus_tax'])
                ->keyBy('external_id');
            foreach ($watches as $watch) {
                $outcome = $this->review($workspace, $site, $watch, $products[$watch->external_product_id] ?? null, $settings, $now, $now->subDays($expireDays));
                if ($outcome !== null) {
                    $stats[$outcome]++;
                }
            }
        }

        return $stats;
    }

    /**
     * Los avisos activos a los que les toca: ya se cumplen, o hay que cerrarlos porque el producto ya no está o pasó el plazo.
     *
     * @return Builder<ProductWatch>
     */
    private function due(Workspace $workspace, Site $site, ?string $productId, CarbonImmutable $now, CarbonImmutable $expired): Builder
    {
        return ProductWatch::query()->select('product_watches.*')
            ->leftJoin('products', fn (JoinClause $j) => $j->on('products.external_id', '=', 'product_watches.external_product_id')
                ->where('products.workspace_id', $workspace->id)->where('products.site_id', $site->id))
            ->where('product_watches.site_id', $site->id)->where('product_watches.status', ProductWatch::ACTIVE)
            ->when($productId !== null, fn (Builder $q) => $q->where('product_watches.external_product_id', $productId))
            ->where(fn (Builder $q) => $q->whereNull('product_watches.next_attempt_at')->orWhere('product_watches.next_attempt_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('products.id')->orWhereNotNull('products.deleted_at')->orWhere('products.status', '!=', 'publish')
                ->orWhere('product_watches.created_at', '<', $expired)
                ->orWhere(fn (Builder $w) => $w->where('product_watches.kind', 'back_in_stock')->whereIn('products.stock_status', self::AVAILABLE))
                ->orWhere(fn (Builder $w) => $w->where('product_watches.kind', 'price_drop')->where('products.price', '>', 0)->whereColumn('products.price', '<', 'product_watches.threshold')));
    }

    /**
     * @param  array{enabled: bool, channels: list<string>, templates: array<string, array<string, mixed>>}  $settings
     * @return 'notified'|'deferred'|'waiting'|'cancelled'|null null = todavía no se cumple
     */
    private function review(Workspace $workspace, Site $site, ProductWatch $watch, ?\stdClass $product, array $settings, CarbonImmutable $now, CarbonImmutable $expired): ?string
    {
        if ($product === null || $product->deleted_at !== null || $product->status !== 'publish' || ($watch->created_at !== null && $watch->created_at->lt($expired))) {
            $watch->forceFill(['status' => ProductWatch::CANCELLED, 'last_reason' => $product === null || $product->deleted_at !== null ? 'product_gone' : 'expired'])->save();

            return 'cancelled';
        }
        if (! self::triggered($watch, $product)) {
            return null;
        }
        if (! $settings['enabled']) {
            $this->retryLater($watch, 'disabled', $now);

            return 'waiting';
        }

        return $this->notify($workspace, $site, $watch, $product, $settings, $now);
    }

    /** ¿El producto ya cumple lo que pidió la persona? */
    public static function triggered(ProductWatch $watch, \stdClass $product): bool
    {
        return match ($watch->kind) {
            'back_in_stock' => in_array($product->stock_status, self::AVAILABLE, true),
            'price_drop' => $watch->threshold !== null && (float) $product->price > 0 && (float) $product->price < (float) $watch->threshold,
            default => false,
        };
    }

    /**
     * @param  array{enabled: bool, channels: list<string>, templates: array<string, array<string, mixed>>}  $settings
     * @return 'notified'|'deferred'|'waiting'|'cancelled'
     */
    private function notify(Workspace $workspace, Site $site, ProductWatch $watch, \stdClass $product, array $settings, CarbonImmutable $now): string
    {
        // Tope por persona y producto.
        $capDays = (int) config('igr-commerce.watches.frequency_cap_days', 7);
        $last = $watch->contact_id === null && $watch->push_subscription_id === null ? null : ProductWatch::query()
            ->when($watch->contact_id !== null, fn ($q) => $q->where('contact_id', $watch->contact_id), fn ($q) => $q->where('push_subscription_id', $watch->push_subscription_id))
            ->where('site_id', $site->id)
            ->where('external_product_id', $watch->external_product_id)->where('status', ProductWatch::NOTIFIED)
            ->where('notified_at', '>', $now->subDays($capDays))->max('notified_at');
        if ($last !== null) {
            $this->retryLater($watch, 'frequency_cap', $now, CarbonImmutable::parse((string) $last)->addDays($capDays));

            return 'waiting';
        }

        $channels = array_values(array_unique(array_merge([$watch->channel], $settings['channels'])));
        // El push solo sirve a una vigilancia del navegador; los demás canales, solo con una persona.
        $byPush = $watch->channel === 'push' && $watch->push_subscription_id !== null;
        $channels = array_values(array_filter($channels, fn (string $c) => in_array($c, $settings['channels'], true)
            && ($c === 'push' ? $byPush : $watch->contact_id !== null)));
        $permanent = 0;
        $attempted = 0;
        $reason = 'no_channel';
        foreach ($channels as $channel) {
            if ($channel === 'push') {
                $message = $this->pushMessage($workspace, $watch, $product, $settings);
                if ($message === null) { // la suscripción ya no existe (borrada por privacidad)
                    $attempted++;
                    $permanent++;
                    $reason = PolicyDecision::PUSH_NOT_SUBSCRIBED;

                    continue;
                }
            } else {
                $templateId = $this->template($workspace, $watch->kind, $channel, $settings);
                $message = $templateId === null ? null : new OutboundMessage(
                    workspaceId: $workspace->id,
                    contactId: $watch->contact_id,
                    channel: Channel::from($channel),
                    kind: MessageKind::Marketing,
                    sourceType: 'system',
                    sourceId: $watch->publicId(),
                    templateId: $templateId,
                    context: ['producto' => self::productVars($watch, $product, $workspace)],
                    idempotencyKey: 'watch:'.$watch->id,
                );
            }
            if ($message === null) {
                $reason = 'no_template';

                continue;
            }
            $attempted++;
            $result = $this->dispatcher->dispatch($message);
            if ($result->sent()) {
                $price = number_format((float) $product->price, 2, '.', '');
                $watch->forceFill([
                    'status' => ProductWatch::NOTIFIED, 'notified_at' => $now, 'notified_price' => $price,
                    'message_id' => $result->messageId, 'channel' => $channel, 'attempts' => $watch->attempts + 1, 'last_reason' => null, 'next_attempt_at' => null,
                ])->save();
                $this->events->emit($workspace, 'product_watch.notified', array_filter([
                    'watch_id' => $watch->publicId(),
                    'product_id' => $watch->external_product_id,
                    'kind' => $watch->kind,
                    'price' => $price,
                    'threshold' => $watch->threshold !== null ? number_format((float) $watch->threshold, 2, '.', '') : null,
                ], fn ($v) => $v !== null), $watch->contact_id, $site, $now);

                return 'notified';
            }
            if ($result->status === DispatchResult::DEFERRED) {
                $watch->forceFill(['next_attempt_at' => $result->until ?? $now->addHours((int) config('igr-commerce.watches.retry_hours', 6)), 'last_reason' => mb_substr((string) $result->reason, 0, 64), 'attempts' => $watch->attempts + 1])->save();

                return 'deferred';
            }
            $reason = (string) $result->reason;
            if (in_array($reason, self::PERMANENT, true)) {
                $permanent++;
            }
        }

        // Todos los canales con plantilla dijeron que no para siempre (sin consentimiento, baja, supresión).
        if ($attempted > 0 && $permanent === $attempted) {
            $watch->forceFill(['status' => ProductWatch::CANCELLED, 'last_reason' => mb_substr($reason, 0, 64)])->save();

            return 'cancelled';
        }
        if ($watch->attempts + 1 >= (int) config('igr-commerce.watches.max_attempts', 20)) {
            $watch->forceFill(['status' => ProductWatch::CANCELLED, 'last_reason' => mb_substr($reason, 0, 64), 'attempts' => $watch->attempts + 1])->save();

            return 'cancelled';
        }
        $this->retryLater($watch, $reason, $now);

        return 'waiting';
    }

    /**
     * Variables `producto` de la plantilla (RenderContext::VARIABLES).
     *
     * @return array<string, string>
     */
    public static function productVars(ProductWatch $watch, \stdClass $product, Workspace $workspace): array
    {
        $price = number_format((float) $product->price, 2, '.', '');

        return array_filter([
            'nombre' => (string) $product->name,
            'precio' => ($product->plus_tax ?? false) ? TemplateFilters::plusTax($price, (string) (($product->currency ?? null) ?: $workspace->currency ?: 'COP'), $workspace->locale ?: 'es_CO') : $price,
            'precio_anterior' => $watch->kind === 'price_drop' && $watch->threshold !== null ? number_format((float) $watch->threshold, 2, '.', '') : '',
            'url' => (string) ($product->permalink ?? ''),
            'imagen' => (string) ($product->image_url ?? ''),
        ], fn ($v) => $v !== '');
    }

    /**
     * El aviso del navegador de una vigilancia `push`: a su suscripción, con el título y el texto del tipo (si el Liquid
     * guardado no se puede leer, los de fábrica), la foto del producto y el enlace a la ficha (el despachador lo vuelve
     * rastreado). Vale un día y reemplaza al anterior del mismo aviso (`topic`).
     *
     * @param  array{enabled: bool, channels: list<string>, templates: array<string, array<string, mixed>>}  $settings
     */
    private function pushMessage(Workspace $workspace, ProductWatch $watch, \stdClass $product, array $settings): ?OutboundMessage
    {
        $sub = ShopperPushSubscription::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereKey((string) $watch->push_subscription_id)->first();
        if ($sub === null) {
            return null;
        }
        $vars = ['producto' => self::productVars($watch, $product, $workspace)];
        $contact = $watch->contact_id !== null ? Contact::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereKey($watch->contact_id)->first() : null;
        $texts = CommerceSettings::pushTexts($watch->kind, $settings['templates'][$watch->kind]['push'] ?? null);
        try {
            $title = $this->pushText->render($workspace, $contact, $texts['title'], $vars, PushPayload::TITLE_MAX);
            $body = $this->pushText->render($workspace, $contact, $texts['body'], $vars, PushPayload::BODY_MAX);
        } catch (InvalidArgumentException) {
            $defaults = CommerceSettings::pushTexts($watch->kind, null);
            $title = $this->pushText->render($workspace, $contact, $defaults['title'], $vars, PushPayload::TITLE_MAX);
            $body = $this->pushText->render($workspace, $contact, $defaults['body'], $vars, PushPayload::BODY_MAX);
        }
        $url = (string) ($product->permalink ?? '');
        $image = (string) ($product->image_url ?? '');

        return new OutboundMessage(
            workspaceId: $workspace->id,
            contactId: $watch->contact_id,
            channel: Channel::Push,
            kind: MessageKind::Marketing,
            sourceType: 'system',
            sourceId: $watch->publicId(),
            context: ['producto' => $vars['producto'], 'push' => [
                'title' => $title,
                'body' => $body,
                'url' => preg_match('#^https?://#i', $url) === 1 ? $url : null,
                'image' => str_starts_with(strtolower($image), 'https://') ? $image : null,
                'ttl' => ShopperPush::DEFAULT_TTL,
                'topic' => 'watch-'.strtolower(substr($watch->id, -8)),
            ]],
            idempotencyKey: 'watch:'.$watch->id,
            to: $sub->publicId(),
        );
    }

    /** @param array{enabled: bool, channels: list<string>, templates: array<string, array<string, mixed>>} $settings */
    private function template(Workspace $workspace, string $kind, string $channel, array $settings): ?string
    {
        $chosen = $settings['templates'][$kind][$channel] ?? null;
        if (is_string($chosen)) {
            $template = Template::findByPublicId($chosen) ?? Template::query()->find($chosen);
            if ($template !== null && $template->channel === $channel && $template->status !== 'archived') {
                return $template->publicId();
            }
        }
        $key = config("igr-commerce.watches.library_templates.{$kind}.{$channel}");
        if (! is_string($key) || TemplateLibrary::entry($key) === null) {
            return null;
        }

        return TemplateLibrary::install($workspace, $key)->publicId();
    }

    private function retryLater(ProductWatch $watch, string $reason, CarbonImmutable $now, ?CarbonImmutable $at = null): void
    {
        $watch->forceFill([
            'next_attempt_at' => $at ?? $now->addHours((int) config('igr-commerce.watches.retry_hours', 6)),
            'last_reason' => mb_substr($reason, 0, 64),
            'attempts' => $watch->attempts + ($at === null ? 1 : 0),
        ])->save();
    }
}
