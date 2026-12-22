<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Channels\Data\BusinessAppMessage;
use App\Domain\Messaging\Coexistence\RecordBusinessAppEcho;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Un mensaje que salió de Instagram o Messenger mientras Imagina Growth le enviaba algo a la misma persona (0.77.0): se mira
 * otra vez cuando ese envío ya terminó. Si era el nuestro, no entra; si no, lo escribió el equipo (`RecordBusinessAppEcho`).
 * Lleva el texto, así que va cifrado en la cola. Repetirlo no duplica nada.
 */
final class RecordSocialEchoJob implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public string $workspaceIdValue, public string $accountId, public BusinessAppMessage $message, public bool $onlyExisting = false)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(RecordBusinessAppEcho $echoes): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        if ($account !== null && $account->receives()) {
            $echoes->handle($account, $this->message, $this->onlyExisting, waited: true);
        }
    }
}
