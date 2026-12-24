<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Http;

use App\Domain\Inbox\Says\Models\MessageCondition;
use App\Domain\Inbox\Says\Phrase;
use App\Domain\Inbox\Says\PhraseList;
use App\Domain\Inbox\Says\SaysAi;
use App\Domain\Inbox\Says\SaysCost;
use App\Domain\Inbox\Says\SensitiveIdea;
use App\Domain\Inbox\Says\Trials\AskTrial;
use App\Domain\Inbox\Says\Trials\RunTrial;
use App\Domain\Inbox\Says\Trials\Trial;
use App\Domain\Inbox\Says\Trials\TrialSample;
use App\Domain\Inbox\Says\Trials\TrialView;
use App\Domain\Workspaces\Models\User;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** «Si el cliente dice…» (0.93.0): las ideas en uso, lo que cuesta y «Pruébala con tus chats». Dentro de /api/w/{workspace}. */
final class SaysController
{
    /** Lo que tarda cada pregunta de una prueba, para decir cuánto falta antes de empezar. */
    private const SECONDS_EACH = 3;

    public function __construct(private readonly CurrentWorkspace $current) {}

    /** GET says: las ideas del negocio y dónde se usan, cómo está la IA y cuánto gasta. */
    public function index(PhraseList $list, SaysAi $ai, SaysCost $cost): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $workspace = $this->current->get();
        $ideas = [];
        foreach ($list->uses($workspace->id) as $use) {
            $idea = $ideas[$use->key] ?? ['phrase' => $use->phrase, 'uses' => []];
            $idea['uses'][$use->kind.':'.$use->path] = ['kind' => $use->kind, 'name' => $use->name, 'path' => $use->path];
            $ideas[$use->key] = $idea;
        }
        $rows = $ideas === [] ? collect() : MessageCondition::query()->whereIn('phrase_key', array_keys($ideas))->get()->keyBy('phrase_key');
        $spend = $cost->of($workspace, max(1, count($ideas)));
        // La mitad de los del mes es más o menos lo de dos semanas.
        $sample = min(TrialSample::LIMIT, max(AskTrial::BATCH, (int) ceil($spend['messages'] / 2)));

        return response()->json([
            'max' => PhraseList::MAX,
            'ideas' => array_map(function (int|string $key, array $idea) use ($rows): array {
                $row = $rows->get((string) $key);

                return ['phrase' => $idea['phrase'], 'uses' => array_values($idea['uses']), 'hits' => (int) ($row->hits ?? 0), 'last_hit_at' => $row?->last_hit_at?->toIso8601String(),
                    'blocked' => is_string($row?->blocked) ? SensitiveIdea::message($row->blocked) : null];
            }, array_keys($ideas), array_values($ideas)),
            'ai' => $ai->problem($workspace->id),
            'cost' => $spend,
            'trial' => [
                'left' => Trial::left($workspace), 'days' => TrialSample::DAYS,
                'seconds' => max(5, (int) ceil($sample / AskTrial::BATCH) * self::SECONDS_EACH), 'cost' => $cost->trial($workspace, $sample, AskTrial::BATCH),
            ],
        ]);
    }

    /** POST says/trials {phrase}: empieza a probarla con lo que escribieron los clientes en dos semanas. No le escribe a nadie. */
    public function try(Request $request, PhraseList $list, SaysAi $ai): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $workspace = $this->current->get();
        $data = $request->validate(['phrase' => ['present', 'nullable', 'string', 'max:500']]);
        $phrase = Phrase::clean($data['phrase']);
        $problem = $list->problem($workspace->id, $phrase);
        if ($problem !== null) {
            throw ValidationException::withMessages(['phrase' => $problem]);
        }
        $down = $ai->problem($workspace->id);
        if ($down !== null && $down['stops']) {
            return response()->json(['message' => __('Para probarla hace falta la IA.').' '.$down['message'], 'reason' => $down['reason'], 'action' => $down['action']], 503);
        }
        if (! Trial::take($workspace)) {
            throw ValidationException::withMessages(['phrase' => __('Ya hiciste las :max pruebas de hoy. Mañana puedes seguir; mientras tanto puedes usarla igual.', ['max' => Trial::PER_DAY])]);
        }
        /** @var User $user */
        $user = $request->user();
        $trial = Trial::start($workspace->id, $phrase, $user->id);
        RunTrial::dispatch($workspace->id, $trial->id);

        return response()->json(TrialView::of(Trial::find($workspace->id, $trial->id) ?? $trial), 201);
    }

    /** GET says/trials/{trial}: por dónde va. */
    public function trial(string $trial): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $found = Trial::find($this->current->id(), $trial) ?? abort(404, (string) __('Esa prueba ya no está: haz otra.'));

        return response()->json(TrialView::of($found) + ['left' => Trial::left($this->current->get())]);
    }
}
