<?php

declare(strict_types=1);

namespace App\Domain\Notices\Support;

use App\Domain\Notices\Models\NoticePreference;
use App\Domain\Services\Leads\Models\LeadSeller;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Mis avisos» (lote 0.4.0, docs/avisos.md): qué avisos recibe cada persona del equipo y por dónde. Lo guardado en
 * `notice_preferences` se mezcla encima de lo de fábrica de su rol.
 *
 * - Grupos: `appointments` (cita nueva, movida, cancelada o confirmada por el cliente), `leads` (nuevo, caliente,
 *   calificado), `conversations` (te asignaron una conversación) y `connections` (una conexión vence o se cayó).
 * - Canales de cada grupo (`CHANNELS`): `in_app` (la campana), `email` (el correo de la plataforma), `push` (el
 *   navegador, si la plataforma tiene las llaves) y `whatsapp` (plantilla `team_alert` aprobada).
 * - `scope` (solo citas y leads): `all` = de todo el negocio (dueños y administradores), `mine` = solo lo asignado a
 *   la persona. Un rol que no es dueño ni administrador siempre recibe solo lo suyo.
 * - `preview` (solo chats, 0.77.0): «Mostrar el mensaje en el aviso» del celular; encendido de fábrica. Apagado, el aviso
 *   dice de quién es y qué pasó, sin lo que escribió el cliente.
 * - `daily_summary` (0.15.0): el resumen de cada mañana, por correo, celular o WhatsApp (Home\Morning\DailySummary): cómo
 *   fue ayer y los puntos de «Para hoy» (0.89.0). Llega a dueños y administradores; por correo, encendido de fábrica.
 *   `hour` es a qué hora de la mañana (de `FIRST_HOUR` a `LAST_HOUR`, en la zona del negocio) y `business_days`, si calla
 *   los fines de semana y los festivos.
 * - `cases` (0.91.0): los casos (`Cases\Support\CaseTeamNotices`). `all` no son todos los avisos de todos los casos: los que entran, los que se
 *   vencen y los que el cliente dice que no quedaron bien. Lo demás de un caso es de quien lo tiene.
 * - `campaigns` (0.94.0): te piden aprobar una campaña, y qué respondió la persona a la que se la pediste (`Approvals\Support\ApprovalNotices`).
 * - «Clientes de tu agencia» (`agency`, 0.87.0) no va aquí: es de la persona en su agencia y no de un negocio (`Agency\Alerts\AgencyNotices`).
 */
final class NoticePreferences
{
    public const GROUPS = ['appointments', 'leads', 'conversations', 'cases', 'campaigns', 'connections', 'daily_summary'];

    /** @var array<string, list<string>> canales que tiene cada grupo */
    public const CHANNELS = [
        'appointments' => ['in_app', 'email', 'push', 'whatsapp'],
        'leads' => ['in_app', 'push'],
        // Chats (0.9.0): te asignaron uno o la IA te pasó uno; el aviso del navegador de cada mensaje nuevo lo manda
        // la bandeja con estas mismas preferencias (InboxAlerts). WhatsApp y correo, para no perder un chat que espera.
        'conversations' => ['in_app', 'push', 'email', 'whatsapp'],
        'cases' => ['in_app', 'email', 'push', 'whatsapp'],
        'campaigns' => ['in_app', 'email', 'push', 'whatsapp'],
        'connections' => ['in_app'],
        'daily_summary' => ['email', 'push', 'whatsapp'],
    ];

    /** Las horas a las que puede llegar el resumen de la mañana, y la de fábrica (0.89.0). */
    public const FIRST_HOUR = 6;

    public const LAST_HOUR = 11;

    private const HOUR = 7;

    /** Grupos que pueden ser de todo el negocio o solo de lo asignado. */
    public const SCOPED = ['appointments', 'leads', 'conversations', 'cases'];

    /** @return array<string, array<string, bool|int|string>> */
    public static function defaults(?WorkspaceRole $role): array
    {
        $manager = self::manager($role);

        return [
            'appointments' => ['in_app' => true, 'email' => true, 'push' => true, 'whatsapp' => false, 'scope' => $manager ? 'all' : 'mine'],
            'leads' => ['in_app' => true, 'push' => false, 'scope' => $manager ? 'all' : 'mine'],
            // `all`: también los chats sin asignar (los mensajes nuevos y los que la IA pasa sin dueño).
            'conversations' => ['in_app' => true, 'push' => true, 'email' => false, 'whatsapp' => false, 'scope' => $manager ? 'all' : 'mine', 'preview' => true],
            // El correo, encendido: un plazo se vence aunque nadie haya entrado a la app.
            'cases' => ['in_app' => true, 'email' => true, 'push' => true, 'whatsapp' => false, 'scope' => $manager ? 'all' : 'mine'],
            // Lo mismo aquí (0.94.0): si nadie responde a tiempo, la campaña no sale.
            'campaigns' => ['in_app' => true, 'email' => true, 'push' => true, 'whatsapp' => false],
            'connections' => ['in_app' => $manager],
            'daily_summary' => ['email' => $manager, 'push' => false, 'whatsapp' => false, 'hour' => self::HOUR, 'business_days' => false],
        ];
    }

    /** ¿Dueño o administrador? (los únicos que reciben lo de todo el negocio y las conexiones). */
    public static function manager(?WorkspaceRole $role): bool
    {
        return $role === WorkspaceRole::Owner || $role === WorkspaceRole::Admin;
    }

    /**
     * Las preferencias de una persona: lo guardado encima de lo de su rol, solo con los canales de cada grupo.
     *
     * @return array<string, array<string, bool|int|string>>
     */
    public static function for(string $userId, ?WorkspaceRole $role, ?NoticePreference $saved = null): array
    {
        $saved ??= NoticePreference::query()->where('user_id', $userId)->first();

        return self::merge(self::defaults($role), (array) ($saved->settings ?? []), $role);
    }

    /**
     * @param  array<string, array<string, bool|int|string>>  $base
     * @param  array<mixed>  $values
     * @return array<string, array<string, bool|int|string>>
     */
    public static function merge(array $base, array $values, ?WorkspaceRole $role): array
    {
        foreach (self::GROUPS as $group) {
            $given = is_array($values[$group] ?? null) ? $values[$group] : [];
            foreach (self::CHANNELS[$group] as $channel) {
                if (array_key_exists($channel, $given)) {
                    $base[$group][$channel] = (bool) $given[$channel];
                }
            }
            if (isset($base[$group]['preview']) && array_key_exists('preview', $given)) {
                $base[$group]['preview'] = (bool) $given['preview'];
            }
            if ($group === 'daily_summary') {
                $base[$group]['hour'] = max(self::FIRST_HOUR, min(self::LAST_HOUR, (int) ($given['hour'] ?? $base[$group]['hour'])));
                $base[$group]['business_days'] = (bool) ($given['business_days'] ?? $base[$group]['business_days']);
            }
            if (in_array($group, self::SCOPED, true)) {
                $scope = $given['scope'] ?? $base[$group]['scope'];
                $base[$group]['scope'] = self::manager($role) && $scope === 'all' ? 'all' : 'mine';
            }
        }

        return $base;
    }

    /** El WhatsApp de la persona para los avisos: el suyo de «Mis avisos» o, si es vendedor, el de la ficha de vendedor. */
    public static function phone(string $userId, ?NoticePreference $saved = null): ?string
    {
        $saved ??= NoticePreference::query()->where('user_id', $userId)->first();
        $phone = $saved?->phone;
        if (is_string($phone) && trim($phone) !== '') {
            return trim($phone);
        }
        $seller = LeadSeller::query()->where('user_id', $userId)->where('active', true)->value('phone');

        return is_string($seller) && trim($seller) !== '' ? trim($seller) : null;
    }

    /**
     * Guarda «Mis avisos».
     *
     * @param  array<mixed>  $values
     */
    public static function save(Workspace $workspace, string $userId, ?WorkspaceRole $role, array $values, ?string $phone, bool $phoneGiven): NoticePreference
    {
        $row = NoticePreference::query()->firstOrNew(['user_id' => $userId], ['workspace_id' => $workspace->id]);
        $row->settings = self::merge(self::for($userId, $role, $row->exists ? $row : null), $values, $role);
        if ($phoneGiven) {
            $row->phone = $phone !== null && trim($phone) !== '' ? trim($phone) : null;
        }
        $row->save();

        return $row;
    }
}
