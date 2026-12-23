<?php

declare(strict_types=1);

namespace App\Domain\Bookings\Support;

use App\Domain\Workspaces\Models\Workspace;

/**
 * El cuerpo de los correos cortos de la agenda sobre un pago: una hora apartada (0.79.0, `HoldNotifier`) y lo que falta de una
 * cita (0.82.0, `BalanceNotifier`). Un título, el servicio, cuándo es, una explicación y un botón.
 */
final class BookingMail
{
    /** @return array{text: string, html: string} */
    public static function body(Workspace $ws, string $color, string $title, string $service, string $when, string $why, string $action, string $url): array
    {
        $business = (string) ($ws->getAttribute('legal_name') ?: $ws->name);

        return [
            'text' => $title."\n\n".$service."\n".$when."\n\n".$why."\n\n".$action.': '.$url."\n\n".$business,
            'html' => '<div style="font-family:Inter,Arial,sans-serif;max-width:520px;margin:0 auto;padding:24px;color:#111827">'
                .'<p style="font-size:13px;color:#6B7280;margin:0 0 16px">'.e($business).'</p>'
                .'<h1 style="font-size:20px;margin:0 0 8px">'.e($title).'</h1>'
                .'<p style="font-size:16px;font-weight:600;margin:16px 0 4px">'.e($service).'</p>'
                .'<p style="font-size:15px;margin:0 0 12px">'.e($when).'</p>'
                .'<p style="font-size:15px;margin:0 0 20px">'.e($why).'</p>'
                .'<p style="margin:24px 0"><a href="'.e($url).'" style="background:'.e($color).';color:#fff;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:600">'.e($action).'</a></p>'
                .'</div>',
        ];
    }
}
