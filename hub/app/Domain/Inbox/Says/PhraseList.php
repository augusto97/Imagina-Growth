<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

use App\Domain\Inbox\Says\Jobs\CheckIdeaJob;
use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Las frases que un negocio tiene en uso (0.93.0, docs/diseno/reglas-y-ritmo.md §3): hasta diez, contando las automatizaciones encendidas y el
 * reparto. La misma en dos lugares es una. Con ninguna, un mensaje que entra cuesta leer una clave de Redis: no se encola nada ni se llama a la IA.
 */
final class PhraseList
{
    public const MAX = 10;

    private const SECONDS = 3600;

    /** @param iterable<PhraseUser> $users */
    public function __construct(private readonly iterable $users, private readonly CurrentWorkspace $current) {}

    /**
     * Las que se le preguntan a la IA: `phrase_key` → frase.
     *
     * @return array<string, string>
     */
    public function inUse(string $workspaceId): array
    {
        /** @var array<string, string> */
        return Cache::remember(self::cacheKey($workspaceId), self::SECONDS, fn (): array => $this->read($workspaceId));
    }

    /** @return list<PhraseUse> */
    public function uses(string $workspaceId): array
    {
        $workspace = Workspace::query()->find($workspaceId);
        if ($workspace === null) {
            return [];
        }

        return $this->current->run($workspace, function () use ($workspaceId): array {
            $out = [];
            foreach ($this->users as $user) {
                array_push($out, ...$user->phrases($workspaceId));
            }

            return $out;
        });
    }

    /**
     * Algo que usa frases cambió: pone al día la lista y las filas de `message_conditions`, y manda a revisar las nuevas. Dentro de una
     * transacción espera a que termine.
     */
    public function sync(string $workspaceId): void
    {
        DB::afterCommit(function () use ($workspaceId): void {
            $phrases = [];
            foreach ($this->uses($workspaceId) as $use) {
                $phrases[$use->key] ??= $use->phrase;
            }
            $known = MessageCondition::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('phrase_key', array_keys($phrases))->get()->keyBy('phrase_key');
            foreach ($phrases as $key => $phrase) {
                $row = $known->get($key) ?? MessageCondition::withoutWorkspaceScope()->firstOrCreate(['workspace_id' => $workspaceId, 'phrase_key' => $key], ['phrase' => $phrase]);
                if ($row->phrase !== $phrase) {
                    $row->forceFill(['phrase' => $phrase])->save();
                }
                if ($row->checked_at === null && $row->blocked === null) {
                    CheckIdeaJob::dispatch($workspaceId, $row->id);
                }
            }
            $this->forget($workspaceId);
        });
    }

    /** Por qué no se puede usar esa idea, en palabras (`Phrase::problem`), también si la IA ya vio que era delicada (`CheckIdea`). null si sirve. */
    public function problem(string $workspaceId, string $phrase): ?string
    {
        $problem = Phrase::problem($phrase);
        if ($problem !== null) {
            return $problem;
        }
        $blocked = MessageCondition::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->where('phrase_key', Phrase::key($phrase))->value('blocked');

        return is_string($blocked) ? SensitiveIdea::message($blocked) : null;
    }

    public function forget(string $workspaceId): void
    {
        Cache::forget(self::cacheKey($workspaceId));
    }

    /**
     * ¿Caben estas frases? null si sí; si no, por qué, en palabras.
     *
     * @param  list<string>  $phrases  las que va a usar
     * @param  string  $owner  quién las va a usar (`PhraseUse::$owner`): las que ya tenía se reemplazan
     */
    public function full(string $workspaceId, array $phrases, string $owner): ?string
    {
        if ($phrases === []) {
            return null;
        }
        $keys = array_map(Phrase::key(...), $phrases);
        foreach ($this->uses($workspaceId) as $use) {
            if ($use->owner !== $owner) {
                $keys[] = $use->key;
            }
        }

        return count(array_unique($keys)) <= self::MAX ? null
            : (string) __('Tu negocio puede tener :max ideas de «Si el cliente dice…» en uso, contando automatizaciones y reparto. Quita una o apaga la automatización que la usa.', ['max' => self::MAX]);
    }

    /** @return array<string, string> */
    private function read(string $workspaceId): array
    {
        $phrases = [];
        foreach ($this->uses($workspaceId) as $use) {
            $phrases[$use->key] ??= $use->phrase;
        }
        if ($phrases === []) {
            return [];
        }
        $blocked = MessageCondition::withoutWorkspaceScope()->where('workspace_id', $workspaceId)->whereIn('phrase_key', array_keys($phrases))->whereNotNull('blocked')->pluck('phrase_key')->all();

        return array_slice(array_diff_key($phrases, array_flip($blocked)), 0, self::MAX, true);
    }

    private static function cacheKey(string $workspaceId): string
    {
        return RedisKey::for($workspaceId, 'says:phrases');
    }
}
