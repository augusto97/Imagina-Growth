<?php

declare(strict_types=1);

namespace App\Domain\Sites\Actions;

use App\Domain\Commerce\Feed\Support\FeedLookup;
use App\Domain\Sites\Alerts\BlockedBySite;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\DemoSite;
use App\Domain\Sites\Support\SiteCapabilities;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Sites\Support\SiteSignatures;
use App\Support\Hmac\RequestSignature;
use App\Support\Net\FirewallBlock;
use App\Support\Net\SafeHttp;
use App\Support\Net\SafeUrl;
use App\Support\Net\UnsafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Comando firmado del hub al sitio (api-connector.md §6). Firma v2 (método, ruta, consulta y nonce) si el plugin la
 * entiende y v1 si es anterior a la 0.1.4 (SiteSignatures::versionFor); el nonce del cuerpo es el mismo de la firma.
 *
 * Solo por HTTPS (0.42.0): un comando lleva datos de clientes y `secret.rotate` el secreto nuevo. Un `rest_url` guardado
 * con http:// (sitios conectados antes) se intenta por https:// en la misma dirección; si el sitio no tiene TLS, el
 * comando falla sin salir en claro. En local y en pruebas (`SafeUrl::allowsPrivate`) se permite http.
 */
final class SendSiteCommand
{
    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed> el campo `data` de la respuesta
     */
    public function handle(Site $site, string $command, array $args = [], ?string $signWith = null, int $timeout = 15): array
    {
        // La tienda de la demo no tiene un WordPress detrás: responde con su catálogo (0.59.0, nunca en producción).
        if (DemoSite::is($site)) {
            return DemoSite::answer($site, $command, $args);
        }
        // Sin plugin, los productos salen del catálogo que llegó en su archivo (0.95.0): la misma respuesta, con la fecha del dato (`as_of`).
        if ($command === 'product.lookup' && ($catalog = FeedLookup::answer($site, $args)) !== null) {
            return $catalog;
        }
        // Con la línea de código no hay a quién mandárselo (0.95.0). Quien llama pregunta antes con `$site->can()`; esto es lo que lo asegura.
        if ($site->secret === null || ! $site->can(SiteCapabilities::COMMANDS)) {
            throw SiteCommandRejected::noPlugin($site);
        }
        $url = self::secureUrl($site->commandsUrl() ?? throw new RuntimeException(__('El sitio no informó su URL de comandos.')));

        $nonce = RequestSignature::newNonce();
        $body = json_encode([
            'command' => $command,
            'args' => (object) $args,
            'request_id' => strtoupper((string) Str::ulid()),
            'nonce' => $nonce,
            'issued_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $signature = RequestSignature::sign(SiteSignatures::versionFor($site), $signWith ?? $site->secret, 'POST', $url, $body, nonce: $nonce);

        try {
            // `rest_url` lo informa el sitio: solo direcciones públicas, resueltas al enviar y sin redirecciones (S5).
            $request = SafeHttp::for($url);
        } catch (UnsafeUrl $e) {
            throw new RuntimeException(__('No se pudo contactar al sitio: :msg', ['msg' => $e->getMessage()]), 0, $e);
        }

        try {
            $response = $request->timeout($timeout)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'X-IGR-Signature' => $signature,
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (ConnectionException $e) {
            throw new RuntimeException(__('No se pudo contactar al sitio: :msg', ['msg' => $e->getMessage()]), 0, $e);
        }

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || ($json['ok'] ?? false) !== true) {
            $error = is_array($json) ? ($json['error']['message'] ?? $json['error']['code'] ?? null) : null;
            $code = is_array($json) && is_string($json['error']['code'] ?? null) ? $json['error']['code'] : null;
            // Sin un código del plugin, pudo responder un firewall: se dice qué permitir (0.85.0).
            $block = $code === null ? FirewallBlock::in($response) : null;
            if ($block !== null) {
                BlockedBySite::note($site, $block);
                throw new SiteCommandRejected(BlockedBySite::says($site, $block, $response->status()), null, $response->status(), $block);
            }
            throw new SiteCommandRejected(__('El sitio rechazó el comando :cmd (:status): :error', [
                'cmd' => $command, 'status' => $response->status(), 'error' => $error ?? 'sin detalle',
            ]), $code, $response->status());
        }
        BlockedBySite::clear($site);

        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** La URL de comandos por https://: una guardada con http:// sube a https:// (salvo en local y pruebas). */
    public static function secureUrl(string $url): string
    {
        if (SafeUrl::allowsPrivate() || ! str_starts_with(strtolower($url), 'http://')) {
            return $url;
        }

        return 'https://'.substr($url, 7);
    }
}
