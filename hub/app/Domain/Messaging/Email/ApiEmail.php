<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email;

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\EmailBuilder;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

/**
 * **La** traducción del correo de `EmailBuilder::build` a las partes que piden las API de correo (0.58.0): remitente con
 * nombre, destinatario, asunto, HTML, texto, «Responder a», las cabeceras propias (`List-Unsubscribe`,
 * `List-Unsubscribe-Post`, `X-IGR-Message` y las de `OutgoingMessage::$headers`) y los adjuntos en base64. `mime` es el
 * correo entero (Mailgun lo recibe crudo en `messages.mime`). Así cada driver no repite `EmailBuilder` y el correo sale
 * igual por SES, SMTP o una API.
 */
final class ApiEmail
{
    /** Cabeceras que cada API arma sola a partir de sus campos: no se mandan como propias. */
    private const STANDARD_HEADERS = [
        'from', 'to', 'cc', 'bcc', 'subject', 'reply-to', 'sender', 'message-id', 'date', 'mime-version',
        'content-type', 'content-transfer-encoding', 'return-path',
    ];

    /**
     * @param  array<string, string>  $headers  cabeceras propias (nombre → valor)
     * @param  list<Address>  $cc  las personas en copia (0.96.0)
     * @param  list<array{filename: string, content_type: string, content: string}>  $attachments  `content` en base64
     */
    public function __construct(
        public readonly string $fromEmail,
        public readonly string $fromName,
        public readonly string $to,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly ?string $replyTo,
        public readonly array $headers,
        public readonly array $attachments,
        public readonly string $mime,
        public readonly ?string $igrMessageId,
        public readonly array $cc = [],
    ) {}

    public static function from(ChannelAccount $account, OutgoingMessage $message): self
    {
        return self::fromEmail(EmailBuilder::build($account, $message));
    }

    public static function fromEmail(Email $email): self
    {
        $from = $email->getFrom()[0] ?? null;
        $to = $email->getTo()[0] ?? null;
        $text = is_string($email->getTextBody()) ? $email->getTextBody() : '';
        $html = is_string($email->getHtmlBody()) ? $email->getHtmlBody() : nl2br(e($text));
        $headers = [];
        foreach ($email->getHeaders()->all() as $header) {
            if (! in_array(strtolower($header->getName()), self::STANDARD_HEADERS, true)) {
                $headers[$header->getName()] = $header->getBodyAsString();
            }
        }
        $attachments = [];
        foreach ($email->getAttachments() as $part) {
            $attachments[] = self::attachment($part);
        }

        return new self(
            $from?->getAddress() ?? '', $from?->getName() ?? '', $to?->getAddress() ?? '', (string) $email->getSubject(),
            $html, $text, ($email->getReplyTo()[0] ?? null)?->getAddress(), $headers, $attachments, $email->toString(),
            $headers['X-IGR-Message'] ?? null, array_values($email->getCc()),
        );
    }

    /** «Nombre <correo>» para las API que lo piden en un texto (Postmark, Resend); el nombre entre comillas si hace falta. */
    public function fromHeader(): string
    {
        return self::named($this->fromName, $this->fromEmail);
    }

    /** @return list<string> las personas en copia, cada una como «Nombre <correo>» */
    public function ccHeaders(): array
    {
        return array_map(fn (Address $a): string => self::named($a->getName(), $a->getAddress()), $this->cc);
    }

    /** @return list<array{email: string, name?: string}> las personas en copia, para las API que las piden por partes */
    public function ccList(): array
    {
        return array_map(fn (Address $a): array => ['email' => $a->getAddress()] + ($a->getName() !== '' ? ['name' => $a->getName()] : []), $this->cc);
    }

    private static function named(string $name, string $email): string
    {
        if ($name === '') {
            return $email;
        }

        return (preg_match('/[",<>@;:()\[\]\\\\]/', $name) === 1 ? '"'.addcslashes($name, '"\\').'"' : $name).' <'.$email.'>';
    }

    /** El dominio del remitente (Mailgun lo pone en la ruta; los demás lo revisan en su panel). */
    public function fromDomain(): string
    {
        return strtolower(substr((string) strrchr($this->fromEmail, '@'), 1));
    }

    /** @return array{filename: string, content_type: string, content: string} */
    private static function attachment(DataPart $part): array
    {
        return [
            'filename' => $part->getFilename() ?? 'adjunto',
            'content_type' => $part->getContentType(),
            'content' => base64_encode($part->getBody()),
        ];
    }
}
