<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailSender;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use App\Support\Pii\Pii;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que el equipo dijo de los correos de una dirección (0.96.0, docs/diseno/correo-que-entra.md §3). **La** forma de recordarlo y de olvidarlo:
 * cada dirección tiene una sola respuesta, así que decir lo contrario cambia la de antes. Quién es «la dirección» de un correo lo dice
 * `InboundEmail::sender()`.
 */
final class MailSenders
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** Lo que se dijo de quien manda este correo, o null. */
    public static function of(InboundEmail $email): ?InboundMailSender
    {
        $sender = $email->sender();

        return $sender === null ? null : self::find($email->workspace_id, $sender['email']);
    }

    /** ¿Alguien del equipo dijo que los de esta dirección siempre son un chat? */
    public static function expected(InboundEmail $email): bool
    {
        return self::of($email)?->goes_to === InboundMailSender::CHAT;
    }

    /**
     * La dirección que tiene sentido recordar al decir «Este sí es un chat», o null: de un correo que mandó el negocio, reenvió alguien o es un
     * rebote no hay nada que recordar, y el de una persona ya es un chat solo.
     */
    public static function rememberable(Workspace $workspace, InboundEmail $email): ?string
    {
        $address = in_array($email->reason, ['automatic', 'bulk', 'spam', 'not_chat'], true) ? ($email->sender()['email'] ?? null) : null;

        return $address === null || Mailboxes::isOwn($address, Mailboxes::own($workspace)) ? null : $address;
    }

    /** @param string $goesTo `InboundMailSender::CHAT` u `OTHER` */
    public function remember(Workspace $workspace, string $address, string $goesTo, string $userId): InboundMailSender
    {
        $address = BlindIndex::normalizeEmail($address);
        $sender = InboundMailSender::query()->updateOrCreate(['workspace_id' => $workspace->id, 'address_bidx' => BlindIndex::email($workspace->id, $address)],
            ['address' => $address, 'goes_to' => $goesTo, 'said_by' => $userId]);
        $sender->touch(); // decirlo otra vez cuenta desde ahora (`HandleInboundEmail`: lo que contesta algo que se le escribió después sí entra)
        $this->audit->handle($goesTo === InboundMailSender::CHAT ? 'inbox.mail_sender_chat' : 'inbox.mail_sender_other', null, ['address' => Pii::mask($address)], $workspace->id, null, $userId);

        return $sender;
    }

    public function forget(InboundMailSender $sender, string $userId): void
    {
        $sender->delete();
        $this->audit->handle('inbox.mail_sender_removed', null, ['address' => Pii::mask($sender->address)], $sender->workspace_id, null, $userId);
    }

    /**
     * Lo que se dijo de los correos de una persona, para su copia y su borrado.
     *
     * @param  list<string>  $addresses  sus índices ciegos (`ForgetMail::addresses`)
     * @return Builder<InboundMailSender>
     */
    public static function ofPerson(string $workspaceId, array $addresses): Builder
    {
        return InboundMailSender::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('address_bidx', $addresses);
    }

    private static function find(string $workspaceId, string $address): ?InboundMailSender
    {
        return InboundMailSender::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('address_bidx', BlindIndex::email($workspaceId, $address))->first();
    }
}
