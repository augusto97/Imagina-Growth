<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Actions;

use App\Domain\HelpPage\Models\HelpFeedback;
use App\Domain\HelpPage\Support\HelpCache;
use App\Domain\HelpPage\Support\HelpSearch;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Knowledge\Actions\RecordKnowledgeGap;
use App\Domain\Knowledge\Support\KnowledgeText;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lo que la gente buscó y no encontró en la página de ayuda, y si cada respuesta le sirvió (0.91.0). Se suma por día y **no guarda nada de la
 * persona**: el texto va sin correos ni teléfonos, y quién fue solo sirve para contar una vez al día (una clave que se vence, nunca la IP).
 *
 * También queda en «Lo que le falta saber» del agente, sin llenarla de ruido: ni lo que el agente ya sabe y no está a la vista, ni una palabra
 * suelta que buscó una sola persona, y hasta `GAPS_PER_DAY` al día. Corre dentro del contexto del espacio de trabajo.
 */
final class RecordHelpFeedback
{
    /** Búsquedas distintas que se anotan en un día. */
    public const ROWS_PER_DAY = 200;

    /** Las que pasan a «Lo que le falta saber» en un día. */
    public const GAPS_PER_DAY = 20;

    public const TEXT_MAX = 200;

    public function __construct(private readonly RecordKnowledgeGap $gaps) {}

    /** Buscó y no encontró nada. `$who`: la clave de quien lo hizo (`ClientIp::key`). */
    public function missed(Workspace $workspace, string $query, string $who): void
    {
        $text = self::clean($query);
        if ($text === null || ! $this->first($workspace, $who, 'search:'.self::hash($text))) {
            return;
        }
        $this->add($workspace, HelpFeedback::SEARCH, '', $text);
        if (HelpSearch::covers(HelpCache::known($workspace), $text) === null) {
            $this->gap($workspace, $text);
        }
    }

    /** «¿Te sirvió?»: con un «No», también lo que buscaba. */
    public function voted(Workspace $workspace, string $ref, bool $helped, ?string $query, string $who): void
    {
        if (! $this->first($workspace, $who, 'vote:'.$ref)) {
            return;
        }
        $text = $helped ? null : self::clean((string) $query);
        $this->add($workspace, $helped ? HelpFeedback::YES : HelpFeedback::NO, $ref, $text);
        if ($text !== null) {
            $this->gap($workspace, $text);
        }
    }

    /** Lo que le faltó, en sus palabras, después de decir que no le sirvió. Devuelve false si no había nada que anotar. */
    public function wanted(Workspace $workspace, string $ref, string $wanted, string $who): bool
    {
        $text = self::clean($wanted);
        if ($text === null) {
            return false;
        }
        if ($this->first($workspace, $who, 'wanted:'.$ref)) {
            // El «No» ya se contó: aquí solo queda qué le faltó.
            $this->add($workspace, HelpFeedback::NO, $ref, $text, 0);
            $this->gap($workspace, $text);
        }

        return true;
    }

    /** Lo que se puede anotar: sin correos ni teléfonos, y que diga algo. null si no. */
    public static function clean(string $query): ?string
    {
        $text = Str::squish((string) PiiScrubber::scrub(mb_scrub($query)));
        $rest = str_replace(['[correo]', '[teléfono]'], ' ', $text);
        if (preg_match('~https?://|www\.|[<>{}]~i', $rest) === 1 || preg_match('/\S{41,}/u', $rest) === 1) {
            return null; // una dirección o un código: no es una pregunta
        }
        $says = array_filter(KnowledgeText::terms($rest), fn ($term): bool => preg_match('/[a-z]{3,}/', (string) $term) === 1);

        return $says === [] ? null : mb_substr($text, 0, self::TEXT_MAX);
    }

    /** «cambio de talla», «cambios de tallas» y «talla cambio» son la misma. */
    public static function hash(string $text): string
    {
        $terms = array_map(strval(...), KnowledgeText::terms($text));
        sort($terms);

        return sha1(implode(' ', $terms));
    }

    /** Una vez al día por persona: recargar la página no suma. */
    private function first(Workspace $workspace, string $who, string $what): bool
    {
        try {
            return Cache::add('igr:help-once:'.$workspace->id.':'.sha1($who.'|'.$what), 1, now()->addDay());
        } catch (Throwable) {
            return true;
        }
    }

    private function add(Workspace $workspace, string $kind, string $ref, ?string $text, int $times = 1): void
    {
        $day = now($workspace->timezone ?: 'America/Bogota')->toDateString();
        $hash = $text !== null ? self::hash($text) : '';
        $row = ['workspace_id' => $workspace->id, 'day' => $day, 'kind' => $kind, 'ref' => $ref, 'query_hash' => $hash];
        if (! HelpFeedback::query()->where($row)->exists() && HelpFeedback::query()->where(['workspace_id' => $workspace->id, 'day' => $day, 'kind' => $kind])->count() >= self::ROWS_PER_DAY) {
            return;
        }
        // La que ya quitaron de la lista sigue quitada.
        $done = $kind === HelpFeedback::SEARCH ? HelpFeedback::query()->where('kind', $kind)->where('query_hash', $hash)->whereNotNull('done_at')->max('done_at') : null;
        HelpFeedback::query()->upsert([$row + ['query' => $text !== null ? Crypt::encryptString($text) : null, 'times' => $times, 'last_at' => now(), 'done_at' => $done]],
            ['workspace_id', 'day', 'kind', 'ref', 'query_hash'], ['times' => DB::raw('times + values(times)'), 'last_at']);
    }

    private function gap(Workspace $workspace, string $text): void
    {
        $alone = count(KnowledgeText::terms($text)) < 2;
        if ($alone && (int) HelpFeedback::query()->where('query_hash', self::hash($text))->sum('times') < 2) {
            return; // una palabra suelta: cuando la busque otra persona
        }
        $key = 'igr:help-gaps:'.$workspace->id;
        if (! RateLimiter::tooManyAttempts($key, self::GAPS_PER_DAY)) {
            RateLimiter::hit($key, 86400);
            $this->gaps->handle($workspace->id, $text);
        }
    }
}
