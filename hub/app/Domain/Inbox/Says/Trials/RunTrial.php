<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says\Trials;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\AiDeadline;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Corre una prueba de «Pruébala con tus chats» (0.93.0) en la cola `ai`: elige los mensajes, los lee por tandas y va guardando lo que encuentra.
 * No le escribe a nadie ni deja nada en los chats. Con el tiempo de la cola por terminar sigue en otro trabajo; si la persona empieza otra, esta
 * se detiene ahí.
 */
final class RunTrial implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que dura cada trabajo antes de pasarle lo que falta a otro. */
    private const TURN_SECONDS = 40;

    private const ASK_SECONDS = 25;

    /** Cuántas veces seguidas puede fallar la IA un momento. */
    private const RETRIES = 2;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public string $workspaceIdValue, public string $trialId, public int $fails = 0)
    {
        $this->onQueue('ai');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(AskTrial $ask): void
    {
        $trial = Trial::find($this->workspaceIdValue, $this->trialId);
        if ($trial === null || $trial->status !== Trial::RUNNING) {
            return;
        }
        $ends = microtime(true) + self::TURN_SECONDS;
        if ($trial->total === 0) {
            $this->choose($trial, $ask);
        }
        while ($trial->left !== []) {
            if (! $trial->isCurrent()) {
                $trial->end(Trial::REPLACED);

                return;
            }
            if (microtime(true) > $ends) {
                self::dispatch($this->workspaceIdValue, $this->trialId);

                return;
            }
            try {
                $this->read($trial, $ask);
            } catch (AiUnavailable $e) {
                if ($e->passing() && $this->fails < self::RETRIES) {
                    self::dispatch($this->workspaceIdValue, $this->trialId, $this->fails + 1)->delay(now()->addSeconds(4));

                    return;
                }
                $this->fail($trial, $e->reason);

                return;
            }
        }
        $trial->end(Trial::DONE);
    }

    /** Se cayó el trabajo: la pantalla no se queda esperando. */
    public function failed(?Throwable $e): void
    {
        $trial = Trial::find($this->workspaceIdValue, $this->trialId);
        if ($trial !== null && $trial->status === Trial::RUNNING) {
            $this->fail($trial, 'provider');
        }
    }

    private function choose(Trial $trial, AskTrial $ask): void
    {
        $groups = TrialSample::groups();
        $ways = [$trial->phrase];
        if (count($groups) > TrialSample::LIMIT) {
            try {
                $ways = [...$ways, ...AiDeadline::within(self::ASK_SECONDS, fn (): array => $ask->ways($trial->workspaceId, $trial->phrase))];
            } catch (AiUnavailable) {
                // Sin otras formas de decirlo se busca con las palabras de la idea; si la IA no está, lo dice la primera lectura.
            }
        }
        $trial->left = TrialSample::pick($groups, $ways);
        $trial->found = count($groups);
        $trial->total = count($trial->left);
        $trial->save();
    }

    private function read(Trial $trial, AskTrial $ask): void
    {
        $next = array_slice($trial->left, 0, AskTrial::BATCH);
        $texts = TrialSample::texts(array_merge(...array_column($next, 'ids')));
        $groups = array_map(fn (array $g): array => array_values(array_map(fn (string $id): array => ['id' => $id, 'text' => $texts[$id]], array_filter($g['ids'], fn (string $id): bool => isset($texts[$id])))), $next);
        $groups = array_slice($groups, 0, AskTrial::fits($groups));
        $next = array_slice($next, 0, count($groups));
        $people = Contact::query()->whereIn('id', array_values(array_unique(array_column($next, 'contact'))))->get(['id', 'workspace_id', 'first_name', 'last_name'])->keyBy('id');
        $said = AiDeadline::within(self::ASK_SECONDS, fn (): array => $ask->handle($trial->workspaceId, $trial->phrase, $groups, array_map(fn (array $g): ?Contact => $people->get($g['contact']), $next)));
        foreach ($groups as $i => $items) {
            if (isset($said[$i])) {
                $trial->yes[] = $said[$i];
            } elseif ($items !== []) {
                $trial->no[] = $items[count($items) - 1]['id'];
            }
        }
        $trial->left = array_slice($trial->left, count($groups));
        $trial->read += count($groups);
        $this->fails = 0;
        $trial->save();
    }

    private function fail(Trial $trial, string $reason): void
    {
        $workspace = $trial->read === 0 ? Workspace::query()->find($trial->workspaceId) : null;
        if ($workspace !== null) {
            Trial::giveBack($workspace);
        }
        $trial->end(Trial::FAILED, $reason);
    }
}
