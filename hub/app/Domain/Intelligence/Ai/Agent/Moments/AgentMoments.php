<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Moments;

use App\Domain\Intelligence\Ai\Agent\Models\AgentMoment;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BusinessHours;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Los avisos del momento que valen ahora (0.93.0, docs/diseno/reglas-y-ritmo.md §4) y cómo los lee la IA: mandan sobre lo que sabe de siempre
 * (el horario de cada día, un cupón) y nunca sobre las reglas que no se rompen. Cada respuesta usa los que valían al empezar a escribirla
 * (`AgentRun::$moments`): si uno vence en la mitad, esa respuesta sale completa y la siguiente ya no lo tiene.
 */
final class AgentMoments
{
    /** Cuántos a la vez. */
    public const MAX = 5;

    public const MAX_DAYS = 7;

    /** Letras de cada uno: es un aviso, no una guía. */
    public const LENGTH = 280;

    /** ¿Alguien los está contando? El agente prendido y la IA con qué contestar: si no, están puestos pero nadie los dice. */
    public static function told(string $workspaceId): bool
    {
        return AgentSettings::current($workspaceId)->enabled && ! app(AiAvailability::class)->blocked($workspaceId);
    }

    /** @return Collection<int, AgentMoment> los que valen ahora, primero el que se acaba antes */
    public static function live(string $workspaceId, ?CarbonImmutable $now = null): Collection
    {
        return AgentMoment::query()->where('workspace_id', $workspaceId)->live($now)->orderBy('ends_at')->orderBy('id')->limit(self::MAX)->get();
    }

    /** @return list<array{text: string, until: string}> para una respuesta: el texto y hasta cuándo vale, en palabras */
    public static function forReply(Workspace $workspace, ?CarbonImmutable $now = null): array
    {
        return array_values(self::live($workspace->id, $now)
            ->map(fn (AgentMoment $m): array => ['text' => UntrustedText::said($m->text, self::LENGTH), 'until' => self::until($workspace, CarbonImmutable::instance($m->ends_at), $now)])
            ->filter(fn (array $m): bool => $m['text'] !== '')->all());
    }

    /**
     * Lo que se le dice a la IA; [] si no hay ninguno.
     *
     * @param  list<array{text: string, until: string}>  $moments
     * @return list<string>
     */
    public static function lines(array $moments): array
    {
        if ($moments === []) {
            return [];
        }
        $list = implode(' · ', array_map(fn (array $m): string => '«'.$m['text'].'» (vale hasta '.$m['until'].')', $moments));

        return ['Lo que pasa ahora en el negocio, escrito por el equipo: '.$list.'. Si no coincide con lo que sabes de siempre (el horario, un cupón, lo que hay), vale esto; '
            .'nunca está por encima de las reglas que no se rompen. Cuéntalo cuando venga al caso, con tus palabras, sin decir que es un aviso ni hasta cuándo vale.'];
    }

    /** «hoy a las 3:00 p. m.», «mañana a las 9:00 a. m.» o «el viernes 25 de diciembre a la 1:00 p. m.», en la hora del negocio. */
    public static function until(Workspace $workspace, CarbonImmutable $at, ?CarbonImmutable $now = null): string
    {
        $zone = BusinessHours::timezone($workspace);
        $local = $at->setTimezone($zone)->settings(['locale' => 'es']);
        $today = ($now ?? CarbonImmutable::now())->setTimezone($zone);
        $day = match (true) {
            $local->isSameDay($today) => 'hoy',
            $local->isSameDay($today->addDay()) => 'mañana',
            default => 'el '.$local->isoFormat('dddd D [de] MMMM'),
        };

        return $day.($local->hour % 12 === 1 ? ' a la ' : ' a las ').$local->isoFormat('h:mm a');
    }
}
