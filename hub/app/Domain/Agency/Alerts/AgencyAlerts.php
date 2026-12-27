<?php

declare(strict_types=1);

namespace App\Domain\Agency\Alerts;

use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Connections\Support\ConnectionAlerts;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Sites\Alerts\SiteAlerts;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Lo que se le cae a un cliente también lo sabe su agencia (0.87.0, docs/diseno/agente-pregunta-equipo.md §9). Lo llaman
 * `ConnectionAlerts` y `SiteAlerts` cuando avisan al negocio: aquí solo se anota; quien mira si ya volvió y junta lo de todos los
 * clientes en un aviso es `AlertWatch`, cada minuto, y quien lo entrega, `DeliverAgencyAlerts`.
 *
 * - **Qué es una caída** (`FALLS`): un canal que se desconectó, no vuelve, no envía o Meta restringió; una dirección a la que dejaron de llegarle
 *   correos (0.96.0); otro asistente en el número; un
 *   acceso vencido; la clave de IA; los leads de anuncios; y la web que dejó de enviar datos o perdió el código. Lo que está por vencer, el poco saldo,
 *   una infracción sin castigo, el calendario de una persona, los cupones o una dirección nueva se quedan en el negocio.
 * - **Un correo y no uno por cliente:** quien es de la agencia suele ser además dueño de los clientes que creó. De esos recibe solo la
 *   versión que los junta, con el nombre de cada uno; de su propio negocio, el aviso de siempre (`AgencyPerson::follows`).
 * - **Nunca estorba:** si algo de esto falla, el negocio y su gente reciben el aviso como antes.
 */
final class AgencyAlerts
{
    /** Minutos que se espera antes de contarlo: por si vuelve solo o se cae algo más. */
    public const WAIT_MINUTES = 5;

    /** Entre un aviso y el siguiente a la misma agencia; lo que pase entretanto llega junto. */
    public const BETWEEN_MINUTES = 15;

    /** Días que se sigue algo que nadie arregla. */
    public const FOLLOW_DAYS = 90;

    /** Días que se guarda lo que ya terminó. */
    public const KEEP_DAYS = 90;

    /** @var array<string, string> el estado del aviso del negocio y de qué es */
    private const FALLS = [
        ConnectionAlerts::EXPIRED => AgencyAlert::CONNECTION,
        ConnectionAlerts::DISCONNECTED => AgencyAlert::CHANNEL,
        ConnectionAlerts::RECONNECTING => AgencyAlert::CHANNEL,
        ConnectionAlerts::PROBLEM => AgencyAlert::CHANNEL,
        ConnectionAlerts::MAIL_QUIET => AgencyAlert::CHANNEL,
        ConnectionAlerts::RESTRICTED => AgencyAlert::CHANNEL,
        ConnectionAlerts::OTHER_ASSISTANT => AgencyAlert::ASSISTANT,
        ConnectionAlerts::AI_KEY => AgencyAlert::AI,
        ConnectionAlerts::LEADS => AgencyAlert::LEADS,
        SiteAlerts::SILENT => AgencyAlert::SITE,
        SiteAlerts::LINE_GONE => AgencyAlert::SITE,
    ];

    /** @var array<string, string> */
    private const RISES = [
        ConnectionAlerts::PROBLEM_OK => AgencyAlert::CHANNEL,
        ConnectionAlerts::MAIL_BACK => AgencyAlert::CHANNEL,
        ConnectionAlerts::RESTRICTED_OK => AgencyAlert::CHANNEL,
        ConnectionAlerts::OTHER_ASSISTANT_OK => AgencyAlert::ASSISTANT,
        ConnectionAlerts::AI_KEY_OK => AgencyAlert::AI,
        SiteAlerts::BACK => AgencyAlert::SITE,
        SiteAlerts::LINE_BACK => AgencyAlert::SITE,
    ];

    /**
     * Lo que se le está avisando al negocio.
     *
     * @param  string  $subject  el ID público de lo que se cayó o volvió
     * @param  string  $path  a dónde lleva dentro del negocio
     * @return list<string> las personas (`users.id`) a las que les llega junto con lo de los demás clientes y no necesitan el correo suelto
     */
    public function record(Workspace $workspace, string $state, string $subject, string $provider, ?string $account, ?string $detail, string $path): array
    {
        $falls = isset(self::FALLS[$state]);
        $topic = self::FALLS[$state] ?? self::RISES[$state] ?? null;
        if ($topic === null) {
            return [];
        }
        try {
            $people = AgencyPeople::of((string) $workspace->account_id);
            if ($people === []) {
                return [];
            }
            if ($falls) {
                $this->open($workspace, $topic, $subject, $state, AlertWords::label($topic, $provider, $account), $detail, $path);
            } elseif (! self::known($workspace, $topic, $subject, $state)) {
                return []; // se cayó antes de que la agencia se enterara: que sepan que volvió por el correo de siempre
            }

            return PlatformMail::available()
                ? array_values(array_map(fn (AgencyPerson $p): string => $p->id, array_filter($people, fn (AgencyPerson $p): bool => $p->follows($workspace->id)))) : [];
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Lo que sigue caído de cada cliente: lo dice también la lista de clientes de la agencia (`AgencyOverview`), a donde lleva el aviso
     * cuando son varios. Una consulta para todos.
     *
     * @param  list<string>  $workspaceIds
     * @return array<string, list<AgencyAlert>> por ID del negocio, lo más viejo primero
     */
    public static function ongoing(array $workspaceIds): array
    {
        $out = [];
        foreach (AgencyAlert::withoutWorkspaceScope()->whereIn('workspace_id', $workspaceIds)->whereNull('closed_at')->orderBy('opened_at')->orderBy('id')->get() as $alert) {
            $out[$alert->workspace_id][] = $alert;
        }

        return $out;
    }

    private function open(Workspace $workspace, string $topic, string $subject, string $state, string $label, ?string $detail, string $path): void
    {
        $key = AgencyAlert::openKey($workspace->id, $topic, $subject);
        $values = ['state' => $state, 'label' => $label, 'detail' => $detail !== null ? mb_substr($detail, 0, 300) : null, 'path' => $path];
        $mine = fn () => AgencyAlert::withoutWorkspaceScope()->where('workspace_id', $workspace->id);
        // La que sigue abierta, o la que volvió hace un momento y todavía no se contó: es la misma caída.
        $alert = $mine()->where('open_key', $key)->first()
            ?? $mine()->where('topic', $topic)->where('subject', $subject)->whereNotNull('closed_at')->whereNotNull('tell_at')->orderByDesc('closed_at')->first();
        if ($alert === null) {
            try {
                AgencyAlert::query()->create($values + ['account_id' => $workspace->account_id, 'workspace_id' => $workspace->id, 'topic' => $topic, 'subject' => $subject,
                    'open_key' => $key, 'opened_at' => now(), 'tell_at' => now()->addMinutes(self::WAIT_MINUTES)]);
            } catch (UniqueConstraintViolationException) {
                // Dos avisos a la vez de lo mismo: ya quedó anotado.
            }

            return;
        }
        // Lo que tardaba en volver ahora pide hacer algo: se cuenta otra vez. Cualquier otro cambio de motivo solo actualiza el texto.
        $again = $alert->told_at !== null && $alert->state === ConnectionAlerts::RECONNECTING && $state !== ConnectionAlerts::RECONNECTING;
        $alert->forceFill($values + ['open_key' => $key]);
        if ($alert->closed_at !== null) {
            $alert->forceFill(['closed_at' => null, 'tell_at' => null]);
        }
        if ($again) {
            $alert->tell_at = now()->toImmutable()->addMinutes(self::WAIT_MINUTES);
        }
        $alert->save();
    }

    /** ¿La agencia sabe (o está por saber) que se había caído? */
    private static function known(Workspace $workspace, string $topic, string $subject, string $state): bool
    {
        return AgencyAlert::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('topic', $topic)
            // La restricción es de toda la cuenta de WhatsApp: puede avisar otro número que el de la caída.
            ->where(fn ($q) => $state === ConnectionAlerts::RESTRICTED_OK ? $q->where('state', ConnectionAlerts::RESTRICTED) : $q->where('subject', $subject))
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', now()->subDay()))->exists();
    }
}
