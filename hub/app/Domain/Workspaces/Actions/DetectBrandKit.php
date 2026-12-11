<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Knowledge\Support\KnowledgeFailure;
use App\Domain\Knowledge\Support\WebFetcher;
use App\Domain\Onsite\Support\WidgetsCache;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandDetector;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Toma la marca de la web del negocio (modulos.md M01, 0.30.0): baja la portada con `WebFetcher` (`SafeHttp`, solo IP
 * públicas, redirecciones revisadas), hasta 3 hojas de estilo del mismo sitio y el primer logo confiable que se pueda
 * leer (`BrandLogo`: PNG sin metadatos). Corre en la cola (`DetectBrandKitJob`) al conectar el sitio o cuando la persona
 * lo pide, nunca durante la conexión.
 *
 * Solo **llena lo vacío**: el color si el negocio no tiene, el logo si no subió uno ni escribió su dirección. Lo que se
 * llenó queda en `detected.applied` para que la persona lo confirme o lo cambie en Configuración → Tu negocio.
 */
final class DetectBrandKit
{
    private const MAX_LOGO_TRIES = 3;

    public function __construct(private readonly WebFetcher $fetcher) {}

    /** @return array<string, mixed> lo que quedó en `brand_kit.detected` */
    public function handle(Workspace $workspace, string $url): array
    {
        $detected = ['url' => $url, 'at' => now()->toIso8601String(), 'status' => 'failed', 'color' => null, 'colors' => [],
            'logo_url' => null, 'logo_source' => null, 'applied' => [], 'reviewed' => false, 'running' => false];
        $png = null;
        try {
            $page = $this->fetcher->get($url);
            $found = BrandDetector::fromHtml($page['body'], $page['url']);
            $css = $found['css'];
            foreach ($found['stylesheets'] as $sheet) {
                try {
                    $css .= "\n".substr($this->fetcher->get($sheet, 'text/css,*/*;q=0.1')['body'], 0, BrandDetector::MAX_CSS_BYTES);
                } catch (KnowledgeFailure) {
                    // Una hoja que no se pudo bajar no impide leer el resto.
                }
            }
            $colors = BrandDetector::pickColors($found['theme_color'], $css);
            $detected['color'] = $colors['color'];
            $detected['colors'] = $colors['colors'];

            $tries = 0;
            foreach ($found['logos'] as $logo) {
                if ($detected['logo_url'] === null) {
                    // La primera que se encontró, aunque sea solo una sugerencia (og:image), para mostrarla.
                    $detected['logo_url'] = $logo['url'];
                    $detected['logo_source'] = $logo['source'];
                }
                if (! in_array($logo['source'], BrandDetector::TRUSTED_SOURCES, true) || $tries >= self::MAX_LOGO_TRIES) {
                    continue;
                }
                $tries++;
                $png = $this->download($logo['url']);
                if ($png !== null) {
                    $detected['logo_url'] = $logo['url'];
                    $detected['logo_source'] = $logo['source'];
                    break;
                }
            }
            $detected['status'] = $detected['color'] !== null || $detected['logo_url'] !== null ? 'ok' : 'empty';
        } catch (KnowledgeFailure $e) {
            $detected['error'] = $e->reason;
        } catch (Throwable $e) {
            // Nunca con la URL completa en el log: solo el host.
            Log::warning('igr.brand_kit.detect_failed', ['workspace' => $workspace->id, 'host' => parse_url($url, PHP_URL_HOST), 'error' => $e::class]);
            $detected['error'] = 'crashed';
        }

        return DB::transaction(function () use ($workspace, $detected, $png): array {
            /** @var Workspace $fresh */
            $fresh = Workspace::query()->lockForUpdate()->findOrFail($workspace->id);
            $kit = BrandKit::raw($fresh);
            $previous = is_array($kit['detected'] ?? null) ? $kit['detected'] : [];
            if ($detected['color'] !== null && BrandKit::color($fresh) === null) {
                $kit['color'] = $detected['color'];
                $detected['applied'][] = 'color';
            }
            if ($png !== null && BrandKit::logoFile($fresh) === null && trim(BusinessProfile::for($fresh)['logo_url']) === '') {
                $kit['logo'] = BrandLogo::store($fresh->id, $png);
                $detected['applied'][] = 'logo';
            }
            // Nada que confirmar si no se llenó nada; si se llenó, se pregunta otra vez aunque antes lo hubiera revisado.
            $detected['reviewed'] = $detected['applied'] === [] ? (bool) ($previous['reviewed'] ?? false) : false;
            $kit['detected'] = $detected;
            $fresh->forceFill(['brand_kit' => $kit])->save();
            $workspace->setRawAttributes($fresh->getAttributes(), true);
            if (in_array('color', $detected['applied'], true)) {
                WidgetsCache::bump($fresh->id);
            }

            return $detected;
        });
    }

    /** El PNG del logo si la dirección trae una imagen que sirve, o null. */
    private function download(string $url): ?string
    {
        try {
            $file = $this->fetcher->get($url, 'image/png,image/jpeg,image/webp,image/gif;q=0.9,*/*;q=0.1');
        } catch (KnowledgeFailure) {
            return null;
        }
        $prepared = BrandLogo::prepare($file['body']);

        return $prepared['ok'] ? $prepared['png'] : null;
    }
}
