<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Domain\Consent\Actions\RecordConsent;
use App\Domain\Consent\Support\ConsentDeclaration;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Consentimientos de la tienda demo (`igr:seed-demo`, 0.59.0). La tienda entra como importación histórica, y la
 * importación no crea consentimiento (cumplimiento.md §3.1): sin esto las campañas de la demo llegan a 0 personas.
 *
 * Se registran como los registraría el sitio con las dos casillas sin marcar del checkout («Quiero recibir ofertas por
 * correo» y «… por WhatsApp», ProjectConsents): solo una parte de los compradores las marca (`EMAIL_SHARE` y
 * `WHATSAPP_SHARE`), en su compra más reciente, con fuente `checkout`, la versión del texto y la prueba del pedido
 * (evento, pedido y página del pago), por RecordConsent, así quedan también la prueba en `consent_events` y el evento
 * `consent.granted` del perfil. WhatsApp solo a quien dejó teléfono; nunca a quien revocó o está en las bajas.
 * Determinista (la casilla depende del pedido, no del azar) e idempotente: repetirlo no crea otra prueba.
 */
final class DemoStoreConsents
{
    public const EMAIL_SHARE = 0.46;

    public const WHATSAPP_SHARE = 0.34;

    public const TEXT_VERSION = 'v1';

    public function __construct(private readonly RecordConsent $record) {}

    /** @return array{buyers: int, email: int, whatsapp: int} */
    public function handle(Workspace $workspace, Site $site): array
    {
        $totals = ['buyers' => 0, 'email' => 0, 'whatsapp' => 0];
        // La compra más reciente de cada comprador: ahí vio (y marcó o no) las casillas. Va después de
        // RecalculateContactStats, que llena `orders_count`.
        $latest = DB::table('orders as o')->where('o.workspace_id', $workspace->id)->where('o.site_id', $site->id)->whereNotNull('o.contact_id')
            ->whereRaw('o.created_at = (SELECT MAX(o2.created_at) FROM orders o2 WHERE o2.workspace_id = o.workspace_id AND o2.contact_id = o.contact_id AND o2.site_id = o.site_id)')
            ->join('contacts as c', fn ($j) => $j->on('c.id', '=', 'o.contact_id')->where('c.workspace_id', $workspace->id))
            // Compradores de verdad (con una compra que cuenta): quien solo dejó pedidos fallidos o cancelados no.
            ->whereNull('c.merged_into_id')->whereNull('c.deleted_at')->where('c.orders_count', '>', 0)
            ->orderBy('o.contact_id')->get(['o.contact_id', 'o.external_id', 'o.created_at', 'c.email_bidx', 'c.phone_bidx'])
            ->unique('contact_id');
        $checkout = rtrim((string) $site->url, '/').'/finalizar-compra/';

        foreach ($latest as $row) {
            $totals['buyers']++;
            $orderId = (string) $row->external_id;
            $blocked = ConsentDeclaration::blockedChannels($workspace->id, (string) $row->contact_id, $row->email_bidx, $row->phone_bidx);
            $at = CarbonImmutable::parse((string) $row->created_at, 'UTC');
            $evidence = [
                'event_id' => Uuid::uuid5(DemoStoreGenerator::UUID_NAMESPACE, $site->publicId().':order:'.$orderId.':created')->toString(),
                'event' => 'order.created', 'page_url' => $checkout, 'order_id' => $orderId, 'demo' => true,
            ];
            foreach (['email' => [self::EMAIL_SHARE, $row->email_bidx], 'whatsapp' => [self::WHATSAPP_SHARE, $row->phone_bidx]] as $channel => [$share, $address]) {
                if ($address === null || $address === '' || in_array($channel, $blocked, true) || ! self::ticked($orderId, $channel, $share)) {
                    continue;
                }
                $this->record->handle($workspace, (string) $row->contact_id, $channel, 'marketing', 'granted', 'checkout', self::TEXT_VERSION, $at, $evidence);
                $totals[$channel]++;
            }
        }

        return $totals;
    }

    /** ¿Marcó la casilla de ese canal en ese pedido? Fijo por pedido, para que la demo sea la misma cada vez. */
    public static function ticked(string $orderId, string $channel, float $share): bool
    {
        return (crc32('igr-demo-consent:'.$channel.':'.$orderId) % 1000) < (int) round($share * 1000);
    }
}
