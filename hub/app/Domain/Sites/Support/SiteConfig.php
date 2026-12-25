<?php

declare(strict_types=1);

namespace App\Domain\Sites\Support;

use App\Domain\Commerce\Support\EarlyCapture;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Consent\Support\ConsentMode;
use App\Domain\HelpPage\Support\HelpLinks;
use App\Domain\Loyalty\Models\LoyaltyProgram;
use App\Domain\Loyalty\Models\LoyaltyReward;
use App\Domain\Loyalty\Models\LoyaltyTier;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Messaging\Push\ShopperPush;
use App\Domain\Recommendations\Models\CommerceSettings;
use App\Domain\Referrals\Support\UniqueCodes;
use App\Domain\Reviews\Support\ProductQa;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;

/**
 * Lo que el dueño decide en el panel y el plugin tiene que saber (la parte de `/v1/s/config` que cambia con los ajustes,
 * api-connector.md §5.1). `igr:sites:push-config` compara la huella de hoy con la que el plugin leyó la última vez y, si
 * cambió, le avisa que la vuelva a leer (0.78.0): antes un ajuste tardaba hasta un día en verse en la tienda.
 *
 * Todo lo de aquí debe salir igual mientras nadie cambie nada: una hora o un número al azar avisaría en cada pasada.
 */
final class SiteConfig
{
    /** El plugin lee la configuración cada día: con más tiempo, la huella ya no dice nada. */
    private const KEEP_DAYS = 7;

    public function __construct(private readonly ConsentTexts $consentTexts) {}

    /**
     * Lo que vale en cualquier web (0.95.0): lo lee el plugin y también la línea de código (`Web\WebLineFile`).
     *
     * @return array{workspace: array{id: string, name: string, country: string|null, timezone: string|null, currency: string|null, locale: string|null}, consent: array{mode: string, privacy_policy_url: string|null}, measurement: array{mode: string, pixels: array<string, string>}}
     */
    public function shared(Workspace $ws): array
    {
        return [
            'workspace' => [
                'id' => $ws->publicId(),
                'name' => $ws->name,
                'country' => $ws->country,
                'timezone' => $ws->timezone,
                'currency' => $ws->currency,
                'locale' => $ws->locale,
            ],
            'consent' => [
                'mode' => ConsentMode::chosen($ws),
                'privacy_policy_url' => $ws->getAttribute('privacy_policy_url'),
            ],
            'measurement' => $this->measurement(),
        ];
    }

    /** @return array<string, mixed> */
    public function for(Site $site, Workspace $ws): array
    {
        $shared = $this->shared($ws);

        // El orden de las claves es parte de la huella (`hash`): cambiarlo le avisa a todas las tiendas.
        return [
            'workspace' => $shared['workspace'],
            // La captura temprana la decide el espacio de trabajo (cumplimiento.md §3.2), no el valor por defecto del sitio.
            'settings' => array_replace($site->effectiveSettings(), ['early_capture' => EarlyCapture::enabled($ws)]),
            'consent' => $shared['consent'] + ['texts' => $this->consentTexts->current($ws)],
            'measurement' => $shared['measurement'],
            'onsite' => $this->onsite($site, $ws),
            'loyalty' => ['free_shipping_tiers' => $this->freeShippingTiers()],
            // Avisos del navegador (0.57.0): la llave pública VAPID del sitio y la versión del service worker, o null.
            'push' => ShopperPush::config($site, $ws),
            // La página de ayuda y el formulario de peticiones, quejas y reclamos (0.91.0, plugin 0.1.32): null lo que esté apagado.
            'help' => HelpLinks::forStore($ws),
        ];
    }

    /** @param  array<string, mixed>  $config  lo que devuelve `for()` */
    public static function hash(array $config): string
    {
        return hash('sha256', (string) json_encode($config));
    }

    /**
     * La huella que leyó el plugin y la última de la que ya se le avisó.
     *
     * @return array{read?: string, told?: string}
     */
    public static function seen(Site $site): array
    {
        $seen = Cache::get(self::key($site));

        return is_array($seen) ? $seen : [];
    }

    /** @param  'read'|'told'  $what */
    public static function remember(Site $site, string $what, string $hash): void
    {
        Cache::put(self::key($site), [$what => $hash] + self::seen($site), now()->addDays(self::KEEP_DAYS));
    }

    private static function key(Site $site): string
    {
        return 'ws:'.$site->workspace_id.':site-config:'.$site->id;
    }

    /**
     * Módulos de la Fase 3 que el plugin pinta solo si están activos en el hub
     * (api-connector.md §5.1, connector/CLAUDE.md §10): «Gana N puntos» y «Mis
     * recompensas» con el programa de fidelización activo, «Usar saldo» también
     * (el saldo es parte del programa), «avísame» si los avisos están encendidos y, desde la 0.34.0 (W8, plugin
     * 0.1.12), las recomendaciones solas en la ficha y en el carrito. Desde la 0.56.0 (plugin 0.1.19):
     * `points_checkout`, el canje de puntos en el checkout (programa activo con alguna recompensa activa que no sea de
     * saldo), y `affiliate_codes`, el código de un solo uso por clic (algún afiliado activo con códigos únicos). Un
     * plugin anterior ignora las claves nuevas.
     * `product_qa` (0.56.0, plugin 0.1.19): las preguntas de la ficha, con reseñas en el plan y la función encendida.
     * `push` (0.57.0, plugin 0.1.20): los avisos del navegador (`ShopperPush::enabledFor`: tienda, plan y encendido).
     *
     * @return array{loyalty: bool, wallet: bool, product_watch: bool, reco_product: bool, reco_cart: bool, points_checkout: bool, affiliate_codes: bool, product_qa: bool, push: bool}
     */
    private function onsite(Site $site, Workspace $ws): array
    {
        $program = LoyaltyProgram::query()->where('status', 'active')->first();
        $loyalty = $program !== null;
        $commerce = CommerceSettings::current();

        return [
            'loyalty' => $loyalty,
            'wallet' => $loyalty,
            'product_watch' => $commerce->watchSettings()['enabled'],
        ] + $commerce->autoRecommendations() + [
            'points_checkout' => $program !== null && LoyaltyReward::query()->where('program_id', $program->id)->where('status', 'active')->where('kind', '!=', 'wallet')->exists(),
            'affiliate_codes' => UniqueCodes::anyEnabled(),
            'product_qa' => ProductQa::enabledFor($ws),
            'push' => ShopperPush::enabledFor($site, $ws),
        ];
    }

    /**
     * Los niveles VIP con envío gratis (0.78.0, plugin 0.1.27): el plugin se lo da en el checkout a quien tenga uno de
     * estos niveles (`customer.set_tier` ya le dejó el suyo a cada cliente). Solo los que el negocio confirmó, porque
     * ese costo es suyo. Con el programa en pausa, ninguno.
     *
     * @return list<string>
     */
    private function freeShippingTiers(): array
    {
        $program = LoyaltyProgram::query()->where('status', 'active')->first();
        if ($program === null) {
            return [];
        }

        return array_values(LoyaltyTier::query()->where('program_id', $program->id)->orderBy('rank')->get()
            ->filter(fn (LoyaltyTier $tier) => $tier->givesFreeShipping())
            ->map(fn (LoyaltyTier $tier) => $tier->publicId())->all());
    }

    /**
     * Píxeles del modo «completo» (api-connector.md §5.1). El ID del píxel es
     * público; los tokens de las APIs nunca salen del hub.
     *
     * @return array{mode: string, pixels: array<string, string>}
     */
    private function measurement(): array
    {
        $pixels = AdDestination::sitePixels(AdDestination::query()->where('status', 'active')->orderBy('id')->get(['id', 'platform', 'mode', 'pixel_id']));

        return ['mode' => $pixels === [] ? 'server_only' : 'full', 'pixels' => $pixels];
    }
}
