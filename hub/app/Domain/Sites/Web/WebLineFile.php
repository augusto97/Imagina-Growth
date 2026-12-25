<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Consent\Support\OwnBanner;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\SiteConfig;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * `web.js`, lo que carga la línea de código (0.95.0, docs/api-connector.md §8.5): la configuración que en WordPress imprime el plugin
 * (`PageData::config()` del connector) y dónde está lo demás. Sale de `SiteConfig::shared()`, lo mismo que lee el plugin: un ajuste del panel no puede
 * valer en WordPress y no aquí. Es igual para todos los visitantes y no pasa de 2 KB comprimido.
 */
final class WebLineFile
{
    /** Por red y por minuto, como `widgets.json`. */
    public const PER_MINUTE = 240;

    /** Lo de `SiteConfig::for()` que la línea también lleva. */
    public const SHARED = ['workspace.country', 'workspace.currency', 'consent.mode', 'consent.privacy_policy_url', 'measurement.mode', 'measurement.pixels'];

    /** Lo que no, y por qué. Un ajuste nuevo del plugin obliga a decidir en cuál de las dos va (`WebLineFileTest`). */
    public const NOT_HERE = [
        'El navegador se identifica con la clave pública de la web.' => ['workspace.id'],
        'Viaja ya resuelto en cada widget que lo usa (widgets.json).' => ['workspace.name', 'workspace.timezone', 'workspace.locale', 'consent.texts'],
        'Es del pago, los pedidos y los usuarios que el plugin lee dentro de WordPress.' => ['settings.paid_statuses', 'settings.cod_gateways', 'settings.cod_paid_statuses', 'settings.offline_gateways',
            'settings.excluded_roles', 'settings.backfill_months', 'settings.early_capture'],
        'Se pinta dentro de la tienda o de Mi cuenta: sin el plugin no hay dónde (`SiteCapabilities`).' => ['onsite.loyalty', 'onsite.wallet', 'onsite.product_watch', 'onsite.reco_product', 'onsite.reco_cart',
            'onsite.points_checkout', 'onsite.affiliate_codes', 'onsite.product_qa', 'loyalty.free_shipping_tiers', 'help'],
        'Los avisos del navegador necesitan un archivo en el dominio de la web.' => ['onsite.push', 'push'],
    ];

    /** Un minuto en el hub y cinco en el navegador: un cambio se ve a los pocos minutos. */
    private const KEEP = 60;

    public function __construct(private readonly SiteConfig $config, private readonly CurrentWorkspace $current) {}

    public function for(Site $site, Workspace $workspace): string
    {
        $key = 'ws:'.$workspace->id.':web-line:'.$site->id.':'.WebBundles::version();
        try {
            $kept = Cache::get($key);
        } catch (Throwable) {
            $kept = null;
        }
        if (is_string($kept)) {
            return $kept;
        }
        $js = $this->current->run($workspace, fn (): string => $this->build($site, $workspace));
        try {
            Cache::put($key, $js, self::KEEP);
        } catch (Throwable) {
            // Sin caché se arma otra vez en la próxima petición.
        }

        return $js;
    }

    private function build(Site $site, Workspace $workspace): string
    {
        $line = [
            'd' => array_values(array_unique(array_map('strtolower', array_filter((array) $site->domains, 'is_string')))),
            's' => WebBundles::url(WebLine::origin($workspace), WebBundles::SCRIPT),
            'c' => $this->browser($site, $workspace),
        ];

        return str_replace('__IGR_LINE__', json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), WebBundles::line());
    }

    /**
     * Lo que en WordPress es `window.igrConfig`. No va lo que ahí no existe: Mi cuenta, los avisos del navegador ni la visita que despierta la cola.
     *
     * @return array<string, mixed>
     */
    private function browser(Site $site, Workspace $workspace): array
    {
        $shared = $this->config->shared($workspace);
        $origin = WebLine::origin($workspace);
        $numbers = WhatsAppNumber::connected($workspace);
        $pixels = array_filter(array_intersect_key($shared['measurement']['pixels'], ['meta' => true, 'tiktok' => true, 'google' => true]), fn (string $id): bool => preg_match('/^[A-Za-z0-9_-]{4,40}$/', $id) === 1);

        return array_filter([
            'siteId' => $site->publicId(),
            'siteKey' => $site->public_key,
            'endpoint' => WebLine::endpoint($workspace),
            'platform' => 'web',
            'web' => $site->platform,
            'consentMode' => $shared['consent']['mode'],
            'banner' => OwnBanner::shows($site, $shared['consent']['mode']) ? OwnBanner::texts($shared['consent']['privacy_policy_url']) : null,
            'country' => preg_match('/^[A-Z]{2}$/', (string) $shared['workspace']['country']) === 1 ? $shared['workspace']['country'] : null,
            'currency' => $site->currency ?: $shared['workspace']['currency'],
            // Los números conectados a la bandeja: son los que pueden decir de qué visita vino cada chat.
            'waRef' => ['enabled' => $numbers !== [], 'format' => '{text} (ref: {token})', 'numbers' => $numbers, 'widgets' => true],
            'widgetsUrl' => $origin.'/p/'.$site->public_key.'/widgets.json',
            'widgetsJs' => WebBundles::url($origin, WebBundles::RUNTIME),
        ] + ($pixels === [] ? [] : ['pixels' => $pixels, 'pixelsJs' => WebBundles::url($origin, WebBundles::PIXELS)]), fn (mixed $v): bool => $v !== null && $v !== '');
    }
}
