<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Push;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Recommendations\Models\ProductWatch;
use App\Domain\Recommendations\Support\VisitorResolver;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de los avisos del navegador a compradores (0.57.0, modulos.md M07, cumplimiento.md §10.8).
 *
 * - Encendido (`enabledFor`): el sitio es una tienda WooCommerce conectada, el plan trae el módulo `onsite` y el
 *   negocio lo prendió (`workspaces.settings.push.enabled`, apagado de fábrica).
 * - Ajustes (`settings`, `normalize`, `save`): dónde se pregunta (`ask.cart`, `ask.watch`) y los textos de la tarjeta.
 * - Suscripciones (`subscribe`, `unsubscribe`, `expire`, `forContact`): una por navegador y sitio; el permiso se
 *   registra como consentimiento `push` de marketing solo cuando ese navegador ya es de un contacto (si no, la prueba
 *   queda en la suscripción y se registra al ligarlo). Cada navegador (`aid`) tiene hasta `PER_ANON_MAX` activas.
 * - Topes (`PUSH_PER_DAY`, `PUSH_PER_WEEK`, `PushCaps`): por suscripción, aparte del cupo de marketing del contacto.
 */
final class ShopperPush
{
    public const SOURCES = ['cart', 'watch', 'prompt'];

    public const BROWSERS = ['chrome', 'edge', 'firefox', 'samsung', 'opera', 'other'];

    public const PLATFORMS = ['android', 'windows', 'mac', 'linux', 'other'];

    /** Suscripciones activas por navegador (`aid`) y sitio: las más viejas pasan a `unsubscribed`. */
    public const PER_ANON_MAX = 5;

    public const PUSH_PER_DAY = 1;

    public const PUSH_PER_WEEK = 3;

    /** Versión del service worker del plugin (`/?igr_sw=1`): el navegador lo vuelve a registrar cuando cambia. */
    public const SW_VERSION = 1;

    /** Topes de los textos de la tarjeta que pregunta en la tienda. */
    public const LIMITS = ['title' => 60, 'body' => 160, 'button' => 24];

    /** Lo que se guarda del texto que vio la persona al aceptar (la prueba del permiso). */
    public const CONSENT_TEXT_MAX = 500;

    /** Días que se guardan las suscripciones vencidas o dadas de baja (`igr:retention:purge`). */
    public const RETENTION_DAYS = 30;

    /** El aviso del carrito vale medio día: después ya no sirve (`TTL` del servicio de push). */
    public const CART_TTL = 43200;

    public const DEFAULT_TTL = 86400;

    public static function enabledFor(Site $site, ?Workspace $workspace = null): bool
    {
        if (! $site->can(SiteCapabilities::PUSH) || ! $site->isActive()) {
            return false;
        }
        $workspace ??= Workspace::query()->find($site->workspace_id);

        return $workspace !== null && app(Entitlements::class)->allows($workspace, 'onsite') && self::settings($workspace)['enabled'];
    }

    /** Por qué el negocio no puede usarlo: `no_store` (sin tienda WooCommerce conectada), `plan` (sin `onsite`) o null. */
    public static function unavailableReason(Workspace $workspace): ?string
    {
        $store = Site::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->whereCan(SiteCapabilities::PUSH)
            ->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->exists();
        if (! $store) {
            return 'no_store';
        }

        return app(Entitlements::class)->allows($workspace, 'onsite') ? null : 'plan';
    }

    /** @return array{enabled: bool, ask: array{cart: bool, watch: bool}, prompt: array{title: string, body: string, accept: string, dismiss: string}} */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'ask' => ['cart' => true, 'watch' => true],
            'prompt' => [
                'title' => __('¿Te avisamos?'),
                'body' => __('Te mandamos un aviso si tu carrito se queda esperando o si baja el precio de lo que viste.'),
                'accept' => __('Sí, avísame'),
                'dismiss' => __('Ahora no'),
            ],
        ];
    }

    /** @return array{enabled: bool, ask: array{cart: bool, watch: bool}, prompt: array{title: string, body: string, accept: string, dismiss: string}} */
    public static function settings(Workspace $workspace): array
    {
        $stored = $workspace->setting('push', []);

        return self::normalize(is_array($stored) ? $stored : []);
    }

    /**
     * Lo guardado (o lo recibido ya validado) con los valores de fábrica en lo que falte y los textos dentro de sus topes.
     *
     * @param  array<string, mixed>  $input
     * @return array{enabled: bool, ask: array{cart: bool, watch: bool}, prompt: array{title: string, body: string, accept: string, dismiss: string}}
     */
    public static function normalize(array $input): array
    {
        $defaults = self::defaults();
        $ask = is_array($input['ask'] ?? null) ? $input['ask'] : [];
        $prompt = is_array($input['prompt'] ?? null) ? $input['prompt'] : [];
        $text = function (string $key, int $max) use ($prompt, $defaults): string {
            $value = is_string($prompt[$key] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $prompt[$key])) : '';

            return $value === '' ? $defaults['prompt'][$key] : mb_substr($value, 0, $max);
        };

        return [
            'enabled' => ($input['enabled'] ?? false) === true,
            'ask' => [
                'cart' => is_bool($ask['cart'] ?? null) ? $ask['cart'] : $defaults['ask']['cart'],
                'watch' => is_bool($ask['watch'] ?? null) ? $ask['watch'] : $defaults['ask']['watch'],
            ],
            'prompt' => [
                'title' => $text('title', self::LIMITS['title']),
                'body' => $text('body', self::LIMITS['body']),
                'accept' => $text('accept', self::LIMITS['button']),
                'dismiss' => $text('dismiss', self::LIMITS['button']),
            ],
        ];
    }

    /**
     * Guarda los ajustes (con la fila del espacio de trabajo bloqueada) y renueva la caché de `widgets.json`.
     *
     * @param  array<string, mixed>  $input
     * @return array{enabled: bool, ask: array{cart: bool, watch: bool}, prompt: array{title: string, body: string, accept: string, dismiss: string}}
     */
    public static function save(Workspace $workspace, array $input): array
    {
        $settings = self::normalize($input);
        DB::transaction(function () use ($workspace, $settings): void {
            /** @var Workspace $locked */
            $locked = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $all = is_array($locked->settings) ? $locked->settings : [];
            $all['push'] = $settings;
            $locked->forceFill(['settings' => $all])->save();
            $workspace->setRawAttributes($locked->getAttributes(), true);
        });
        WidgetsCache::bump($workspace->id);

        return $settings;
    }

    /**
     * El cuerpo de `POST /p/{clave}/push/subscribe` revisado, o null si no sirve (`422 invalid_request`).
     *
     * @param  array<string, mixed>  $body
     * @return array{endpoint: string, p256dh: string, auth: string, aid: string|null, source: string, page_url: string|null, old_endpoint: string|null, text: string|null, browser: string, platform: string}|null
     */
    public static function input(array $body, ?string $userAgent): ?array
    {
        $keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];
        $source = $body['source'] ?? null;
        if (! PushEndpoint::allowed($body['endpoint'] ?? null) || ! PushEndpoint::validKey($keys['p256dh'] ?? null, PushEndpoint::P256DH_BYTES)
            || ! PushEndpoint::validKey($keys['auth'] ?? null, PushEndpoint::AUTH_BYTES) || ! is_string($source) || ! in_array($source, self::SOURCES, true)) {
            return null;
        }
        $old = $body['old_endpoint'] ?? null;
        if ($old !== null && ! PushEndpoint::allowed($old)) {
            return null;
        }
        $text = is_string($body['text'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', strip_tags($body['text']))) : '';

        return [
            'endpoint' => (string) $body['endpoint'],
            'p256dh' => (string) $keys['p256dh'],
            'auth' => (string) $keys['auth'],
            'aid' => VisitorResolver::cleanAnonymousId($body['aid'] ?? null),
            'source' => $source,
            'page_url' => self::pageUrl($body['page_url'] ?? null),
            'old_endpoint' => is_string($old) && $old !== $body['endpoint'] ? $old : null,
            'text' => $text === '' ? null : mb_substr($text, 0, self::CONSENT_TEXT_MAX),
        ] + PushEndpoint::device($userAgent);
    }

    /**
     * Crea o reactiva la suscripción del navegador (por el HMAC del endpoint en el sitio). Liga el contacto del `aid` y,
     * si lo hay, registra el consentimiento `push` de marketing. Corre dentro del espacio de trabajo del sitio.
     *
     * **Renovación** (`old_endpoint`, el service worker en `pushsubscriptionchange`): se actualiza **esa misma**
     * suscripción con el endpoint y las llaves nuevas, y conserva su contacto, su `aid`, su fuente, la prueba del
     * consentimiento y los avisos de producto ligados (llega con `source: prompt` y sin `aid`). Si el endpoint nuevo ya
     * tenía su propia fila, sus avisos de producto pasan a la renovada y esa fila se borra. Un `aid` ausente nunca borra
     * el que ya estaba.
     *
     * @param  array{endpoint: string, p256dh: string, auth: string, aid: string|null, source: string, page_url: string|null, old_endpoint: string|null, text: string|null, browser: string, platform: string}  $input
     */
    public static function subscribe(Site $site, array $input): ShopperPushSubscription
    {
        $workspace = Workspace::query()->findOrFail($site->workspace_id);
        $now = CarbonImmutable::now();
        $hash = PushEndpoint::hash($input['endpoint']);
        $contactId = $input['aid'] !== null ? app(VisitorResolver::class)->fromAnonymous($input['aid']) : null;
        $attempt = function () use ($site, $input, $hash, $contactId, $now): array {
            return DB::transaction(function () use ($site, $input, $hash, $contactId, $now): array {
                $sub = self::byHash($site, $hash, lock: true);
                $old = $input['old_endpoint'] !== null ? self::byHash($site, PushEndpoint::hash($input['old_endpoint']), lock: true) : null;
                $renewal = $old !== null && $old->id !== $sub?->id;
                if ($renewal && $sub !== null) {
                    // El endpoint nuevo ya estaba suscrito por separado: queda una sola, la de antes.
                    ProductWatch::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)
                        ->where('push_subscription_id', $sub->id)->update(['push_subscription_id' => $old->id]);
                    $sub->delete();
                }
                if ($renewal) {
                    $sub = $old;
                }
                $sub ??= new ShopperPushSubscription;
                $before = $sub->exists ? $sub->contact_id : null;
                // Quien se dio de baja con el enlace del aviso sigue de baja aunque el navegador renueve la suscripción.
                $off = $renewal && $sub->status === 'unsubscribed';
                $sub->forceFill([
                    'workspace_id' => $site->workspace_id,
                    'site_id' => $site->id,
                    'contact_id' => $renewal ? ($sub->contact_id ?? $contactId) : ($contactId ?? $sub->contact_id),
                    'anonymous_id' => $input['aid'] ?? $sub->anonymous_id,
                    'endpoint' => $input['endpoint'],
                    'endpoint_hash' => $hash,
                    'keys' => ['p256dh' => $input['p256dh'], 'auth' => $input['auth']],
                    'browser' => $input['browser'],
                    'platform' => $input['platform'],
                    'status' => $off ? 'unsubscribed' : 'active',
                    'failures' => 0,
                    'ended_at' => $off ? $sub->ended_at : null,
                ]);
                if (! $renewal || ! $sub->exists) {
                    $sub->forceFill([
                        'source' => $input['source'],
                        'consent' => ['text' => $input['text'], 'page_url' => $input['page_url'], 'granted_at' => $now->toIso8601String()],
                    ]);
                }
                $sub->save();

                return [$sub, $renewal, $renewal && $before !== null];
            });
        };
        try {
            [$sub, $renewed, $kept] = $attempt();
        } catch (UniqueConstraintViolationException) {
            [$sub, $renewed, $kept] = $attempt(); // otra petición del mismo navegador la creó al mismo tiempo: ahora se reactiva
        }
        if ($sub->anonymous_id !== null) {
            self::trimBrowser($site, $sub->anonymous_id, $now);
        }
        // Una renovación de una suscripción que ya era de alguien no es un permiso nuevo: el consentimiento ya está.
        if ($sub->contact_id !== null && ! $kept && $sub->isActive()) {
            $at = $renewed ? CarbonImmutable::parse((string) ($sub->consent['granted_at'] ?? $now->toIso8601String())) : $now;
            self::grantConsent($workspace, $sub, $sub->contact_id, $at);
        }

        return $sub;
    }

    /**
     * La baja: `unsubscribed` y, si el contacto ya no tiene otra activa, la revocación del consentimiento `push` (solo ese
     * canal). Repetirla no hace nada.
     */
    public static function unsubscribe(ShopperPushSubscription $sub, string $reason): void
    {
        if (! $sub->isActive()) {
            return;
        }
        $now = CarbonImmutable::now();
        $sub->forceFill(['status' => 'unsubscribed', 'ended_at' => $now])->save();
        $contactId = $sub->contact_id;
        if ($contactId === null || self::activeQuery($sub->workspace_id)->where('contact_id', $contactId)->exists()) {
            return;
        }
        $workspace = Workspace::query()->find($sub->workspace_id);
        if ($workspace !== null) {
            // En el espacio de trabajo de la suscripción, aunque se llame desde fuera de uno (un comando o un job).
            app(CurrentWorkspace::class)->run($workspace, fn () => app(RecordConsent::class)->handle($workspace, $contactId, 'push', 'marketing', 'revoked',
                'push:'.mb_substr($reason, 0, 40), null, $now, [
                    'subscription' => $sub->publicId(),
                    'browser' => $sub->browser,
                    'platform' => $sub->platform,
                ]));
        }
    }

    /** El servicio de push dijo que la suscripción ya no existe (404/410): el navegador quitó el permiso o la borró. */
    public static function expire(ShopperPushSubscription $sub): void
    {
        if ($sub->isActive()) {
            $sub->forceFill(['status' => 'expired', 'ended_at' => now()])->save();
        }
    }

    /**
     * Las suscripciones activas de una persona: las suyas y las de sus navegadores (`anonymous_id` en sus identidades)
     * que todavía no eran de nadie, que quedan ligadas a ella (con el consentimiento de la prueba que dejó). La más nueva
     * primero; `$siteId` limita a un sitio.
     *
     * @return Collection<int, ShopperPushSubscription>
     */
    public static function forContact(Contact $contact, ?string $siteId = null): Collection
    {
        $aids = app(VisitorResolver::class)->anonymousIds($contact->id, 50);
        $subs = self::activeQuery($contact->workspace_id)
            ->where(fn ($q) => $q->where('contact_id', $contact->id)
                ->orWhere(fn ($q) => $q->whereNull('contact_id')->whereIn('anonymous_id', $aids === [] ? ['-'] : $aids)))
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId))
            ->orderByDesc('updated_at')->orderByDesc('id')->limit(20)->get();
        $workspace = null;
        foreach ($subs as $sub) {
            if ($sub->contact_id === null) {
                $sub->forceFill(['contact_id' => $contact->id])->save();
                $workspace ??= Workspace::query()->find($contact->workspace_id);
                if ($workspace !== null) {
                    self::grantConsent($workspace, $sub, $contact->id, CarbonImmutable::parse((string) ($sub->consent['granted_at'] ?? $sub->created_at ?? now())));
                }
            }
        }

        return $subs->values();
    }

    /** Una suscripción del espacio de trabajo por su ID público (`sps_…`), en el estado que esté. */
    public static function find(string $workspaceId, ?string $publicId): ?ShopperPushSubscription
    {
        $id = PrefixedId::decode(ShopperPushSubscription::ID_PREFIX, $publicId);

        return $id === null ? null : ShopperPushSubscription::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->whereKey($id)->first();
    }

    /**
     * La suscripción activa de ese sitio que nombra el `token` de `subscribe` (el `push_token` del «avísame»), o null si
     * el token no es de ese sitio, la suscripción ya no está activa o el push está apagado.
     */
    public static function fromToken(Site $site, mixed $token): ?ShopperPushSubscription
    {
        $publicId = PushToken::verify($site, $token);
        if ($publicId === null) {
            return null;
        }
        $sub = self::find($site->workspace_id, $publicId);

        return $sub !== null && $sub->isActive() && $sub->site_id === $site->id ? $sub : null;
    }

    /** Un clic humano en el enlace de un aviso (`/c/{code}`): la suscripción lo anota. */
    public static function clicked(Message $message): void
    {
        $sub = self::find($message->workspace_id, is_string($message->payload['to'] ?? null) ? $message->payload['to'] : null);
        $sub?->forceFill(['last_clicked_at' => now()])->save();
    }

    /**
     * `push` de `widgets.json` (api-connector.md §8.3): la llave pública del sitio, dónde preguntar, los textos de la
     * tarjeta y la dirección para suscribirse. Solo con el push encendido y el plugin 0.1.20 o más nuevo.
     *
     * @return array{key: string, ask: array{cart: bool, watch: bool}, prompt: array{title: string, body: string, accept: string, dismiss: string}, subscribe: string}|null
     */
    public static function widget(Site $site, Workspace $workspace): ?array
    {
        if (PluginRelease::behind($site, PluginRelease::SHOPPER_PUSH) || ! self::enabledFor($site, $workspace)) {
            return null;
        }
        $key = ShopperPushAccounts::vapid(ShopperPushAccounts::for($site))['publicKey'] ?? null;
        if ($key === null) {
            return null;
        }
        $settings = self::settings($workspace);
        // En «Avísame» solo se ofrece si los avisos de producto están encendidos y con el navegador entre sus canales.
        $watches = (CommerceSettings::query()->withoutGlobalScopes()->find($workspace->id) ?? new CommerceSettings(['workspace_id' => $workspace->id]))->watchSettings();
        $settings['ask']['watch'] = $settings['ask']['watch'] && $watches['enabled'] && in_array('push', $watches['channels'], true);

        return [
            'key' => $key,
            'ask' => $settings['ask'],
            'prompt' => $settings['prompt'],
            'subscribe' => rtrim((string) config('igr.urls.ingest'), '/').'/p/'.$site->public_key.'/push/subscribe',
        ];
    }

    /**
     * `push` de la raíz de `GET /v1/s/config` (api-connector.md §5.1): lo que el plugin necesita para el service worker.
     *
     * @return array{public_key: string, sw_version: int}|null
     */
    public static function config(Site $site, ?Workspace $workspace = null): ?array
    {
        if (! self::enabledFor($site, $workspace)) {
            return null;
        }
        $key = ShopperPushAccounts::vapid(ShopperPushAccounts::for($site))['publicKey'] ?? null;

        return $key === null ? null : ['public_key' => $key, 'sw_version' => self::SW_VERSION];
    }

    /**
     * «Avisos del navegador» en el perfil (bloque de consentimiento): cuántas activas y de qué navegador. Sin endpoints.
     *
     * @return array{active: int, browsers: list<array{browser: string, platform: string, source: string, since: string|null}>}
     */
    public static function summary(Contact $contact): array
    {
        $subs = self::activeQuery($contact->workspace_id)->where('contact_id', $contact->id)->orderByDesc('created_at')->limit(20)
            ->get(['id', 'browser', 'platform', 'source', 'created_at', 'site_id']);
        $tz = (string) ($contact->getAttribute('timezone') ?: 'America/Bogota');
        $browsers = [];
        foreach ($subs as $s) {
            $browsers[] = ['browser' => $s->browser, 'platform' => $s->platform, 'source' => $s->source, 'since' => $s->created_at?->setTimezone($tz)->toDateString()];
        }

        return ['active' => count($browsers), 'browsers' => $browsers];
    }

    /** @return Builder<ShopperPushSubscription> */
    public static function activeQuery(string $workspaceId): Builder
    {
        return ShopperPushSubscription::query()->withoutGlobalScopes()->where('workspace_id', $workspaceId)->where('status', 'active');
    }

    private static function byHash(Site $site, string $hash, bool $lock = false): ?ShopperPushSubscription
    {
        return ShopperPushSubscription::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)
            ->where('endpoint_hash', $hash)->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    /** Cada navegador tiene hasta `PER_ANON_MAX` activas en el sitio: las más viejas se dan de baja. */
    private static function trimBrowser(Site $site, string $anonymousId, CarbonImmutable $now): void
    {
        $extra = self::activeQuery($site->workspace_id)->where('site_id', $site->id)->where('anonymous_id', $anonymousId)
            ->orderByDesc('updated_at')->orderByDesc('id')->offset(self::PER_ANON_MAX)->limit(100)->pluck('id')->all();
        if ($extra !== []) {
            ShopperPushSubscription::query()->withoutGlobalScopes()->where('workspace_id', $site->workspace_id)->whereIn('id', $extra)
                ->update(['status' => 'unsubscribed', 'ended_at' => $now, 'updated_at' => $now]);
        }
    }

    private static function grantConsent(Workspace $workspace, ShopperPushSubscription $sub, string $contactId, CarbonImmutable $at): void
    {
        $consent = (array) ($sub->consent ?? []);
        app(CurrentWorkspace::class)->run($workspace, fn () => app(RecordConsent::class)->handle($workspace, $contactId, 'push', 'marketing', 'granted',
            'push:'.$sub->source, null, $at, array_filter([
                'subscription' => $sub->publicId(),
                'text' => $consent['text'] ?? null,
                'page_url' => $consent['page_url'] ?? null,
                'browser' => $sub->browser,
                'platform' => $sub->platform,
            ], fn ($v) => $v !== null)));
    }

    /** La página donde aceptó, sin la consulta ni el ancla (pueden traer datos de la persona). */
    private static function pageUrl(mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 2000) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ! isset($parts['host'])) {
            return null;
        }

        return mb_substr($scheme.'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/'), 0, 500);
    }
}
