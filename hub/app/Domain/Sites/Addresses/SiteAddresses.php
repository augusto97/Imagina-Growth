<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Lo que llega con las claves de una tienda pero desde otra dirección (0.84.0, docs/api-connector.md §4.3): una copia de
 * prueba clonada con el mismo `wp-config.php` o la tienda que cambió de dominio. No se aplica nada hasta que el dueño diga cuál
 * de las dos es (`DecideSiteAddress`); mientras, los lotes esperan aparte, cifrados, y el plugin los da por entregados.
 *
 * El caso normal (la dirección confirmada) no consulta nada: solo anota, cada diez minutos, que la tienda sigue ahí
 * (`sites.address_seen_at`). Sin dirección en el `User-Agent` se acepta como siempre.
 */
final class SiteAddresses
{
    /** Direcciones sin respuesta por tienda: si llegan más (un `WP_HOME` que cambia en cada visita), el plugin reintenta. */
    public const MAX_OPEN = 10;

    private const SEEN_EVERY_MINUTES = 10;

    public function __construct(private readonly DecideSiteAddress $decide, private readonly CurrentWorkspace $current) {}

    /**
     * La otra dirección desde la que llega una petición firmada, o null si es la de la tienda. Puede venir sin guardar todavía.
     * Se llama una vez por petición, después de revisar la firma.
     */
    public function other(Site $site, ?string $agent): ?SiteAddress
    {
        $seen = StoreAddress::fromUserAgent($agent);
        // El hub la cambió solo y la de antes volvió a enviar: no se había mudado.
        if ($seen !== null && $site->address_auto !== null && (StoreAddress::parse($site->address_auto['url'])?->same($seen) ?? false)) {
            $workspace = Workspace::query()->findOrFail($site->workspace_id);
            $this->current->run($workspace, fn () => $this->decide->returned($workspace, $site));
        }
        if ($seen === null || $seen->belongsTo($site)) {
            return $this->heard($site);
        }
        $row = SiteAddress::withoutWorkspaceScope()->where('site_id', $site->id)->where('address_key', $seen->key())->first();
        if ($row?->status === SiteAddress::ALLOWED) {
            return $this->heard($site);
        }
        $row ??= (new SiteAddress)->forceFill([
            'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'address' => $seen->label(), 'address_key' => $seen->key(),
            'status' => SiteAddress::PENDING, 'first_seen_at' => now(),
        ]);
        // Fue la dirección de la tienda y ya no lo es: se vuelve a preguntar.
        if (in_array($row->status, [SiteAddress::CURRENT, SiteAddress::FORMER], true)) {
            $row->forceFill(['status' => SiteAddress::PENDING, 'first_seen_at' => now(), 'alerted_at' => null, 'decided_at' => null, 'decided_by' => null]);
        }

        return $row->forceFill(['url' => $seen->url, 'environment' => $seen->environment]);
    }

    /** La tienda sigue en su dirección. */
    private function heard(Site $site): null
    {
        if ($site->address_seen_at === null || $site->address_seen_at->lessThan(now()->subMinutes(self::SEEN_EVERY_MINUTES))) {
            DB::table('sites')->where('id', $site->id)->where('workspace_id', $site->workspace_id)->update(['address_seen_at' => now()]);
        }

        return null;
    }

    /** Deja la pregunta para el dueño y le avisa una sola vez. Null si ya hay demasiadas direcciones sin respuesta. */
    public function ask(Site $site, SiteAddress $address): ?SiteAddress
    {
        $address = $this->register($site, $address);
        if ($address !== null) {
            $this->notify($address);
        }

        return $address;
    }

    private function register(Site $site, SiteAddress $address): ?SiteAddress
    {
        if ($address->isCopy()) {
            return $address;
        }
        if (! $address->exists && $this->open($site) >= self::MAX_OPEN) {
            return null;
        }
        try {
            $address->forceFill(['last_seen_at' => now()])->save();
        } catch (UniqueConstraintViolationException) {
            // Dos envíos a la vez desde la misma dirección: la fila ya está.
            $address = SiteAddress::withoutWorkspaceScope()->where('site_id', $site->id)->where('address_key', $address->address_key)->firstOrFail();
        }

        return $address;
    }

    private function notify(SiteAddress $address): void
    {
        if ($address->status === SiteAddress::PENDING && SiteAddress::withoutWorkspaceScope()->whereKey($address->id)->whereNull('alerted_at')->update(['alerted_at' => now()]) === 1) {
            AskAboutSiteAddress::dispatch($address->workspace_id, $address->id)->afterCommit();
        }
    }

    /**
     * Guarda aparte los eventos ya revisados. Falso si no caben o si la pregunta ya tuvo respuesta en este momento: el plugin
     * los conserva y los manda otra vez.
     *
     * @param  list<string>  $events  cada evento en JSON
     */
    public function hold(Site $site, SiteAddress $address, array $events): bool
    {
        $address = $this->register($site, $address);
        if ($address === null) {
            return false;
        }
        // El latido solo dice cómo está el sitio en ese momento: guardado no sirve.
        $events = array_values(array_filter($events, fn (string $json): bool => ! str_contains($json, '"event":"site.heartbeat"')));
        if ($events === []) {
            $this->notify($address);

            return $address->status === SiteAddress::PENDING;
        }
        $payload = Crypt::encryptString((string) gzcompress(implode("\n", $events), 6));
        $bytes = strlen($payload);

        $held = DB::transaction(function () use ($site, $address, $events, $payload, $bytes): bool {
            $fits = DB::table('site_addresses')->where('workspace_id', $site->workspace_id)->where('id', $address->id)->where('status', SiteAddress::PENDING)
                ->where('held_bytes', '<=', (int) config('igr.ingest.held_max_bytes') - $bytes)
                ->incrementEach(['held_events' => count($events), 'held_bytes' => $bytes], ['updated_at' => now()]);
            if ($fits !== 1) {
                return false;
            }
            DB::table('site_held_batches')->insert([
                'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'address_id' => $address->id,
                'payload' => $payload, 'events' => count($events), 'bytes' => $bytes, 'created_at' => now(),
            ]);

            return true;
        });
        // Al final: si ya se sabe que la tienda se mudó, lo que se acaba de guardar se aplica enseguida.
        $this->notify($address);

        return $held;
    }

    /** @return list<string> los eventos de un lote guardado */
    public static function unpack(string $payload): array
    {
        $raw = gzuncompress(Crypt::decryptString($payload));

        return $raw === false || $raw === '' ? [] : explode("\n", $raw);
    }

    private function open(Site $site): int
    {
        return SiteAddress::withoutWorkspaceScope()->where('site_id', $site->id)->where('status', SiteAddress::PENDING)->count();
    }
}
