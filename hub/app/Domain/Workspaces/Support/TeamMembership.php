<?php

declare(strict_types=1);

namespace App\Domain\Workspaces\Support;

use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ¿Sigue en el equipo? (0.75.0) **La** pregunta que hace todo envío a alguien del equipo antes de salir: quien salió del
 * negocio no recibe nada de sus clientes aunque un trabajo en cola, una ficha vieja o una lista escrita a mano lo nombre.
 */
final class TeamMembership
{
    public static function has(string $workspaceId, ?string $userId): bool
    {
        return $userId !== null && $userId !== ''
            && DB::table('workspace_user')->where('workspace_id', $workspaceId)->where('user_id', $userId)->exists();
    }

    /**
     * Los destinos escritos a mano (un flujo, los avisos de la encuesta) sin los de quien salió del equipo: su correo, o el
     * WhatsApp de su ficha de vendedor o de «Mis avisos». También el correo de quien entraba por la agencia y ya no (0.87.0).
     * Alguien que nunca fue del equipo (un contador, un socio) se queda. Corre con el espacio de trabajo activo.
     *
     * @param  list<string>  $recipients  correos o teléfonos
     * @return list<string>
     */
    public static function withoutFormer(string $workspaceId, array $recipients): array
    {
        $emails = array_values(array_filter(array_map(fn (string $r) => mb_strtolower(trim($r)), $recipients), fn (string $r) => str_contains($r, '@')));
        $members = DB::table('workspace_user')->where('workspace_id', $workspaceId)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        $gone = [];
        if ($emails !== []) {
            foreach (User::query()->whereIn('email', $emails)->whereNotIn('id', $members)->get(['id', 'email']) as $user) {
                if (DB::table('audit_logs')->where('workspace_id', $workspaceId)->whereIn('action', ['member.removed', 'member.left'])->where('subject_id', $user->id)->exists()
                    || self::leftAgency($workspaceId, $user->id)) {
                    $gone[mb_strtolower((string) $user->email)] = true;
                }
            }
        }
        if (count($emails) < count($recipients)) {
            $phones = [...LeadSeller::query()->whereNotIn('user_id', $members)->get(['phone'])->pluck('phone')->all(),
                ...NoticePreference::query()->whereNotIn('user_id', $members)->get(['phone'])->pluck('phone')->all()];
            foreach ($phones as $phone) {
                $digits = self::digits((string) $phone);
                if ($digits !== '') {
                    $gone[$digits] = true;
                }
            }
        }

        return array_values(array_filter($recipients, fn (string $r) => ! isset($gone[str_contains($r, '@') ? mb_strtolower(trim($r)) : self::digits($r)])));
    }

    /** ¿Entraba al negocio por su agencia y le quitaron el acceso? (`ChangeAgencyTeam`) */
    private static function leftAgency(string $workspaceId, string $userId): bool
    {
        $accountId = (string) DB::table('workspaces')->where('id', $workspaceId)->value('account_id');

        return DB::table('audit_logs')->where('account_id', $accountId)->where('action', 'account.member_removed')->where('subject_id', $userId)->exists()
            && ! DB::table('account_user')->where('account_id', $accountId)->where('user_id', $userId)->exists();
    }

    private static function digits(string $phone): string
    {
        return (string) preg_replace('/\D+/', '', $phone);
    }
}
