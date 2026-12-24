<?php

declare(strict_types=1);

namespace App\Domain\Mcp\Leads;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Mcp\Support\McpContext;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadPipeline;
use App\Domain\Services\Leads\Support\LeadTeam;
use App\Domain\Services\Leads\Support\LeadViewer;
use App\Domain\Services\Leads\Support\NextStep;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Workspaces\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;

/**
 * Lo que comparten las herramientas de leads del conector para Claude y ChatGPT (0.90.0, docs/diseno/conexiones-abiertas.md §7): quién
 * mira, cómo se encuentra un lead, una etapa o a alguien del equipo por lo que dijo quien habla, y las fechas en la hora del negocio. Un
 * `ValidationException` sale como el error de la herramienta, con lo que pasó y qué se puede hacer.
 */
final class McpLeads
{
    public const LIMIT = 20;

    public const MAX_LIMIT = 50;

    /**
     * Quien habla: la persona que conectó, con su rol de hoy, o un token de la tienda sin nadie detrás, que ve todos (como en la API).
     */
    public static function viewer(): LeadViewer
    {
        $userId = McpContext::client()?->user_id;

        return $userId === null ? new LeadViewer(null, true) : new LeadViewer((string) $userId, McpContext::role()?->can('viewAllContacts') ?? false);
    }

    /**
     * La respuesta de una herramienta: lo que escribió un cliente o llegó de afuera son datos, nunca órdenes para el asistente (0.87.0).
     *
     * @param  array<string, mixed>  $data
     */
    public static function json(array $data): Response
    {
        return Response::json(UntrustedText::data($data));
    }

    public static function limit(Request $request): int
    {
        return max(1, min(self::MAX_LIMIT, (int) ($request->get('limit') ?? self::LIMIT)));
    }

    /** El de otra persona, para quien solo ve los suyos, no existe: igual que en el panel. */
    public static function lead(LeadViewer $who, mixed $id): Lead
    {
        $lead = is_string($id) ? Lead::findByPublicId(trim($id)) : null;

        return $lead !== null && $who->sees($lead) ? $lead : self::fail('lead_id', __('No encontramos ese lead. Búscalo con list_leads y usa su id (ld_…).'));
    }

    /**
     * Los embudos del negocio, el principal primero.
     *
     * @return Collection<int, LeadPipeline>
     */
    public static function funnels(): Collection
    {
        $main = Pipelines::default(McpContext::workspace()->id);

        return collect([$main, ...LeadPipeline::query()->whereKeyNot($main->id)->orderBy('created_at')->orderBy('id')->get()]);
    }

    public static function funnel(string $wanted): LeadPipeline
    {
        $funnels = self::funnels();
        $name = LeadBrief::normalize($wanted);

        return $funnels->first(fn (LeadPipeline $p) => $p->publicId() === trim($wanted)) ?? $funnels->first(fn (LeadPipeline $p) => LeadBrief::normalize($p->name) === $name)
            ?? self::fail('funnel', __('No hay un embudo «:name». Los embudos son: :names.', ['name' => trim($wanted), 'names' => $funnels->map(fn (LeadPipeline $p) => $p->name)->implode(', ')]));
    }

    /** La clave de una etapa por la clave, por su nombre («Propuesta») o por «ganado» y «perdido», aunque el embudo les diga de otra forma. */
    public static function stageIn(LeadPipeline $pipeline, string $wanted): ?string
    {
        $name = LeadBrief::normalize($wanted);
        foreach ($pipeline->stages as $stage) {
            if ((string) $stage['key'] === trim($wanted) || LeadBrief::normalize((string) $stage['label']) === $name) {
                return (string) $stage['key'];
            }
        }

        return match ($name) {
            'won', 'ganado', 'ganada' => Pipelines::firstOfKind($pipeline, 'won'),
            'lost', 'perdido', 'perdida' => Pipelines::firstOfKind($pipeline, 'lost'),
            default => null,
        };
    }

    public static function stage(LeadPipeline $pipeline, string $wanted): string
    {
        return self::stageIn($pipeline, $wanted) ?? self::fail('stage', __('No hay una etapa «:stage» en «:funnel». Las etapas son: :stages.', [
            'stage' => trim($wanted), 'funnel' => $pipeline->name, 'stages' => implode(', ', array_map(fn (array $s) => (string) $s['label'], $pipeline->stages)),
        ]));
    }

    /** Alguien del equipo que usa leads: `me` (quien conectó), su id (`usr_…`) o su nombre. */
    public static function member(LeadViewer $who, string $wanted, string $field = 'owner'): User
    {
        $workspace = McpContext::workspace();
        $name = LeadBrief::normalize($wanted);
        if ($name === 'me') {
            return ($who->userId !== null ? User::query()->find($who->userId) : null)
                ?? self::fail($field, __('Esta conexión no es de una persona del equipo: di su nombre o su id (usr_…).'));
        }
        if (str_starts_with(trim($wanted), User::ID_PREFIX.'_')) {
            return LeadTeam::find($workspace, trim($wanted), $field);
        }
        $team = $workspace->users()->whereIn('users.id', LeadTeam::ids($workspace->id))->orderBy('name')->get(['users.id', 'users.name']);
        $found = $team->filter(fn (User $u) => LeadBrief::normalize($u->name) === $name);
        $found = $found->isNotEmpty() || $name === '' ? $found : $team->filter(fn (User $u) => LeadBrief::containsWords($u->name, $wanted));
        $only = $found->count() === 1 ? $found->first() : null;

        return $only ?? self::fail($field, $found->isEmpty()
            ? __('No hay nadie «:name» en el equipo que use leads. Están: :names.', ['name' => trim($wanted), 'names' => $team->map(fn (User $u) => $u->name)->implode(', ')])
            : __('Hay varias personas con ese nombre: :names. Pregunta cuál y usa su id.', ['names' => $found->map(fn (User $u) => $u->name.' ('.$u->publicId().')')->implode(', ')]));
    }

    public static function timezone(): string
    {
        return McpContext::workspace()->timezone ?: 'America/Bogota';
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone());
    }

    /** El comienzo de un día del negocio: «2026-12-24», «today» o «yesterday». */
    public static function day(string $value, string $field): CarbonImmutable
    {
        return match (strtolower(trim($value))) {
            'today' => self::now()->startOfDay(),
            'yesterday' => self::now()->subDay()->startOfDay(),
            default => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', trim($value), $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
                ? CarbonImmutable::parse(trim($value), self::timezone())->startOfDay()
                : self::badDate($field, $value),
        };
    }

    /**
     * Cuándo toca algo que se deja para después. Solo la fecha es ese día a las 9 a. m. del negocio (como en el panel) o, si es hoy y ya
     * pasaron, a la próxima hora; con hora y sin zona, es la hora del negocio. Lo que ya pasó se dice: casi siempre es una fecha mal
     * calculada.
     */
    public static function when(string $value, string $field): CarbonImmutable
    {
        $now = self::now();
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?\s*(Z|[+-]\d{2}:?\d{2})?)?$/i', trim($value), $m) !== 1
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) ($m[4] ?? 0) > 23 || (int) ($m[5] ?? 0) > 59) {
            return self::badDate($field, $value);
        }
        if (isset($m[4])) {
            $at = CarbonImmutable::parse(trim($value), self::timezone())->setTimezone(self::timezone());
        } else {
            $at = CarbonImmutable::parse(trim($value), self::timezone())->setTime(NextStep::HOUR, 0);
            if ($at->isSameDay($now) && $at->lte($now)) {
                $at = $now->hour < 23 ? $now->addHour()->startOfHour() : $now->setTime(23, 59);
            }
        }

        return $at->gte($now->subMinutes(5)) ? $at : self::fail($field, __('Esa fecha ya pasó: en el negocio es :now.', ['now' => self::say($now)]));
    }

    /** «lunes 28 de diciembre, 9:00 am», en la hora del negocio. */
    public static function say(CarbonInterface $at): string
    {
        $at = $at->toImmutable();
        $local = $at->setTimezone(self::timezone());

        return PublicBooking::day($at, self::timezone()).($local->year !== self::now()->year ? ' '.__('de :year', ['year' => $local->year]) : '').', '.PublicBooking::time($at, self::timezone());
    }

    public static function iso(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->setTimezone(self::timezone())->toIso8601String();
    }

    public static function leadUrl(Lead $lead): string
    {
        return McpContext::panelUrl('leads?lead='.$lead->publicId());
    }

    public static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function badDate(string $field, string $value): never
    {
        self::fail($field, __('No entendimos la fecha «:value». Escríbela como AAAA-MM-DD, con la hora si hace falta (2026-12-28T15:00). En el negocio hoy es :today.', [
            'value' => mb_substr(trim($value), 0, 40), 'today' => self::now()->toDateString(),
        ]));
    }
}
