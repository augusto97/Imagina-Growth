<?php

declare(strict_types=1);

namespace App\Domain\Billing\Usage;

use App\Domain\Billing\Mail\BillingNoticeMail;
use App\Domain\Billing\Mail\CollectionsAlertMail;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Los avisos de las cuentas en prueba (0.81.0): al cliente, tres días antes de que termine; a la plataforma, una sola vez, las
 * que no tienen fecha de fin, que siguen en prueba hasta que alguien les ponga una.
 */
final class TrialNotices
{
    public const DAYS_BEFORE = 3;

    public function __construct(private readonly Branding $branding) {}

    public function handle(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $pending = fn () => Account::query()->where('billing_status', BillingStatus::TRIAL)->whereNull('trial_notice_at');
        KeepGoing::each('billing.status', $pending()->whereBetween('trial_ends_at', [$now, $now->addDays(self::DAYS_BEFORE)])->get(), function (Account $account): void {
            // Con el cobro automático ya autorizado, al terminar la prueba sigue sola.
            if (BillingSubscription::liveFor($account->id) !== null || $this->ending($account)) {
                self::told([$account->id]);
            }
        }, fn (Account $account): array => ['account' => $account->id]);
        $endless = $pending()->whereNull('trial_ends_at')->orderBy('name')->limit(100)->get();
        if ($endless->isNotEmpty() && self::send(BillingRecipients::platform(), new CollectionsAlertMail(CollectionsAlertMail::TRIALS, '', array_values($endless->map(fn (Account $a) => $a->name)->all())))) {
            self::told(array_values($endless->map(fn (Account $a) => $a->id)->all()));
        }
    }

    private function ending(Account $account): bool
    {
        $workspace = Workspace::query()->where('account_id', $account->id)->orderBy('created_at')->first();
        if ($workspace === null) {
            return false;
        }
        $ends = CarbonImmutable::parse((string) DB::table('accounts')->where('id', $account->id)->value('trial_ends_at'));

        return self::send(BillingRecipients::for($account), new BillingNoticeMail($account->name, BillingStatus::TRIAL, BillingStatus::TRIAL_ENDED, $ends, $this->branding->for($workspace), UsageAlerts::url($workspace)));
    }

    /**
     * @param  list<string>  $recipients
     * @return bool salió al menos uno; si no, se intenta en la siguiente revisión
     */
    private static function send(array $recipients, Mailable $mail): bool
    {
        $sent = false;
        foreach ($recipients as $to) {
            try {
                Mail::to($to)->send(clone $mail);
                $sent = true;
            } catch (Throwable $e) {
                Log::warning('igr.billing.trial_mail_failed', ['error' => class_basename($e)]);
            }
        }

        return $sent;
    }

    /** @param list<string> $ids */
    private static function told(array $ids): void
    {
        DB::table('accounts')->whereIn('id', $ids)->update(['trial_notice_at' => now()]);
    }
}
