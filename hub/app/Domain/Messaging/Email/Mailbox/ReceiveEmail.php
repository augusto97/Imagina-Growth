<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Inbound\MailHeaders;
use App\Domain\Messaging\Models\InboundEmail;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\WorkspaceClosure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Llegó un correo a una dirección de la plataforma (0.96.0, docs/diseno/correo-que-entra.md §6). Lo llama quien lo recibe (Amazon o la otra
 * puerta), que ya comprobó que viene de ahí. Aquí solo se guarda: leerlo y decidir qué es se hace en la cola (`HandleInboundEmail`). Cuando
 * esto termina ya no se pierde, así que quien lo mandó puede borrar el suyo.
 */
final class ReceiveEmail
{
    /** Lo que deja pasar Amazon. */
    public const MAX_BYTES = 40 * 1024 * 1024;

    /**
     * @param  string  $raw  el correo entero, como llegó
     * @param  list<string>  $recipients  a qué direcciones llegó (el sobre, no lo que dice «Para»: un reenvío deja el del negocio)
     * @param  bool  $spam  quien lo recibió dice que es spam
     * @param  bool  $virus  y que trae un virus: no se guarda, solo que llegó
     * @return list<InboundEmail> uno por cada dirección de las nuestras; los que ya habían llegado, tal como están
     */
    public function accept(string $raw, array $recipients, bool $spam = false, bool $virus = false): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            Log::warning('igr.mail.refused', ['bytes' => strlen($raw)]);

            return [];
        }
        $id = trim((string) (MailHeaders::parse(substr($raw, 0, 256 * 1024))->ids('message-id')[0] ?? ''));
        $key = hash('sha256', $id !== '' ? $id : $raw);
        $out = [];
        foreach ($recipients as $recipient) {
            $box = Mailboxes::find($recipient);
            if ($box === null || isset($out[$box->id])) {
                continue;
            }
            $email = $this->one($box, $key, $raw, $spam, $virus);
            if ($email !== null) {
                $out[$box->id] = $email;
            }
        }

        return array_values($out);
    }

    private function one(InboundMailbox $box, string $key, string $raw, bool $spam, bool $virus): ?InboundEmail
    {
        $workspace = Workspace::query()->find($box->workspace_id);
        if ($workspace === null || WorkspaceClosure::isClosed($workspace) || Mailboxes::account($box)?->receives() !== true) {
            return null; // cerraron el negocio o quitaron la dirección
        }
        $known = fn (): ?InboundEmail => InboundEmail::withoutWorkspaceScope()->where('mailbox_id', $box->id)->where('mail_key', $key)->first();
        if (($email = $known()) !== null) {
            return $email;
        }
        $email = new InboundEmail(['workspace_id' => $box->workspace_id, 'mailbox_id' => $box->id, 'mail_key' => $key, 'size' => strlen($raw), 'received_at' => now(), 'stored' => ! $virus,
            'state' => $spam || $virus ? InboundEmail::OTHER : InboundEmail::RECEIVED, 'reason' => $virus ? 'virus' : ($spam ? 'spam' : null)]);
        $email->id = strtoupper((string) Str::ulid());
        if (! $virus) {
            MailVault::put($email->workspace_id, $email->id, $raw); // primero el correo: una fila sin él no serviría
        }
        try {
            $email->save();
        } catch (UniqueConstraintViolationException) {
            MailVault::forget($email->workspace_id, $email->id); // el mismo aviso llegó dos veces a la vez

            return $known();
        } catch (Throwable $e) {
            MailVault::forget($email->workspace_id, $email->id);

            throw $e;
        }
        InboundMailbox::withoutWorkspaceScope()->whereKey($box->id)->toBase()->update(['last_received_at' => now(), 'verified_at' => $box->verified_at ?? now()]);
        if ($email->state === InboundEmail::RECEIVED) {
            ReadInboundEmail::dispatch($email->workspace_id, $email->id);
        }

        return $email;
    }
}
