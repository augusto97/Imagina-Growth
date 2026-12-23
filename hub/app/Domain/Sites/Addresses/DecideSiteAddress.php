<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Support\SiteKeys;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La respuesta del dueño sobre otra dirección de su tienda (0.84.0, docs/api-connector.md §4.3):
 *
 * - `copy`: es una copia de prueba (o la tienda vieja que ya no usa). Lo guardado se borra y no entra nada más de ahí.
 * - `moved`: cambió de dirección. El **mismo** sitio sigue en la nueva (dominios, dirección de las órdenes) y se aplica lo
 *   guardado, sin importar la historia otra vez.
 * - `both`: las dos son su tienda (otro dominio por idioma o por país). Se aplica lo guardado y desde ahí entran las dos.
 *
 * Se puede cambiar: lo que se borró con la respuesta anterior (o venció sin respuesta) se le vuelve a pedir a la tienda.
 *
 * Cuando es seguro (`MoveEvidence`), «Cambié de dirección» se da por dicho (`auto`) y se le avisa al dueño, que lo confirma o lo
 * devuelve. Si la dirección de antes vuelve a enviar, no era cierto: se deshace solo (`returned`) y desde ahí decide una persona.
 * Al volver, la tienda manda otra vez lo de los días en que contó la otra: así se corrige lo que haya cambiado una copia.
 */
final class DecideSiteAddress
{
    public const ANSWERS = ['copy', 'moved', 'both'];

    public function __construct(private readonly RecordAuditLog $audit, private readonly RelocateSite $relocate, private readonly SiteAlerts $alerts) {}

    public function handle(Site $site, SiteAddress $address, string $answer, string $userId): Site
    {
        /** @var array{0: Site, 1: SiteAddress, 2: CarbonInterface|null, 3: SiteAddress|null} $done */
        $done = DB::transaction(function () use ($site, $address, $answer, $userId): array {
            $site = Site::query()->lockForUpdate()->findOrFail($site->id);
            $address = SiteAddress::query()->lockForUpdate()->findOrFail($address->id);
            $from = $answer !== 'copy' && $address->lost_events > 0 ? $address->lost_from : null;
            $former = null;
            if ($site->address_auto !== null && $address->status === SiteAddress::CURRENT && $answer !== 'both') {
                // El cambio que se hizo solo: el dueño lo confirma, o dice que era una copia y se vuelve a la de antes.
                $former = $answer === 'copy' ? $this->back($site, $address, SiteAddress::COPY) : null;
                $from = $former !== null ? $address->first_seen_at : $from;
                if ($answer === 'moved') {
                    $site->forceFill(['address_auto' => null]);
                    $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
                }
            } else {
                match ($answer) {
                    'copy' => $this->drop($site, $address),
                    'moved' => $this->move($site, $address),
                    default => $this->allow($site, $address),
                };
            }
            $address->forceFill(['decided_at' => now(), 'decided_by' => $userId])->save();
            $this->audit->handle('site.address_'.$answer, $site, ['host' => $address->address], $site->workspace_id, null, $userId);

            return [$site, $address, $from, $former];
        });
        [$site, $address, $from, $former] = $done;

        if ($answer === 'copy') {
            DiscardHeldBatches::dispatch($site->workspace_id, $address->id);
        }
        // La dirección que vale ahora: la que acaba de responder o, si era una copia, la de antes.
        if ($answer !== 'copy' || $former !== null) {
            ReleaseHeldBatches::dispatch($site->workspace_id, $former->id ?? $address->id, self::day($site, $from));
        }

        return $site;
    }

    /** Se mudó y nadie ha respondido (`MoveEvidence`). Falso si la respuesta cambió en este momento o no se puede. */
    public function auto(Workspace $workspace, Site $site, SiteAddress $address, string $reason): bool
    {
        try {
            $from = DB::transaction(function () use ($site, $address, $reason): ?string {
                $site = Site::query()->lockForUpdate()->findOrFail($site->id);
                $address = SiteAddress::query()->lockForUpdate()->findOrFail($address->id);
                $from = $site->address_auto === null && $site->isActive() && MoveEvidence::eligible($address) ? StoreAddress::parse($site->url)?->label() : null;
                if ($from === null) {
                    return null;
                }
                $this->move($site, $address, $reason);
                $this->audit->handle('site.address_auto_moved', $site, ['before' => ['host' => $from], 'after' => ['host' => $address->address]], $site->workspace_id);

                return $from;
            });
        } catch (ValidationException) {
            return false; // Ya hay otra tienda del negocio en esa dirección: lo resuelve el dueño.
        }
        if ($from === null) {
            return false;
        }
        $site->refresh();
        $address->refresh();
        ReleaseHeldBatches::dispatch($site->workspace_id, $address->id);
        $this->alerts->moved($workspace, $site, $from, $reason);

        return true;
    }

    /** La dirección de antes volvió a enviar después de un cambio que nadie confirmó: la tienda sigue ahí. */
    public function returned(Workspace $workspace, Site $site): void
    {
        /** @var array{0: SiteAddress, 1: SiteAddress|null}|null $done */
        $done = DB::transaction(function () use ($site): ?array {
            $site = Site::query()->lockForUpdate()->findOrFail($site->id);
            $url = StoreAddress::parse($site->url);
            $address = $site->address_auto === null || $url === null ? null
                : SiteAddress::query()->where('site_id', $site->id)->where('address_key', $url->key())->lockForUpdate()->first();
            if ($address === null) {
                return null; // Otra petición ya lo devolvió o el dueño lo confirmó.
            }
            $former = $this->back($site, $address, SiteAddress::PENDING);
            $this->audit->handle('site.address_auto_undone', $site, ['before' => ['host' => $address->address], 'after' => ['host' => $site->host]], $site->workspace_id);

            return [$address, $former];
        });
        $site->refresh();
        if ($done === null) {
            return;
        }
        [$address, $former] = $done;
        if ($former !== null) {
            ReleaseHeldBatches::dispatch($site->workspace_id, $former->id, self::day($site, $address->first_seen_at));
        }
        $this->alerts->returned($workspace, $site, $address);
    }

    /** Otra vez en la dirección de antes. La otra queda con ese estado y ya no puede volver a pasar sola. */
    private function back(Site $site, SiteAddress $address, string $status): ?SiteAddress
    {
        $before = $site->address_auto;
        $to = StoreAddress::parse($before['url'] ?? null);
        if ($to === null) {
            return null;
        }
        $former = $this->relocate->handle($site, $to, $before['rest_url'] ?? null);
        $address->refresh();
        $address->forceFill(['status' => $status, 'former_at' => null, 'no_auto' => true, 'alerted_at' => now(), 'decided_at' => null])->save();

        return $former;
    }

    /** Desde qué día se le pide a la tienda lo que falta: el de ella o el de Londres, el que sea antes. */
    private static function day(Site $site, ?CarbonInterface $from): ?string
    {
        return $from === null ? null : min($from->copy()->utc()->toDateString(), $from->copy()->setTimezone($site->timezone ?? 'UTC')->toDateString());
    }

    private function drop(Site $site, SiteAddress $address): void
    {
        $url = StoreAddress::parse($address->url);
        // La dirección confirmada no se puede marcar como copia: primero hay que decir cuál es la tienda.
        if ($address->status === SiteAddress::CURRENT && $url !== null && $url->belongsTo($site)) {
            throw ValidationException::withMessages(['answer' => __('Es la dirección de tu tienda. Para cambiarla, responde «Cambié de dirección» en la nueva.')]);
        }
        $first = $address->held_events > 0 ? DB::table('site_held_batches')->where('address_id', $address->id)->min('created_at') : null;
        $address->forceFill([
            'status' => SiteAddress::COPY,
            'lost_events' => $address->lost_events + $address->held_events,
            'lost_from' => $address->lost_from ?? $first,
            'held_events' => 0, 'held_bytes' => 0,
        ]);
        $address->save();
        $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
    }

    private function move(Site $site, SiteAddress $address, ?string $auto = null): void
    {
        $to = StoreAddress::parse($address->url);
        $host = SiteKeys::host($address->url);
        if ($to === null || $host === null) {
            throw ValidationException::withMessages(['answer' => __('Esa dirección no se puede usar. Vuelve a conectar la tienda desde WordPress.')]);
        }
        if (Site::query()->listed()->whereKeyNot($site->id)->where('host', $host)->get()->contains(fn (Site $other): bool => $to->belongsTo($other))) {
            throw ValidationException::withMessages(['answer' => __('Ya tienes otra tienda conectada en :address. Elimínala primero en Conexiones y responde otra vez.', ['address' => $address->address])]);
        }
        $this->relocate->handle($site, $to, null, $auto);
        $address->refresh();
    }

    private function allow(Site $site, SiteAddress $address): void
    {
        $address->forceFill(['status' => SiteAddress::ALLOWED, 'former_at' => null, 'lost_events' => 0, 'lost_from' => null])->save();
        $site->forceFill(['domains' => $this->relocate->domains($site)])->save();
    }
}
