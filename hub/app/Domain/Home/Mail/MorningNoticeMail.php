<?php

declare(strict_types=1);

namespace App\Domain\Home\Mail;

use App\Domain\Billing\Mail\BrandedMail;
use App\Domain\Home\Morning\MorningNotice;
use App\Domain\Home\Support\Moment;
use App\Domain\Workspaces\Data\BrandingData;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * El resumen de la mañana por correo (0.89.0): lo de ayer en una línea y los puntos de hoy, cada uno con su botón. Lo que se arregla en su
 * propia pantalla va directo; lo demás abre el Inicio con el arreglo listo. Sale por el correo de la plataforma con la marca del cliente.
 */
final class MorningNoticeMail extends Mailable
{
    use BrandedMail;

    /**
     * @param  string  $home  el Inicio del negocio en el panel, con su dominio
     * @param  int  $hour  a qué hora lo recibe
     */
    public function __construct(public string $workspaceName, public MorningNotice $notice, public string $home, public int $hour, public BrandingData $brand) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: $this->brandFrom($this->brand), subject: $this->notice->subject().' · '.$this->workspaceName);
    }

    public function content(): Content
    {
        return new Content(markdown: 'home.mail.morning', with: [
            'alerts' => array_map(fn (array $a) => ['title' => $a['title'], 'body' => $a['body'], 'url' => $a['to'] !== null ? $this->url($a['to']) : null], $this->notice->alerts),
            'points' => array_map(fn (array $p) => ['title' => self::literal($p['title']), 'why' => self::literal($p['why']), 'action' => $p['action'], 'url' => $this->url($p['to'])], $this->notice->points),
            'inbox' => $this->url('bandeja'),
            'settings' => $this->url('?avisos=resumen'),
            'at' => Moment::time(CarbonImmutable::createFromTime($this->hour)),
            'br' => "  \n", // un salto de línea dentro del párrafo, en Markdown
        ]);
    }

    /** El correo se escribe en Markdown: los signos que dan formato van con otro que se ve igual («Promo 2∗1»). */
    private static function literal(string $text): string
    {
        return (string) preg_replace('/^[#+-]+\s*|(?<![\p{L}\p{N}])_+|_+(?![\p{L}\p{N}])/u', '', strtr($text, ['*' => '∗', '`' => '´', '[' => '(', ']' => ')', '<' => '‹', '>' => '›', '\\' => '/']));
    }

    private function url(string $path): string
    {
        return $this->home.(str_starts_with($path, '?') ? '' : '/').$path;
    }
}
