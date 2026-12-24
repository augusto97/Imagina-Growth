<?php

declare(strict_types=1);

namespace App\Domain\Sites\Web;

use App\Domain\Sites\Addresses\RelocateSite;
use App\Domain\Sites\Addresses\StoreAddress;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Las direcciones de una web con la línea de código (0.95.0, docs/diseno/en-cualquier-web.md §5): en las que el negocio escribió funciona, con `www` y
 * sin él; en las demás no conversa. Cuando alguien la abre desde otra, la pantalla pregunta si es suya: pocas a la vez, una sola vez cada una y sin
 * correos. Usa la misma tabla que las tiendas con el plugin (`site_addresses`), pero aquí nada se guarda aparte ni se decide solo.
 */
final class WebAddresses
{
    /** Preguntas sin responder a la vez. */
    private const MAX_OPEN = 3;

    /** Direcciones por web, con las que dijo que no son suyas. */
    private const MAX = 20;

    /** Quien mira la web a través de otro: un traductor, una copia guardada, la vista previa de la plataforma. */
    private const VIEWERS = ['translate.goog', 'googleusercontent.com', 'google.com', 'bing.com', 'web.archive.org', 'archive.ph', 'shopifypreview.com', 'shopify.com', 'wix.com', 'webflow.com', 'squarespace.com'];

    public function __construct(private readonly RecordAuditLog $audit, private readonly RelocateSite $relocate) {}

    /** Alguien abrió la web desde una dirección que no está en la lista. Corre en una petición pública, sin espacio de trabajo activo. */
    public function note(Site $site, string $origin): void
    {
        $address = WebAddress::read($origin);
        $url = StoreAddress::parse($address->url);
        if ($url === null || array_filter(self::VIEWERS, fn (string $viewer): bool => $url->host === $viewer || str_ends_with($url->host, '.'.$viewer)) !== []) {
            return;
        }
        // Una consulta por dirección y por día: puede ser una web con muchas visitas.
        if (! Cache::add('ws:'.$site->workspace_id.':web:'.$site->id.':other:'.$url->key(), 1, now()->addDay())) {
            return;
        }
        $rows = SiteAddress::withoutWorkspaceScope()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->get(['id', 'address_key', 'status']);
        $known = $rows->firstWhere('address_key', $url->key());
        if ($known !== null) {
            SiteAddress::withoutWorkspaceScope()->whereKey($known->id)->update(['last_seen_at' => now()]);
        } elseif ($rows->count() < self::MAX && $rows->where('status', SiteAddress::PENDING)->count() < self::MAX_OPEN) {
            $this->save($site, $url, SiteAddress::PENDING, ['last_seen_at' => now()]);
        }
    }

    /** El dueño suma una dirección: desde ya funciona ahí. `$main`: es la nueva dirección de la web. */
    public function add(Site $site, WebAddress $address, string $userId, bool $main = false): void
    {
        $url = StoreAddress::parse($address->url);
        if ($url === null) {
            throw ValidationException::withMessages(['address' => __('Escribe la dirección de tu web, por ejemplo minegocio.com.')]);
        }
        if (in_array($url->host, $site->domains ?? [], true) && ! $main) {
            throw ValidationException::withMessages(['address' => __('Esa dirección ya está en la lista.')]);
        }
        DB::transaction(function () use ($site, $url, $userId, $main): void {
            $site = $this->lock($site);
            $rows = SiteAddress::query()->where('site_id', $site->id);
            $row = (clone $rows)->where('address_key', $url->key())->first();
            if ($row === null && (clone $rows)->count() >= self::MAX) {
                throw ValidationException::withMessages(['address' => __('Una web puede tener hasta :max direcciones. Quita una para sumar otra.', ['max' => self::MAX])]);
            }
            $row ??= $this->save($site, $url, SiteAddress::PENDING);
            $this->apply($site, $row, $main ? 'main' : 'yes', $userId);
        });
        $site->refresh();
    }

    /** @param  'yes'|'no'|'main'  $answer  también es suya, no es suya, o es su dirección principal */
    public function answer(Site $site, SiteAddress $row, string $answer, string $userId): void
    {
        DB::transaction(function () use ($site, $row, $answer, $userId): void {
            $site = $this->lock($site);
            $this->apply($site, SiteAddress::query()->lockForUpdate()->findOrFail($row->id), $answer, $userId);
        });
        $site->refresh();
    }

    /** Deja de funcionar en esa dirección. Si alguien la vuelve a abrir desde ahí, se pregunta otra vez. */
    public function remove(Site $site, SiteAddress $row, string $userId): void
    {
        DB::transaction(function () use ($site, $row, $userId): void {
            $site = $this->lock($site);
            Cache::forget('ws:'.$site->workspace_id.':web:'.$site->id.':other:'.$row->address_key);
            $row->delete();
            $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
            $this->audit->handle('site.web_address_removed', $site, ['host' => $row->address], $site->workspace_id, null, $userId);
        });
        $site->refresh();
    }

    /** @return list<array{id: string, address: string, status: string, first_seen_at: string, last_seen_at: string|null}> primero las que esperan respuesta */
    public static function view(Site $site): array
    {
        return array_values(SiteAddress::query()->where('site_id', $site->id)->whereIn('status', [SiteAddress::PENDING, SiteAddress::ALLOWED])
            ->orderByRaw("status = 'pending' DESC")->orderBy('created_at')->orderBy('id')->get()->map(fn (SiteAddress $a): array => [
                'id' => $a->publicId(), 'address' => WebAddress::labelOf($a->url), 'status' => $a->status, 'first_seen_at' => $a->first_seen_at->toIso8601String(), 'last_seen_at' => $a->last_seen_at?->toIso8601String(),
            ])->all());
    }

    private function apply(Site $site, SiteAddress $row, string $answer, string $userId): void
    {
        $action = 'site.web_address_'.['yes' => 'added', 'no' => 'refused', 'main' => 'main'][$answer];
        $decided = ['decided_at' => now(), 'decided_by' => $userId, 'former_at' => null];
        if ($answer === 'main') {
            $former = StoreAddress::parse($site->url);
            if ($former !== null && $former->key() !== $row->address_key) {
                // La de antes sigue funcionando: casi siempre lleva a la nueva por un tiempo.
                $this->save($site, $former, SiteAddress::ALLOWED, $decided);
            }
            $row->forceFill(['status' => SiteAddress::CURRENT] + $decided)->save();
            $site->forceFill(['url' => $row->url, 'host' => SiteKeys::host($row->url) ?? $site->host]);
        } else {
            $row->forceFill(['status' => $answer === 'yes' ? SiteAddress::ALLOWED : SiteAddress::COPY] + $decided)->save();
        }
        $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
        $this->audit->handle($action, $site, ['host' => $row->address], $site->workspace_id, null, $userId);
    }

    /** @param  array<string, mixed>  $more */
    private function save(Site $site, StoreAddress $url, string $status, array $more = []): SiteAddress
    {
        $find = fn () => SiteAddress::withoutWorkspaceScope()->where('workspace_id', $site->workspace_id)->where('site_id', $site->id)->where('address_key', $url->key())->first();
        $row = $find() ?? new SiteAddress(['workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'address_key' => $url->key(), 'first_seen_at' => now()]);
        // `no_auto`: aquí nadie cambia la dirección por su cuenta, y la pregunta se ve en la pantalla, sin correo.
        $row->forceFill(['address' => $url->label(), 'url' => $url->url, 'status' => $status, 'no_auto' => true, 'alerted_at' => now()] + $more);
        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            $row = $find() ?? $row; // Dos visitas a la vez.
        }

        return $row;
    }

    private function lock(Site $site): Site
    {
        return Site::query()->lockForUpdate()->findOrFail($site->id);
    }
}
