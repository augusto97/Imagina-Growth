<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Actions;

use App\Domain\Platform\Support\CurrentImpersonation;
use App\Domain\Workspaces\Support\AuditSubjects;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Registra una acción en audit_logs. Los cambios se guardan enmascarados (menos cómo se llama una cosa del negocio:
 * `AuditSubjects::masked`, 0.84.0) y la IP solo como hash (CLAUDE.md §3.9). Desde la 0.68.0, `impersonator_id` dice quién de la plataforma lo hizo desde la
 * cuenta de otra persona (`CurrentImpersonation`).
 */
final class RecordAuditLog
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public function handle(
        string $action,
        ?Model $subject = null,
        array $changes = [],
        ?string $workspaceId = null,
        ?string $accountId = null,
        ?string $userId = null,
    ): void {
        $request = app()->runningInConsole() ? null : request();
        $ip = $request?->ip();
        $masked = AuditSubjects::masked($subject, $changes);

        DB::table('audit_logs')->insert([
            'workspace_id' => $workspaceId,
            'account_id' => $accountId,
            'user_id' => $userId ?? auth()->id(),
            // 0.68.0: como otra persona («Entrar como esta persona»), quién entró de verdad.
            'impersonator_id' => CurrentImpersonation::impersonatorId(),
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey() !== null ? (string) $subject->getKey() : null,
            'changes' => $masked === [] ? null : json_encode($masked, JSON_UNESCAPED_UNICODE),
            'ip_hash' => $ip ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
            'created_at' => now(),
        ]);
    }
}
