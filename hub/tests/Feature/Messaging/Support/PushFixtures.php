<?php

declare(strict_types=1);

namespace Tests\Feature\Messaging\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Messaging\Push\Models\ShopperPushSubscription;
use App\Domain\Messaging\Push\PushToken;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Minishlink\WebPush\VAPID;

/**
 * Avisos del navegador a compradores (0.57.0) para las pruebas: una tienda WooCommerce colombiana con el plugin 0.1.20,
 * los avisos encendidos y una persona (Ana) cuyo navegador es `anon-ana-12345`. Las llaves del navegador son de verdad
 * (P-256), así el driver cifra la carga como con un navegador real.
 *
 * @property User $owner
 * @property Workspace $ws
 * @property Site $site
 * @property string $secret
 * @property string $key
 */
trait PushFixtures
{
    public function pushSetUp(bool $enabled = true): void
    {
        $this->useIngestInfrastructure();
        config(['igr-messaging.links_url' => 'https://go.test']);
        $this->owner = $this->userWith2fa();
        $this->ws = $this->workspaceFor($this->owner);
        $this->ws->forceFill(['country' => 'CO', 'timezone' => 'America/Bogota'])->save();
        [$this->site, $this->secret] = $this->connectedSite($this->ws);
        $this->site->forceFill(['plugin_version' => '0.1.20'])->save();
        $this->key = $this->site->public_key;
        if ($enabled) {
            ShopperPush::save($this->ws, ['enabled' => true]);
        }
    }

    public function pushRun(callable $fn): mixed
    {
        return app(CurrentWorkspace::class)->run($this->ws->fresh(), $fn);
    }

    /** Ana, con su navegador ligado y, si se pide, cliente con un pedido (para el marketing). */
    public function pushContact(string $aid = 'anon-ana-12345', string $email = 'ana@ejemplo.com'): Contact
    {
        return $this->pushRun(function () use ($aid, $email) {
            $contact = Contact::query()->create([
                'workspace_id' => $this->ws->id, 'first_name' => 'Ana', 'country' => 'CO', 'lifecycle_stage' => 'customer', 'orders_count' => 1,
                'email' => $email, 'email_bidx' => BlindIndex::email($this->ws->id, $email),
            ]);
            ContactIdentity::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $contact->id, 'type' => 'anonymous_id', 'value' => $aid]);

            return $contact;
        });
    }

    /** @return array{p256dh: string, auth: string} llaves como las da el navegador (P-256 sin comprimir y 16 bytes) */
    public static function browserKeys(): array
    {
        return ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')];
    }

    /** @return array<string, mixed> el cuerpo de `subscribe` como lo manda el plugin */
    public static function pushBody(array $overrides = []): array
    {
        return $overrides + [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/'.Str::random(40),
            'keys' => self::browserKeys(),
            'aid' => 'anon-ana-12345',
            'source' => 'cart',
            'page_url' => 'https://tienda.co/carrito/?correo=ana@ejemplo.com#pago',
            'text' => '¿Te avisamos? Te mandamos un aviso si tu carrito se queda esperando.',
        ];
    }

    /** `POST /p/{clave}/push/subscribe` en `text/plain` desde la tienda (sin preflight), con un Chrome de Android. */
    public function pushSubscribe(array $body, string $origin = 'https://tienda.co', ?string $key = null): TestResponse
    {
        return $this->call('POST', '/p/'.($key ?? $this->key).'/push/subscribe', [], [], [], [
            'CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => $origin,
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36',
        ], json_encode($body));
    }

    /** Una suscripción activa creada por el endpoint público. */
    public function pushSubscription(array $overrides = []): ShopperPushSubscription
    {
        $res = $this->pushSubscribe(self::pushBody($overrides))->assertCreated();

        return $this->pushRun(fn () => ShopperPush::find($this->ws->id, $res->json('id')));
    }

    public function pushToken(ShopperPushSubscription $sub): string
    {
        return PushToken::issue($this->site, $sub->publicId());
    }

    /** @return list<object> los registros de consentimiento `push` del contacto */
    public function pushConsentEvents(Contact $contact): array
    {
        return DB::table('consent_events')->where('workspace_id', $this->ws->id)->where('contact_id', $contact->id)->where('channel', 'push')
            ->orderBy('created_at')->orderBy('id')->get()->all();
    }
}
