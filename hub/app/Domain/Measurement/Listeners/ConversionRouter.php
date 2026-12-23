<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Listeners;

use App\Domain\Consent\Support\ConsentMode;
use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Conversions\ConversionInputFactory;
use App\Domain\Measurement\Conversions\Platforms\Ga4Target;
use App\Domain\Measurement\Conversions\TargetRegistry;
use App\Domain\Measurement\Enums\Platform;
use App\Domain\Measurement\Jobs\DeliverConversion;
use App\Domain\Measurement\Models\AdDestination;
use App\Domain\Measurement\Support\DestinationEvents;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Ingest\Events\EventIngested;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * ConversionRouter (hub/CLAUDE.md §11): por cada evento en vivo que tenga
 * equivalente en las plataformas, arma el payload de cada destino activo y lo
 * encola en conversions:{plataforma}.
 *
 * Reglas:
 *  - Nunca eventos importados ni del hub.
 *  - Consentimiento (cumplimiento.md §3.3): en modo estricto exige
 *    context.consent.marketing === true; en modo informado basta con que no
 *    sea false.
 *  - El event_id de la plataforma es el event_id de Imagina Growth, el mismo
 *    que usa el píxel del navegador: así se deduplica.
 *  - Un mismo evento no se encola dos veces para el mismo destino y endpoint
 *    aunque la ingesta lo reprocese.
 *  - `cta.clicked` (clics a WhatsApp, llamada o correo) sale como `Contact`
 *    solo si el destino lo encendió (apagado por defecto) y solo esos tipos.
 *  - Un pedido hecho en el chat de un anuncio de clic a WhatsApp se le cuenta a Meta por el chat (`ChatConversions`,
 *    0.75.0) y entonces no va también por el servidor de la web; a las demás plataformas, igual que siempre.
 *  - En modo «completo», GA4 no recibe desde el servidor las vistas que ya mandó el navegador (0.76.0): Meta y TikTok
 *    descartan el repetido por el event_id; GA4 solo lo hace con las compras y las contaría dos veces.
 *  - Antes de cargar nada pregunta a `DestinationEvents` (en la caché) si algún
 *    destino activo envía el evento.
 */
final class ConversionRouter
{
    /** Las horas que cada plataforma recibe hacia atrás, con un día para los reintentos (0.84.0): lo más viejo no se manda. */
    private const MAX_LATE_HOURS = ['meta_capi' => 144, 'tiktok_events' => 144, 'ga4' => Ga4Target::MAX_AGE_HOURS];

    public function __construct(
        private readonly TargetRegistry $targets,
        private readonly ConversionInputFactory $inputs,
        private readonly CurrentWorkspace $current,
        private readonly ChatConversions $chats,
    ) {}

    public function handle(EventIngested $event): void
    {
        $map = config('igr-measurement.events')[$event->event] ?? null;
        if (! is_array($map)) {
            return;
        }
        // Un evento con `kinds` (los clics que valen) solo sale para esos tipos: WhatsApp, llamada o correo.
        if (isset($map['kinds']) && ! in_array($event->envelope['properties']['kind'] ?? null, (array) $map['kinds'], true)) {
            return;
        }
        $sourceType = $event->envelope['source']['type'] ?? null;
        if (! in_array($sourceType, ['browser', 'server'], true)) {
            return;
        }
        // Sin un destino activo que envíe este evento no hay nada que cargar (0.42.0: una vista de página de un negocio
        // sin anuncios conectados no hace ninguna consulta).
        $chatOrder = ChatConversions::isChatOrder($event);
        if (! $chatOrder && ! DestinationEvents::sends($event->workspaceId, $event->event)) {
            return;
        }
        $workspace = Workspace::query()->find($event->workspaceId);
        if ($workspace === null) {
            return;
        }

        $this->current->run($workspace, function () use ($workspace, $event, $chatOrder): void {
            $make = fn () => $this->inputs->make($event, $workspace, $event->siteId !== '' ? Site::query()->find($event->siteId) : null);
            $input = $chatOrder ? $make() : null;
            $byChat = $input !== null && $this->chats->order($workspace, $event, $input);
            $active = AdDestination::query()->where('status', 'active')->orderBy('id')->get();
            $destinations = $active->filter(fn (AdDestination $d) => $d->sends($event->event));
            if ($destinations->isEmpty() || ! $this->consentAllows($workspace, $event)) {
                return;
            }
            $input ??= $make();
            $inBrowser = self::sentByPixel($event, AdDestination::sitePixels($active));

            foreach ($destinations as $destination) {
                foreach ($this->targets->all() as $target) {
                    if (! $target->supports($destination, $event->event) || ($byChat && $target->key() === 'meta_capi')) {
                        continue;
                    }
                    if (isset(self::MAX_LATE_HOURS[$target->key()]) && $event->lateBy(self::MAX_LATE_HOURS[$target->key()])) {
                        continue;
                    }
                    if ($target->key() === 'ga4' && $inBrowser !== null && $inBrowser === $destination->credential('measurement_id')) {
                        continue;
                    }
                    $guard = RedisKey::for($workspace->id, "conv:{$destination->id}:{$target->key()}:{$event->eventId}");
                    if (! Cache::add($guard, 1, now()->addDays(2))) {
                        continue;
                    }
                    $payload = $target->build($input, $destination);
                    DeliverConversion::dispatch($workspace->id, $destination->id, $target->key(), $payload, [
                        'source_event_id' => $event->eventId,
                        'source_event' => $event->event,
                        'conversion' => (string) (config('igr-measurement.events')[$event->event][$target->platform()->value] ?? $event->event),
                        'contact_id' => $event->contactId,
                        'match_keys' => $target->matchKeys($payload),
                        'first_attempt_at' => time(),
                        'attempt' => 1,
                    ])->onQueue($target->platform()->queue());
                }
            }
        });
    }

    /**
     * El GA4 al que el píxel del sitio (`tracker/src/pixels.ts`) ya le contó esta vista, o null. Solo con el marketing
     * aceptado: sin ese permiso el navegador no carga el píxel.
     *
     * @param  array<string, string>  $pixels
     */
    private static function sentByPixel(EventIngested $event, array $pixels): ?string
    {
        return in_array($event->event, Ga4Target::FROM_BROWSER, true)
            && ($event->envelope['source']['type'] ?? null) === 'browser'
            && ($event->envelope['context']['consent']['marketing'] ?? null) === true
            ? ($pixels[Platform::Google->value] ?? null) : null;
    }

    private function consentAllows(Workspace $workspace, EventIngested $event): bool
    {
        $consent = $event->envelope['context']['consent'] ?? null;

        return ConsentMode::allowsMarketing($workspace, is_array($consent) ? $consent : null);
    }
}
