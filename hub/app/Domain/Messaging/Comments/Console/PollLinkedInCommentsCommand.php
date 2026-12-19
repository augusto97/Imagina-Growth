<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Console;

use App\Domain\Connections\Enums\ConnectionProvider;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Messaging\Comments\Actions\PollLinkedInComments;
use App\Domain\Messaging\Comments\Jobs\PollLinkedInCommentsJob;
use App\Domain\Messaging\Comments\Support\LinkedInPageAccount;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Console\WorkspaceOption;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Cada 5 minutos (0.66.0): pone al día la cuenta de la página de cada conexión de LinkedIn activa
 * (`LinkedInPageAccount::sync`: página elegida y permisos de comentarios) y encola la revisión de sus comentarios
 * (`PollLinkedInCommentsJob`). Desde la 0.69.7 se salta la página en pausa por el cupo de LinkedIn y la que se revisó
 * hace menos de `igr-connections.linkedin.comments_every_minutes`.
 */
final class PollLinkedInCommentsCommand extends Command
{
    protected $signature = 'igr:linkedin:comments {--workspace=* : ID público de un espacio de trabajo (ws_…); sin él, todos}';

    protected $description = 'Encola la revisión de los comentarios nuevos de las páginas de LinkedIn';

    public function handle(): int
    {
        $query = OAuthConnection::withoutWorkspaceScope()->where('provider', ConnectionProvider::LinkedIn->value)
            ->where('status', OAuthConnection::ACTIVE)->orderBy('id');
        if ((array) $this->option('workspace') !== []) {
            try {
                $query->whereIn('workspace_id', WorkspaceOption::resolve((array) $this->option('workspace'))->modelKeys());
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        $count = 0;
        foreach ($query->lazyById(100) as $connection) {
            $account = LinkedInPageAccount::sync($connection);
            if ($account !== null && self::due($account)) {
                PollLinkedInCommentsJob::dispatch($account->workspace_id, $account->id);
                $count++;
            }
        }
        $this->info("Páginas de LinkedIn en revisión: {$count}.");

        return self::SUCCESS;
    }

    /** Le toca revisión: no está en pausa y la última fue hace al menos el intervalo (con 30 s de margen). */
    public static function due(ChannelAccount $account): bool
    {
        if (PollLinkedInComments::paused($account)) {
            return false;
        }
        $minutes = max(5, (int) config('igr-connections.linkedin.comments_every_minutes', 5));
        $checked = $account->config['comments']['checked_at'] ?? null;
        $at = is_string($checked) ? strtotime($checked) : false;

        return $at === false || now()->getTimestamp() - $at >= $minutes * 60 - 30;
    }
}
