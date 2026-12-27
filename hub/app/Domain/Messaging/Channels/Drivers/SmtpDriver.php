<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\Drivers;

use App\Domain\Messaging\Channels\ChannelCapabilities;
use App\Domain\Messaging\Channels\ChannelDriver;
use App\Domain\Messaging\Channels\Data\OutgoingMessage;
use App\Domain\Messaging\Channels\Data\SendResult;
use App\Domain\Messaging\Channels\Data\WebhookBatch;
use App\Domain\Messaging\Channels\LostAnswer;
use App\Domain\Messaging\Email\ProviderText;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Suppression;
use App\Domain\Messaging\Support\EmailBuilder;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\SafeUrl;
use App\Support\Net\UnsafeUrl;
use App\Support\Pii\BlindIndex;
use App\Support\Pii\Pii;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * SMTP genérico (alternativa a SES). Sin webhooks: solo se sabe que el servidor
 * aceptó el correo; los rebotes llegan al buzón del remitente.
 *
 * Errores (RFC 5321 §4.2.1): una respuesta 5xx es definitiva y no se reintenta («The SMTP client SHOULD NOT repeat the
 * exact request»), con `error_code` `smtp_<código>` (550 buzón que no existe, 535 usuario o clave malos…); un 4xx, la
 * conexión o el tiempo de espera sí (`smtp` o `smtp_4xx`). Si el servidor rechaza al destinatario (550, 551 o 553) con un
 * estado extendido de buzón de destino malo (`HARD_BOUNCE_STATUS`, RFC 3463), es un rebote duro: se suprime esa
 * dirección como un rebote de SES. El texto del servidor se guarda con los correos enmascarados (`ProviderText`).
 */
class SmtpDriver implements ChannelDriver
{
    /** Respuestas al destinatario que significan que el buzón no existe o no sirve. */
    private const HARD_BOUNCE_CODES = [550, 551, 553];

    /** Estados extendidos (RFC 3463) del buzón o el dominio de destino: malo, inexistente, mal escrito, se mudó, sin MX. */
    private const HARD_BOUNCE_STATUS = '/(?<![\d.])5\.1\.(?:1|2|3|6|10)(?!\.?\d)/';

    public function send(ChannelAccount $account, OutgoingMessage $message): SendResult
    {
        $email = EmailBuilder::build($account, $message);
        try {
            $sent = $this->transport($account)->send($email);
        } catch (UnsafeUrl $e) {
            // El host SMTP no es público (o no resuelve): no se reintenta (S5).
            return SendResult::failed($e->getMessage(), $e->reason, false);
        } catch (TransportExceptionInterface $e) {
            return $this->failure($account, $message, $e);
        }

        return SendResult::sent($sent?->getMessageId() ?? $email->getHeaders()->get('Message-ID')?->getBodyAsString());
    }

    /** Symfony deja el código de la respuesta SMTP en el de la excepción (0 sin respuesta: red o tiempo de espera). */
    private function failure(ChannelAccount $account, OutgoingMessage $message, TransportExceptionInterface $e): SendResult
    {
        $code = (int) $e->getCode();
        $detail = ProviderText::clean($e->getMessage()) ?? (string) __('El servidor SMTP no recibió el correo.');
        if ($code < 400 && LostAnswer::smtp($e)) {
            return SendResult::unconfirmed(LostAnswer::message((string) __('tu servidor de correo')));
        }
        if ($code < 500 || $code > 599) {
            return SendResult::failed($detail, $code >= 400 && $code <= 499 ? 'smtp_'.$code : 'smtp', true);
        }
        // Con una copia mala, el servidor rechaza todo el correo (0.96.0): se dice cuál fue. Si no dice a quién rechazó, no se suprime a nadie.
        $copies = array_column($message->cc, 'email');
        $copy = array_find($copies, fn (string $email): bool => stripos($e->getMessage(), $email) !== false);
        $sure = $copy !== null || $copies === [] || stripos($e->getMessage(), $message->to) !== false;
        if ($sure && in_array($code, self::HARD_BOUNCE_CODES, true) && preg_match(self::HARD_BOUNCE_STATUS, $e->getMessage()) === 1) {
            $this->suppress($account, $copy ?? $message->to);
        }
        if ($copy !== null) {
            return SendResult::failed((string) __('El correo no salió: tu servidor no aceptó a :email, que iba en copia. Vuelve a enviarlo sin esa dirección.', ['email' => $copy]), 'copy_rejected', false);
        }

        return SendResult::failed($detail, 'smtp_'.$code, false);
    }

    /**
     * El buzón no existe: se suprime la dirección a la que se envió (la misma regla que un rebote duro de SES), siempre
     * en el espacio de trabajo de la cuenta.
     */
    private function suppress(ChannelAccount $account, string $to): void
    {
        $workspaceId = (string) $account->workspace_id;
        if ($workspaceId === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }
        $add = fn () => Suppression::add($workspaceId, 'email', BlindIndex::email($workspaceId, $to), 'bounce');
        $current = app(CurrentWorkspace::class);
        if ($current->has() && $current->id() === $workspaceId) {
            $add();
        } elseif (($workspace = Workspace::query()->find($workspaceId)) !== null) {
            $current->run($workspace, $add);
        } else {
            return;
        }
        Log::info('igr.messaging.suppressed', ['reason' => 'bounce', 'provider' => 'smtp', 'recipient' => Pii::mask($to)]);
    }

    /**
     * El host lo elige el cliente (S5): se resuelve al enviar, todas sus IP deben ser públicas y se conecta a la IP
     * revisada, con el nombre original para validar el certificado TLS (`peer_name`).
     */
    protected function transport(ChannelAccount $account): TransportInterface
    {
        $host = (string) $account->credential('host');
        $port = (int) ($account->credential('port') ?? 587);
        $pinned = SafeUrl::pin($host, $port);
        $connectTo = $pinned->ip === null ? $host : (str_contains($pinned->ip, ':') ? '['.$pinned->ip.']' : $pinned->ip);
        $transport = new EsmtpTransport($connectTo, $port, $account->credential('encryption') === 'ssl' ? true : null);
        $stream = $transport->getStream();
        if ($pinned->ip !== null && $stream instanceof SocketStream) {
            $stream->setStreamOptions(['ssl' => ['peer_name' => $pinned->host]]);
        }
        if (($user = $account->credential('username')) !== null) {
            $transport->setUsername($user);
            $transport->setPassword((string) $account->credential('password'));
        }

        return $transport;
    }

    public function handleWebhook(Request $request, ?ChannelAccount $account): WebhookBatch
    {
        return new WebhookBatch;
    }

    public function syncTemplates(ChannelAccount $account): int
    {
        return 0;
    }

    public function estimateCost(ChannelAccount $account, string $country, MessageKind $kind): ?float
    {
        return null;
    }

    public function capabilities(): ChannelCapabilities
    {
        return ChannelCapabilities::basic(true, (int) config('igr-messaging.smtp.rate_per_second', 5), 100000, media: true);
    }
}
