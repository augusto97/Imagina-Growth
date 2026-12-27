<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\BankNotices\TakeBankNotice;
use App\Domain\Messaging\Models\InboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Borrar los correos que llegaron (0.96.0, docs/diseno/correo-que-entra.md §3), con el correo entero si seguía guardado. **La** forma de
 * hacerlo: borrar solo la fila dejaría lo que decía en el disco. Lo usan la limpieza de cada noche, el archivo de los mensajes viejos y la
 * persona que pide borrar sus datos.
 */
final class ForgetMail
{
    private const BATCH = 500;

    /**
     * Los que no fueron un chat, a los 30 días; los avisos del banco, cuando se resuelvan (`BankNoticePrivacy`). Los que sí, se van con su mensaje (`ofMessages`); si el mensaje ya no está, a la misma edad.
     */
    public static function expired(CarbonImmutable $now, int $messageDays, bool $dryRun = false): int
    {
        $rows = fn (): Builder => DB::table('inbound_emails')->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('state', '!=', InboundEmail::CHAT)->where(fn (Builder $q) => $q->whereNull('reason')->orWhere('reason', '!=', TakeBankNotice::REASON))->where('received_at', '<', $now->subDays(InboundEmail::KEEP_DAYS)))
            ->orWhere('received_at', '<', $now->subDays($messageDays)));

        return $dryRun ? $rows()->count() : self::forget($rows);
    }

    /** @param list<string> $messageIds */
    public static function ofMessages(string $workspaceId, array $messageIds): int
    {
        return $messageIds === [] ? 0 : self::forget(fn (): Builder => DB::table('inbound_emails')->where('workspace_id', $workspaceId)->whereIn('message_id', $messageIds));
    }

    /**
     * Todo lo que escribió una persona: lo que está en sus chats y lo que quedó en «Otros correos» con alguna de sus direcciones.
     *
     * @param  list<string>  $contactIds
     * @param  list<string>  $addresses  sus índices ciegos (`addresses`), que hay que leer antes de borrar sus identidades
     */
    public static function ofPerson(string $workspaceId, array $contactIds, array $addresses): int
    {
        return self::forget(fn (): Builder => self::theirs($workspaceId, $contactIds, $addresses));
    }

    /**
     * @param  list<string>  $contactIds
     * @param  list<string>  $addresses
     */
    public static function theirs(string $workspaceId, array $contactIds, array $addresses): Builder
    {
        return DB::table('inbound_emails')->where('workspace_id', $workspaceId)
            ->where(fn (Builder $q) => $q->whereIn('contact_id', $contactIds)->orWhereIn('writer_bidx', $addresses));
    }

    /**
     * Las direcciones de una persona: la de su ficha y las demás que se le conocen.
     *
     * @param  list<string>  $contactIds
     * @return list<string>
     */
    public static function addresses(string $workspaceId, array $contactIds): array
    {
        $of = fn (string $table, string $column) => DB::table($table)->where('workspace_id', $workspaceId)->whereIn($table === 'contacts' ? 'id' : 'contact_id', $contactIds)
            ->when($table !== 'contacts', fn (Builder $q) => $q->where('type', 'email_hash'))->whereNotNull($column)->pluck($column)->all();

        return array_values(array_unique(array_map('strval', [...$of('contacts', 'email_bidx'), ...$of('contact_identities', 'value')])));
    }

    /** @param callable(): Builder $rows */
    private static function forget(callable $rows): int
    {
        $total = 0;
        do {
            $batch = $rows()->orderBy('id')->limit(self::BATCH)->get(['id', 'workspace_id', 'stored']);
            foreach ($batch->where('stored', 1) as $row) {
                MailVault::forget((string) $row->workspace_id, (string) $row->id);
            }
            $total += $batch->isEmpty() ? 0 : DB::table('inbound_emails')->whereIn('id', $batch->pluck('id')->all())->delete();
        } while ($batch->count() === self::BATCH);

        return $total;
    }
}
