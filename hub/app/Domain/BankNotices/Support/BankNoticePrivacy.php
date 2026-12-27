<?php

declare(strict_types=1);

namespace App\Domain\BankNotices\Support;

use App\Domain\BankNotices\Models\BankPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto se guarda de los pagos que avisó el banco y qué queda si la persona pide borrar sus datos (0.96.0, docs/cumplimiento.md §10.22). El pago
 * queda, porque es de las cuentas del negocio; quién lo hizo, no.
 */
final class BankNoticePrivacy
{
    /** Lo que dice de alguien. */
    private const PERSONAL = ['payer' => null, 'reference' => null, 'reference_bidx' => null, 'target_label' => null, 'contact_id' => null, 'conversation_id' => null, 'inbound_email_id' => null];

    /**
     * @param  list<string>  $contactIds
     * @return int cuántos pagos quedaron sin su nombre
     */
    public static function forget(string $workspaceId, array $contactIds): int
    {
        $rows = DB::table('bank_payments')->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->get(['id', 'inbound_email_id']);
        $ids = $rows->pluck('id')->all();
        DB::table('inbound_emails')->where('workspace_id', $workspaceId)->whereIn('id', $rows->pluck('inbound_email_id')->filter()->all())->delete();
        DB::table('notices')->where('workspace_id', $workspaceId)->where('subject_type', 'bank_payment')->whereIn('subject_id', $ids)->delete();

        return DB::table('bank_payments')->where('workspace_id', $workspaceId)->whereIn('id', $ids)->update(self::PERSONAL);
    }

    /**
     * @param  list<string>  $contactIds
     * @return list<array<string, mixed>>
     */
    public static function export(string $workspaceId, array $contactIds): array
    {
        return array_values(BankPayment::query()->where('workspace_id', $workspaceId)->whereIn('contact_id', $contactIds)->orderBy('id')->get()
            ->map(fn (BankPayment $p): array => ['paid_at' => ($p->paid_at ?? $p->sent_at)->toIso8601String(), 'amount' => $p->amount, 'currency' => $p->currency, 'payer' => $p->payer, 'reference' => $p->reference, 'for' => $p->target_label])->all());
    }

    /**
     * Los que nadie enseñó, a los 30 días; los que no son de nadie o no eran de una venta, al año; y el correo, a los 30 días de resuelto. De los que sí
     * eran de una venta queda el pago, y el nombre de quien pagó se va con los mensajes.
     *
     * @param  int  $messageDays  cuánto se guardan los mensajes
     */
    public static function expire(CarbonImmutable $now, int $messageDays, bool $dryRun = false): int
    {
        $old = fn (): Builder => DB::table('bank_payments')->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereIn('state', [BankPayment::UNREAD, BankPayment::UNPROVEN])->where('sent_at', '<', $now->subDays(BankPayment::KEEP_MAIL_DAYS)))
            ->orWhere(fn (Builder $q) => $q->whereIn('state', [BankPayment::OPEN, BankPayment::DISMISSED])->where('sent_at', '<', $now->subDays(BankPayment::KEEP_DAYS))));
        $resolved = fn (): Builder => DB::table('bank_payments')->whereIn('state', [BankPayment::CONFIRMED, BankPayment::DISMISSED])->whereNotNull('inbound_email_id')->where('resolved_at', '<', $now->subDays(BankPayment::KEEP_MAIL_DAYS));
        $named = fn (): Builder => DB::table('bank_payments')->where('state', BankPayment::CONFIRMED)->where('sent_at', '<', $now->subDays($messageDays))
            ->where(fn (Builder $q) => $q->whereNotNull('payer')->orWhereNotNull('reference'));
        if ($dryRun) {
            return $old()->count() + $resolved()->count() + $named()->count();
        }

        return self::each($old, function (array $ids, array $mails): void {
            self::mails($mails);
            DB::table('bank_payments')->whereIn('id', $ids)->delete();
        }) + self::each($resolved, function (array $ids, array $mails): void {
            self::mails($mails);
            DB::table('bank_payments')->whereIn('id', $ids)->update(['inbound_email_id' => null]);
        }) + self::each($named, fn (array $ids) => DB::table('bank_payments')->whereIn('id', $ids)->update(['payer' => null, 'reference' => null, 'reference_bidx' => null]));
    }

    /** @param list<string> $ids */
    private static function mails(array $ids): void
    {
        DB::table('inbound_emails')->whereIn('id', $ids)->delete();
    }

    /**
     * @param  callable(): Builder  $rows
     * @param  callable(list<string>, list<string>): mixed  $do
     */
    private static function each(callable $rows, callable $do): int
    {
        $total = 0;
        do {
            $batch = $rows()->orderBy('id')->limit(1000)->get(['id', 'inbound_email_id']);
            if ($batch->isNotEmpty()) {
                $do(array_values($batch->pluck('id')->map(strval(...))->all()), array_values($batch->pluck('inbound_email_id')->filter()->map(strval(...))->all()));
            }
            $total += $batch->count();
        } while ($batch->count() === 1000);

        return $total;
    }
}
