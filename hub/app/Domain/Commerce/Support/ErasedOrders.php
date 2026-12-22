<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Support;

use App\Domain\Commerce\Models\Order;
use App\Domain\Identity\IdentityInput;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use Illuminate\Support\Facades\DB;

/**
 * Pedidos de una persona que pidió borrar sus datos (0.78.0, cumplimiento.md §9). El pedido queda sin contacto y la tienda
 * puede volver a mandar su foto (`order.updated`, al editarlo o en la revisión de la noche) con el correo y el teléfono de
 * siempre: el pedido se pone al día, pero la persona no se vuelve a crear.
 */
final class ErasedOrders
{
    /** @param  array<string, mixed>  $envelope */
    public static function matches(Workspace $workspace, Site $site, array $envelope, IdentityInput $in): bool
    {
        $id = $envelope['properties']['order']['order_id'] ?? null;
        if (($envelope['event'] ?? '') !== 'order.updated' || ! is_scalar($id)) {
            return false;
        }
        if (! Order::query()->where('site_id', $site->id)->where('external_id', (string) $id)->whereNull('contact_id')->exists()) {
            return false;
        }
        $phone = Phone::toE164($in->phone, $in->country ?? $workspace->setting('default_phone_country', $workspace->country));
        $values = array_filter([
            $in->email !== null ? BlindIndex::email($workspace->id, $in->email) : null,
            $phone !== null ? BlindIndex::phone($workspace->id, $phone) : null,
        ]);

        return $values !== [] && DB::table('suppressions')->where('workspace_id', $workspace->id)->whereIn('value_bidx', $values)->exists();
    }
}
