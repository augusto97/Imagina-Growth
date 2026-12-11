<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Http\Public;

use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\WidgetImages;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Response;

/**
 * GET /p/wi/{wg_…}/{nombre}: la imagen subida para un widget (0.34.0, W11, `WidgetImages`). Pública como el widget
 * mismo, con caché larga (el nombre es al azar y no cambia); 404 si el widget ya no existe. Un widget archivado la
 * sigue sirviendo: su copia (`duplicate`) usa la misma URL.
 */
final class WidgetImageController
{
    public function __invoke(WidgetImages $images, string $widget, string $name): Response
    {
        $id = PrefixedId::decode(OnsiteWidget::ID_PREFIX, $widget);
        $model = $id !== null ? OnsiteWidget::withoutWorkspaceScope()->whereKey($id)->first() : null;
        if (! $model instanceof OnsiteWidget || ! WidgetImages::validName($name)) {
            return response('', 404);
        }
        $path = WidgetImages::dir($model).'/'.$name;
        if (! $images->disk()->exists($path)) {
            return response('', 404);
        }

        return response((string) $images->disk()->get($path), 200, [
            'Content-Type' => str_ends_with($name, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
