<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Inbound;

/**
 * Un archivo de un correo (0.96.0). El contenido se lee cuando se pide: el correo entero ya está en memoria y no se copia.
 */
final readonly class MailAttachment
{
    /** Lo que puede hacer daño al abrirlo: programas, atajos, páginas y documentos con macros. */
    private const RISKY = '/\.(?:ade|adp|apk|app|appx|bat|bin|cab|chm|cmd|com|cpl|deb|dll|dmg|dotm|docm|exe|hta|html?|img|ins|iso|isp|jar|jnlp|js|jse|lib|lnk|mde|mht|mhtml|msc|msi|msix|msp|mst|nsh|one|pif|pkg|potm|ppam|ppsm|pptm|ps1|psm1|reg|rpm|scr|sct|sh|shtml|sldm|svg|svgz|sys|url|vb|vbe|vbs|vhd|vhdx|vxd|wsc|wsf|wsh|xhtml|xlam|xll|xlsm|xltm)(?:\.(?:zip|gz|7z|rar))?$/i';

    private const RISKY_MIME = '/^(?:text\/html|image\/svg\+xml|text\/(?:x-shellscript|x-php|x-perl|x-python|javascript|vbscript)|application\/(?:x-msdownload|x-msdos-program|x-dosexec|vnd\.microsoft\.portable-executable|x-executable|x-pie-executable|x-sharedlib|x-mach-binary|x-ms-shortcut|x-sh|x-shellscript|x-bat|hta|java-archive|javascript|x-javascript|xhtml\+xml|vnd\.ms-(?:word|excel|powerpoint)\..*macroenabled.*))$/i';

    /**
     * @param  string  $name  sin rutas ni letras que no se ven
     * @param  string|null  $contentId  cómo lo llama el texto del correo («cid:logo»), sin sus «<>»
     * @param  bool  $inline  sale dentro del texto (una foto pegada, el logo de una firma)
     * @param  bool  $mail  es otro correo, adjunto
     */
    public function __construct(
        public string $name,
        public string $mime,
        public ?string $contentId,
        public bool $inline,
        public bool $mail,
        private string $raw,
        private int $start,
        private int $end,
        private string $encoding,
    ) {}

    public function content(): string
    {
        return MimeReader::content(substr($this->raw, $this->start, $this->end - $this->start), $this->encoding);
    }

    /** Cuánto pesa, sin leerlo si se puede. */
    public function size(): int
    {
        $length = $this->end - $this->start;
        if ($length <= 0) {
            return 0;
        }
        if ($this->encoding !== 'base64') {
            return $this->encoding === 'quoted-printable' ? strlen($this->content()) : $length;
        }
        $letters = $length;
        foreach (["\r", "\n", ' ', "\t"] as $blank) {
            $letters -= substr_count($this->raw, $blank, $this->start, $length);
        }
        $tail = min(8, $length);

        return max(0, intdiv($letters * 3, 4) - substr_count($this->raw, '=', $this->end - $tail, $tail));
    }

    /** ¿Puede hacer daño al abrirlo? No se ofrece para abrir. */
    public function risky(): bool
    {
        return preg_match(self::RISKY, $this->name) === 1 || self::riskyMime($this->mime);
    }

    /** Un tipo que puede hacer daño, venga con el nombre que venga. */
    public static function riskyMime(string $mime): bool
    {
        return preg_match(self::RISKY_MIME, $mime) === 1;
    }

    public function withInline(bool $inline): self
    {
        return new self($this->name, $this->mime, $this->contentId, $inline, $this->mail, $this->raw, $this->start, $this->end, $this->encoding);
    }
}
