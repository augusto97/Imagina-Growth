<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Http\Public;

use App\Domain\Commerce\Shipping\ShipmentLink;
use App\Domain\Commerce\Shipping\ShipmentStatus;
use App\Domain\Reviews\Support\ReviewPageBrand;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;

/**
 * La página del envío (`/envio/{token}`, 0.49.0): el estado en palabras, la transportadora, la guía, el enlace de la
 * transportadora y la historia, con la marca del negocio. El enlace va firmado y vence (`ShipmentLink`); sin datos
 * personales: ni nombre, ni dirección, ni productos. `noindex` y sin caché compartida.
 */
final class ShipmentPageController
{
    public function __invoke(string $token): Response
    {
        $shipment = ShipmentLink::find($token);
        $workspace = $shipment !== null ? Workspace::query()->find($shipment->workspace_id) : null;
        $brand = ReviewPageBrand::for($workspace);
        if ($shipment === null || $workspace === null) {
            return response()->view('shipping.invalid', $brand, 404)->header('Cache-Control', 'no-store');
        }
        $zone = (string) ($workspace->timezone ?: 'America/Bogota');
        $steps = [];
        foreach (array_reverse((array) ($shipment->events ?? [])) as $event) {
            if (! is_array($event) || ! is_string($event['status'] ?? null)) {
                continue;
            }
            $at = is_string($event['at'] ?? null) ? CarbonImmutable::parse($event['at'])->setTimezone($zone) : null;
            $steps[] = [
                'label' => ShipmentStatus::words($event['status']),
                'detail' => is_string($event['detail'] ?? null) ? $event['detail'] : null,
                'at' => $at !== null ? self::when($at) : null,
            ];
        }

        return response()->view('shipping.status', $brand + [
            'status' => $shipment->status,
            'label' => ShipmentStatus::words($shipment->status),
            'carrier' => $shipment->carrier,
            'tracking' => $shipment->tracking_number,
            'trackingUrl' => is_string($shipment->tracking_url) && preg_match('#^https?://#i', $shipment->tracking_url) === 1 ? $shipment->tracking_url : null,
            'order' => $shipment->order_number ?? $shipment->order_external_id,
            'progress' => ShipmentStatus::progress($shipment->status),
            'steps' => $steps,
        ])->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    /** La fecha de un movimiento en español («3 dic, 4:05 pm»), como `MonthlyReportFacts`. */
    private static function when(CarbonImmutable $at): string
    {
        $local = $at->locale('es');

        return $local instanceof CarbonImmutable ? $local->translatedFormat('j M, g:i a') : $at->format('Y-m-d H:i');
    }
}
