<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Support;

use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Email\Mailbox\MailFiles;
use App\Domain\Messaging\Models\ChannelAccount;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Correo MIME con las cabeceras que piden Gmail y Yahoo (cumplimiento.md §8):
 * List-Unsubscribe con URL https y List-Unsubscribe-Post de un clic (RFC 8058)
 * en el marketing, y un Message-ID propio para seguir el mensaje. La respuesta a un correo (0.96.0, `MailReply`) sale con la dirección a la que
 * escribió la persona, si se puede, dentro de su hilo, con copia a quien se eligió y con sus archivos.
 */
final class EmailBuilder
{
    public static function build(ChannelAccount $account, OutgoingMessage $message): Email
    {
        $fromEmail = (string) ($message->mail['from'] ?? $account->credential('from_email') ?? 'hola@'.($account->credential('domain') ?? 'example.com'));
        $domain = substr((string) strrchr($fromEmail, '@'), 1) ?: 'example.com';
        $email = (new Email)
            ->from(new Address($fromEmail, (string) ($account->credential('from_name') ?? $account->display_name)))
            ->to($message->to)
            ->subject((string) $message->subject);
        foreach ($message->cc as $one) {
            $email->addCc(new Address($one['email'], $one['name'] ?? ''));
        }
        foreach (MailFiles::contents($message->files) as $file) {
            $email->attach($file['content'], $file['name'], $file['mime']);
        }
        if ($message->html !== null) {
            $email->html($message->html);
        }
        $email->text($message->text ?? strip_tags((string) $message->html));
        if (($reply = $message->mail['reply_to'] ?? $account->credential('reply_to')) !== null) {
            $email->replyTo($reply);
        }
        $headers = $email->getHeaders();
        $headers->addIdHeader('Message-ID', strtolower($message->messageId).'@'.$domain);
        $headers->addTextHeader('X-IGR-Message', $message->messageId);
        foreach ($message->headers + $message->threadHeaders() as $name => $value) {
            $headers->addTextHeader($name, $value);
        }

        return $email;
    }
}
