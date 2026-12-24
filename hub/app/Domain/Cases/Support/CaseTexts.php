<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Onsite\Support\ReadableColor;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use Carbon\CarbonInterface;

/**
 * Lo que se le escribe al cliente sobre su caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3 y §2.4): el mismo texto por el chat, el WhatsApp
 * o el correo, siempre con el número y su enlace. Lo que escribió el equipo va tal cual.
 */
final class CaseTexts
{
    /** Desde cuántos minutos antes de abrirlo cuenta como que la persona lo dijo en otro momento. */
    private const SAID_BEFORE_MINUTES = 60;

    /** «la solicitud», «la queja»… para una frase. */
    public static function kind(string $kind): string
    {
        return (string) match ($kind) {
            'complaint' => __('queja'),
            'claim' => __('reclamo'),
            'return' => __('devolución'),
            'warranty' => __('garantía'),
            'suggestion' => __('sugerencia'),
            default => __('solicitud'),
        };
    }

    /** «19 de enero», en la fecha del negocio; con el año si faltan más de diez meses. */
    public static function day(Workspace $ws, CarbonInterface $at): string
    {
        $local = CaseDeadline::local($ws, $at)->settings(['locale' => 'es']);

        return $local->isoFormat(abs($local->diffInMonths(now())) >= 10 ? 'D [de] MMMM [de] YYYY' : 'D [de] MMMM');
    }

    /** «24 de diciembre a las 3:15 p. m.» o «a la 1:15 p. m.» */
    public static function moment(Workspace $ws, CarbonInterface $at): string
    {
        $local = CaseDeadline::local($ws, $at);
        $when = ['day' => self::day($ws, $at), 'time' => $local->format('g:i').' '.($local->hour < 12 ? __('a. m.') : __('p. m.'))];

        return (string) ($local->format('g') === '1' ? __(':day a la :time', $when) : __(':day a las :time', $when));
    }

    /** El mensaje completo, con su enlace. */
    public static function message(Workspace $ws, SupportCase $case, SupportCaseEvent $event): string
    {
        [$intro, $body, $next] = self::parts($ws, $case, $event);

        return implode("\n\n", array_filter([$body === null ? null : $intro, $body, trim(($body === null ? $intro.' ' : '').$next.' '.CaseLink::url($ws, $case))]));
    }

    /**
     * Qué pasó en una línea, lo que escribió el equipo y qué sigue, sin el enlace.
     *
     * @return array{0: string, 1: string|null, 2: string}
     */
    public static function parts(Workspace $ws, SupportCase $case, SupportCaseEvent $event): array
    {
        $number = ['number' => $case->number];
        $due = (string) __('Te respondemos a más tardar el :day.', ['day' => self::day($ws, $case->due_at)]);
        $see = (string) __('Aquí ves en qué va:');
        $files = (int) ($event->data['files'] ?? 0);
        $body = trim(implode("\n\n", array_filter([$event->body, $files > 0 ? trans_choice('{1} Te dejamos un archivo en la página de tu caso.|[2,*] Te dejamos :count archivos en la página de tu caso.', $files) : null])));
        $body = $body !== '' ? $body : null;

        return match ($event->kind) {
            // El punto de «p. m.» ya cierra la frase. Si lo dijo antes de que alguien lo abriera (llamó ayer), el mensaje no dice que se abrió ese día.
            'opened' => [(string) __($case->received_at->diffInMinutes($case->created_at ?? now()) > self::SAID_BEFORE_MINUTES ? 'Abrimos tu caso :number con lo que nos dijiste el :moment. :due' : 'Abrimos tu caso :number el :moment. :due',
                $number + ['moment' => rtrim(self::moment($ws, $case->received_at), '.'), 'due' => $due]), null, $see],
            'extended' => [(string) __('Necesitamos más tiempo para tu caso :number.', $number), $body, $due.' '.$see],
            'resolved' => [(string) __('Ya tenemos la respuesta de tu caso :number:', $number), $body,
                (string) __('Si no quedó resuelto, dilo aquí hasta el :day:', ['day' => self::day($ws, CaseDeadline::reopenUntil($ws, $case) ?? now())])],
            // Lo que escribió el equipo le llega; lo que dijo la persona no se le repite.
            'reopened' => $event->actor === 'team' && $body !== null
                ? [(string) __('Volvimos a abrir tu caso :number.', $number), $body, $due.' '.$see]
                : [(string) __('Volvimos a abrir tu caso :number. :due', $number + ['due' => $due]), null, $see],
            'cancelled' => [(string) __('Anulamos tu caso :number:', $number), $body, (string) __('Aquí queda el registro:')],
            // La persona perdió el enlace y lo pidió.
            'link' => [(string) __('Nos pediste el enlace de tu caso :number.', $number), null, $see],
            default => [(string) __('Tu caso :number:', $number), $body, $see],
        };
    }

    /** Lo que se le contesta a quien escribe por WhatsApp desde la página de su caso (`Listeners\CaseClaimInbound`): en qué va y su enlace. */
    public static function here(Workspace $ws, SupportCase $case): string
    {
        $number = ['number' => $case->number];
        $day = ['day' => self::day($ws, $case->due_at)];

        return match (true) {
            $case->status === 'resolved' => __('Tu caso :number ya tiene respuesta. Aquí la ves:', $number),
            $case->status === 'cancelled' => __('Anulamos tu caso :number. Aquí queda el registro:', $number),
            default => __('Listo, por aquí te contamos en qué va tu caso :number.', $number).' '.match (true) {
                $case->waiting_on === 'customer' => __('Para seguir nos falta algo tuyo. Aquí ves qué es y lo agregas:'),
                $case->late() => __('Te íbamos a responder a más tardar el :day y todavía estamos en eso.', $day).' '.__('Aquí lo ves completo y puedes agregar algo:'),
                default => __('Te respondemos a más tardar el :day.', $day).' '.__('Aquí lo ves completo y puedes agregar algo:'),
            },
        }.' '.CaseLink::url($ws, $case);
    }

    /**
     * Lo mismo en dos o tres palabras, para la plantilla de WhatsApp: su texto lo aprobó Meta y no admite saltos de línea ni datos vacíos.
     *
     * @param  string  $kind  qué pasó (`SupportCaseEvent::KINDS`)
     */
    public static function news(string $kind): string
    {
        return (string) match ($kind) {
            'opened' => __('lo recibimos'),
            'edited' => __('lo actualizamos'),
            'reviewing' => __('lo estamos revisando'),
            'waiting' => __('quedó en espera'),
            'added' => __('recibimos lo que agregaste'),
            'step' => __('avanzó'),
            'extended' => __('necesitamos más tiempo'),
            'resolved' => __('ya tiene respuesta'),
            'reopened' => __('lo volvimos a abrir'),
            'cancelled' => __('lo anulamos'),
            'rated' => __('gracias por calificarlo'),
            'link' => __('aquí tienes su enlace'),
            default => __('te escribimos'),
        };
    }

    /** El asunto del correo. */
    public static function subject(SupportCase $case, SupportCaseEvent $event): string
    {
        return (string) match ($event->kind) {
            'opened' => __('Recibimos tu caso :number', ['number' => $case->number]),
            'extended' => __('Tu caso :number necesita más tiempo', ['number' => $case->number]),
            'resolved' => __('Tu caso :number ya tiene respuesta', ['number' => $case->number]),
            'reopened' => __('Volvimos a abrir tu caso :number', ['number' => $case->number]),
            'cancelled' => __('Anulamos tu caso :number', ['number' => $case->number]),
            'link' => __('El enlace de tu caso :number', ['number' => $case->number]),
            default => __('Novedad de tu caso :number', ['number' => $case->number]),
        };
    }

    /**
     * Las variables `caso.*`: la plantilla «Novedad de tu caso» y las automatizaciones que empiezan con un caso.
     *
     * @param  string  $kind  qué pasó (`SupportCaseEvent::KINDS`)
     * @return array{numero: string, novedad: string, fecha: string, enlace: string}
     */
    public static function vars(Workspace $ws, SupportCase $case, string $kind): array
    {
        return ['numero' => (string) $case->number, 'novedad' => self::news($kind), 'fecha' => self::day($ws, $case->due_at), 'enlace' => CaseLink::url($ws, $case)];
    }

    /**
     * El correo, con el logo y el color del negocio (los de la página del caso). Lo que alguien escribió va escapado.
     *
     * @param  string  $color  el de la plataforma o la agencia, si el negocio no tiene el suyo
     */
    public static function mail(Workspace $ws, string $color, SupportCase $case, SupportCaseEvent $event): string
    {
        [$intro, $body, $next] = self::parts($ws, $case, $event);
        $paragraph = fn (string $text, string $style = ''): string => '<p style="font-size:16px;line-height:1.55;margin:0 0 16px;'.$style.'">'.nl2br(e($text)).'</p>';
        $name = trim(BusinessProfile::for($ws)['name']) ?: $ws->name;
        $logo = BusinessProfile::logo($ws);
        $color = BrandKit::color($ws) ?? $color;
        // Un color que se pierde contra el blanco lleva un borde: el botón se ve igual.
        $edge = ReadableColor::ratio($color, '#FFFFFF') >= 3 ? $color : '#6B7280';
        $url = CaseLink::url($ws, $case);

        return '<div style="background:#F3F4F6;padding:24px 12px;font-family:Inter,Arial,sans-serif;color:#111827">'
            .'<div style="background:#FFFFFF;max-width:520px;margin:0 auto;padding:28px 24px;border-radius:12px">'
            .'<div style="margin:0 0 20px">'.(preg_match('~^https://~i', $logo) === 1
                ? '<img src="'.e($logo).'" alt="'.e($name).'" height="40" style="height:40px;width:auto;max-width:220px;border:0;display:block">'
                : '<strong style="font-size:16px">'.e($name).'</strong>').'</div>'
            .'<h1 style="font-size:22px;line-height:1.3;margin:0 0 16px">'.e(self::subject($case, $event)).'</h1>'
            .$paragraph($intro).($body !== null ? $paragraph($body, 'border-left:3px solid #E5E7EB;padding-left:14px') : '').$paragraph(rtrim($next, ':').'.')
            .'<p style="margin:24px 0"><a href="'.e($url).'" style="display:inline-block;background:'.e($color).';color:'.BrandKit::textOn($color).';border:1px solid '.e($edge)
            .';padding:13px 22px;border-radius:8px;text-decoration:none;font-size:16px;font-weight:600">'.e(__('Ver mi caso')).'</a></p>'
            .'<p style="font-size:13px;line-height:1.5;color:#4B5563;margin:0">'.e(__('Si quieres contestarnos, hazlo en esa página: así queda en tu caso.')).'</p></div></div>';
    }
}
