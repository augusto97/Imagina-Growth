<?php

declare(strict_types=1);

namespace App\Domain\Measurement\AdVisits;

/**
 * Un anuncio que trajo a una persona (0.94.0): el chat que abrió, el formulario del anuncio que llenó o la visita a la web.
 *
 * `campaign` es lo que se sabe de la campaña: su identificador (un formulario) o lo que decía la etiqueta `utm_campaign` del enlace (una
 * visita: el nombre o el número, según lo haya puesto quien hizo el anuncio). Un chat trae el anuncio y no la campaña.
 */
final readonly class AdTouch
{
    public const CHAT = 'chat';

    public const FORM = 'form';

    public const WEB = 'web';

    /**
     * @param  int  $at  segundos (Unix)
     * @param  'meta'|'google'|'tiktok'|'linkedin'  $platform
     * @param  self::CHAT|self::FORM|self::WEB  $via
     */
    public function __construct(
        public int $at,
        public string $platform,
        public ?string $campaign,
        public ?string $ad,
        public string $via,
    ) {}
}
