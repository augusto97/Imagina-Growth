<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;

/**
 * El marco de los correos cortos que la app le manda a un cliente a nombre del negocio (0.92.0): su logo o su nombre, un título, el texto, un botón de
 * su color y una línea chica al final. Lo usan las novedades de un caso y las cotizaciones.
 */
final class BrandedMail
{
    /** Un párrafo con lo que alguien escribió, con sus saltos de línea. */
    public static function paragraph(string $text, string $style = ''): string
    {
        return '<p style="font-size:16px;line-height:1.55;margin:0 0 16px;'.$style.'">'.nl2br(e($text)).'</p>';
    }

    /**
     * @param  string  $color  el de la plataforma o la agencia, si el negocio no tiene uno (`Branding`)
     * @param  string  $body  HTML ya armado (`paragraph`)
     */
    public static function frame(Workspace $ws, string $color, string $title, string $body, string $action, string $url, string $note = ''): string
    {
        $name = trim(BusinessProfile::for($ws)['name']) ?: $ws->name;
        $logo = BusinessProfile::logo($ws);
        $color = BrandKit::color($ws) ?? $color;
        // Un color que se pierde contra el blanco lleva un borde: el botón se ve igual.
        $edge = ReadableColor::ratio($color, '#FFFFFF') >= 3 ? $color : '#6B7280';

        return '<div style="background:#F3F4F6;padding:24px 12px;font-family:Inter,Arial,sans-serif;color:#111827">'
            .'<div style="background:#FFFFFF;max-width:520px;margin:0 auto;padding:28px 24px;border-radius:12px">'
            .'<div style="margin:0 0 20px">'.(preg_match('~^https://~i', $logo) === 1
                ? '<img src="'.e($logo).'" alt="'.e($name).'" height="40" style="height:40px;width:auto;max-width:220px;border:0;display:block">'
                : '<strong style="font-size:16px">'.e($name).'</strong>').'</div>'
            .'<h1 style="font-size:22px;line-height:1.3;margin:0 0 16px">'.e($title).'</h1>'
            .$body
            .'<p style="margin:24px 0"><a href="'.e($url).'" style="display:inline-block;background:'.e($color).';color:'.BrandKit::textOn($color).';border:1px solid '.e($edge)
            .';padding:13px 22px;border-radius:8px;text-decoration:none;font-size:16px;font-weight:600">'.e($action).'</a></p>'
            .($note !== '' ? '<p style="font-size:13px;line-height:1.5;color:#4B5563;margin:0">'.e($note).'</p>' : '').'</div></div>';
    }
}
