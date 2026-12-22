<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Channels\Sms\SmsBalance;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Console\Command;
use Throwable;

/** Una vez al día (0.80.0): el saldo de las cuentas de SMS de cada cliente, para mostrarlo al día y avisar cuando queda poco. */
final class RefreshSmsBalancesCommand extends Command
{
    protected $signature = 'igr:sms:balances';

    protected $description = 'Lee el saldo de las cuentas de Twilio, Infobip y BulkGate y avisa cuando queda poco';

    public function handle(SmsBalance $balances, CurrentWorkspace $current): int
    {
        $ok = $failed = 0;
        ChannelAccount::withoutWorkspaceScope()->whereIn('provider', SmsBalance::PROVIDERS)->where('status', '!=', 'disconnected')
            ->lazyById(100)->each(function (ChannelAccount $account) use ($balances, $current, &$ok, &$failed): void {
                $workspace = Workspace::query()->find($account->workspace_id);
                if ($workspace === null) {
                    return;
                }
                try {
                    $current->run($workspace, fn (): bool => $balances->refresh($account)) ? $ok++ : $failed++;
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            });
        $this->line("Saldos al día: {$ok}; sin respuesta: {$failed}");

        return self::SUCCESS;
    }
}
