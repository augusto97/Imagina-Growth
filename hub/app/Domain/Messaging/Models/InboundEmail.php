<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * Un correo que llegó (0.96.0, docs/diseno/correo-que-entra.md §3): qué se hizo con él y por qué. `HandleInboundEmail` es lo único que
 * cambia su estado.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $mailbox_id
 * @property string $mail_key
 * @property string $state received | chat | other | taken
 * @property string|null $kind `Email\Inbound\MailKind`
 * @property string|null $reason por qué no es un chat (`REASONS`), o quién se lo quedó
 * @property string|null $signed_by el dominio que lo firmó, si es el de quien dice que lo escribió: sin esto, el remitente no está comprobado
 * @property string|null $writer_bidx
 * @property array{email: string, name: string|null}|null $writer con quién es la conversación (cifrado)
 * @property string|null $subject (cifrado)
 * @property array{message_id: string|null, references: list<string>, from: string|null, to: list<string>, cc: list<string>, from_name?: string|null, files?: int, passed?: array{email: string, name: string|null}, access?: bool}|null $envelope
 *                                                                                                                                                                                                                                                 (cifrado) y, de los que quedan en «Otros correos», cuántos archivos traía, de quién era si lo reenviaron y si trae con qué entrar a una cuenta
 * @property bool $stored el correo entero sigue guardado (`MailVault`)
 * @property int $attempts
 * @property int $size
 * @property string|null $contact_id
 * @property string|null $conversation_id
 * @property string|null $message_id
 * @property CarbonInterface $received_at
 */
class InboundEmail extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'iem';

    /** Guardado, falta leerlo. */
    public const RECEIVED = 'received';

    /** Es un mensaje de un chat. */
    public const CHAT = 'chat';

    /** Quedó en «Otros correos»: no cuenta como pendiente y se borra a los 30 días. */
    public const OTHER = 'other';

    /** Se lo quedó otra parte de la app (`MailTaker`): el aviso del banco, el código de Gmail. */
    public const TAKEN = 'taken';

    /** Cuántos días se guarda lo que no fue un chat. */
    public const KEEP_DAYS = 30;

    /**
     * Por qué un correo no es un chat: `automatic`, `bulk` y `bounce` (`MailKind`); `spam` y `virus`, lo que dijo quien lo recibió; `own`, lo
     * escribió el negocio; `forwarded`, alguien del negocio reenvió el de otra persona (hay que decir de quién es); `duplicate`, ya está en el
     * chat de otra dirección del negocio; `no_sender`, no dice quién lo escribió; `unreadable`, no se pudo leer; `too_large`, pesaba más de lo
     * que recibimos y no se guardó; `too_many`, la misma persona mandó demasiados en una hora; `not_chat`, alguien del equipo dijo que lo de esa
     * dirección no es un chat. Uno que todavía no se lee (`received`) con `spam` llegó así, pero de una dirección que se dejó pasar.
     */
    public const REASONS = ['automatic', 'bulk', 'bounce', 'spam', 'virus', 'own', 'forwarded', 'duplicate', 'no_sender', 'unreadable', 'too_large', 'too_many', 'not_chat'];

    /** Un correo más pesado que esto no se guarda para verlo como venía: el texto sí está en el chat. */
    private const CONTENT_MAX = 3_000_000;

    protected $fillable = ['workspace_id', 'mailbox_id', 'mail_key', 'state', 'reason', 'size', 'stored', 'received_at'];

    protected $hidden = ['writer', 'writer_bidx', 'subject', 'envelope', 'content'];

    protected function casts(): array
    {
        return ['writer' => 'encrypted:array', 'subject' => 'encrypted', 'envelope' => 'encrypted:array', 'stored' => 'boolean', 'attempts' => 'integer', 'size' => 'integer',
            'received_at' => 'datetime'];
    }

    /**
     * ¿Está comprobado que lo escribió el dueño de esa dirección? El dominio que lo firmó es el suyo y le respondemos ahí mismo. Cualquiera
     * puede poner el correo de otra persona como remitente: sin esto, no se le cuenta nada de ella (`docs/diseno/correo-que-entra.md` §3).
     */
    public function proven(): bool
    {
        return $this->signed_by !== null && ($this->writer['email'] ?? null) !== null && $this->writer['email'] === ($this->envelope['from'] ?? null);
    }

    /**
     * De qué dirección salen estos correos: la que se recuerda con «Este sí es un chat» y «No es un chat» (`Email\Mailbox\MailSenders`). La de un
     * programa es la del remitente aunque se le conteste a otra (un portal que avisa de cada interesado); la de una persona, aquella con la que se
     * conversa.
     *
     * @return array{email: string, name: string|null}|null
     */
    public function sender(): ?array
    {
        $from = is_string($this->envelope['from'] ?? null) ? ['email' => $this->envelope['from'], 'name' => $this->envelope['from_name'] ?? null] : null;

        return in_array($this->kind, ['automatic', 'bulk', 'bounce'], true) ? ($from ?? $this->writer) : ($this->writer ?? $from);
    }

    /** ¿Está comprobado que salió de esa dirección (`sender`)? Con la firma de su dominio; sin ella, cualquiera pudo ponerla. */
    public function senderProven(): bool
    {
        return $this->signed_by !== null && $this->sender() !== null && $this->sender()['email'] === ($this->envelope['from'] ?? null);
    }

    /**
     * ¿Está comprobado que ese mensaje de un chat de correo lo escribió la persona del chat? `proven`, y que no sea alguien que estaba copiado
     * (`MailThread::joined`): ese es quien dice, pero no es ella.
     */
    public static function provenFor(Message $message): bool
    {
        return (((array) $message->payload)['mail']['guest'] ?? false) !== true && self::wroteBy(self::of($message), $message);
    }

    /** El correo de ese mensaje. Mientras entra al chat todavía no dice cuál es su mensaje: se busca por el que nombra el mensaje. */
    public static function of(Message $message): ?self
    {
        $id = ((array) $message->payload)['mail']['id'] ?? null;

        return is_string($id) ? self::findByPublicId($id) : self::query()->where('message_id', $message->id)->first();
    }

    /** ¿Ese correo comprueba que lo escribió quien dice el mensaje? */
    public static function wroteBy(?self $email, Message $message): bool
    {
        return $email !== null && $email->proven() && $email->writer !== null && $email->writer['email'] === (((array) $message->payload)['mail']['from'] ?? null);
    }

    /** ¿Escribió después de esa fecha un correo que comprobó de quién es? (`proven`) */
    public static function wroteSince(string $workspaceId, string $bidx, string $since): bool
    {
        return self::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('writer_bidx', $bidx)->whereNotNull('signed_by')->where('received_at', '>', $since)
            ->orderByDesc('received_at')->limit(5)->get(['id', 'workspace_id', 'signed_by', 'writer', 'envelope'])->contains(fn (self $e): bool => $e->proven());
    }

    /** Lo que decía, como venía: la página y, si no traía, el texto. */
    public function keepContent(?string $html, string $text): void
    {
        $json = (string) json_encode($html !== null ? ['html' => $html] : ['text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->setAttribute('content', strlen($json) > self::CONTENT_MAX ? null : Crypt::encryptString((string) gzcompress($json)));
    }

    /** @return array{html: string|null, text: string|null}|null null si no se guardó (era muy pesado) o ya se borró */
    public function content(): ?array
    {
        $stored = $this->getAttribute('content');
        if (! is_string($stored) || $stored === '') {
            return null;
        }
        try {
            $data = json_decode((string) gzuncompress(Crypt::decryptString($stored)), true);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return is_array($data) ? ['html' => is_string($data['html'] ?? null) ? $data['html'] : null, 'text' => is_string($data['text'] ?? null) ? $data['text'] : null] : null;
    }
}
