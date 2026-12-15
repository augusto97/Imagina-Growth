<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Shipping;

use App\Domain\Commerce\Models\OrderShipment;
use App\Domain\Reviews\Support\ReviewToken;

/**
 * El enlace público «sigue tu envío» (`/envio/{token}`, 0.49.0): firmado con la clave de la app (la misma firma de las
 * reseñas, con su propio propósito), vence a los `DAYS` días y no lleva datos personales: solo el espacio de trabajo y
 * el envío.
 */
final class ShipmentLink
{
    public const PURPOSE = 'shipment';

    public const DAYS = 90;

    public static function url(OrderShipment $shipment): string
    {
        $token = ReviewToken::make(self::PURPOSE, ['w' => $shipment->workspace_id, 'r' => $shipment->id], now()->addDays(self::DAYS));

        return ReviewToken::base().'/envio/'.$token;
    }

    /**
     * El envío del enlace, o null si no es válido, venció o ya no existe.
     */
    public static function find(string $token): ?OrderShipment
    {
        $parsed = ReviewToken::parse(self::PURPOSE, $token);
        if ($parsed['status'] !== 'ok') {
            return null;
        }
        $claims = $parsed['claims'];

        return OrderShipment::withoutWorkspaceScope()
            ->where('workspace_id', (string) $claims['w'])->where('id', (string) $claims['r'])->first();
    }
}
