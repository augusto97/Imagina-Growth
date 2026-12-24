<?php

use App\Domain\Inbox\Actions\HeldSends;
use App\Domain\Inbox\Actions\SendInboxMessage;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Contracts\InboundClassifier;
use App\Domain\Inbox\Models\HeldSend;
use App\Domain\Inbox\Models\QuickReply;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\HeuristicInboundClassifier;
use App\Domain\Messaging\Jobs\SendMessageJob;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;
use Tests\Support\RealProcesses;

/*
 * «Deshacer un envío» (0.88.0, `HeldSends`) con procesos de verdad: la pantalla, el trabajo, el comando y otra pestaña lo sueltan a la vez,
 * se deshace en el mismo instante en que sale o en que llega, y el proceso que lo está mandando se cae en cualquier punto. Lo que se
 * prueba es siempre lo mismo: sale una vez o ninguna, nunca dos; si a la persona se le dijo «deshecho», ninguna; y nada se queda sin salir.
 */
uses(MessagingFixtures::class, RealProcesses::class);

beforeEach(function () {
    $this->rememberTables();
    $this->setUpMessaging();
    app()->instance(InboundClassifier::class, new HeuristicInboundClassifier);
    FakePushNotifier::install();
    // Lo que recibió Meta de todos los procesos.
    $this->log = sys_get_temp_dir().'/igr-held-'.bin2hex(random_bytes(6));
    touch($this->log);
    $log = $this->log;
    Http::fake(['graph.test/*' => function (HttpRequest $r) use ($log) {
        file_put_contents($log, json_encode($r['text']['body'] ?? $r['type'] ?? '')."\n", FILE_APPEND | LOCK_EX);
        usleep(random_int(0, 2000));

        return Http::response(['messages' => [['id' => 'wamid.OUT'.bin2hex(random_bytes(6))]]]);
    }]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'status' => 'open',
        'opened_at' => now()->subMinutes(5), 'ai_mode' => 'off', 'window_expires_at' => now()->addHours(20), 'last_inbound_at' => now()->subMinute(), 'awaiting_since' => now()->subMinute(), 'unread_count' => 1]));
    ($this->in)(function () {
        (new Message)->forceFill([
            'workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id, 'conversation_id' => $this->chat->id,
            'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.IN1', 'direction' => 'in', 'kind' => 'service',
            'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => '¿Tienen cita mañana?'], 'created_at' => now()->subMinute(),
        ])->save();
    });
    $this->shareWithProcesses();
    $this->fresh = fn (): Conversation => Conversation::query()->findOrFail($this->chat->id);
    /** @param list<string> $texts */
    $this->items = fn (array $texts): array => array_map(fn (string $t): array => ['type' => 'text', 'client_id' => (string) Str::uuid(), 'text' => $t], $texts);
    $this->hold = fn (array $items) => ($this->in)(fn () => app(HeldSends::class)->hold(($this->fresh)(), $this->owner->id, $items[0]['client_id'], 5, $items));
    // Lo que hace cada quien en su proceso.
    $this->screen = fn (array $items): Closure => fn () => ($this->in)(fn () => app(HeldSends::class)->release(HeldSends::find($items[0]['client_id'], $this->owner->id), $this->owner->id)->status);
    $this->job = fn (array $items): Closure => fn () => ($this->in)(fn () => app(HeldSends::class)->releaseDue(HeldSends::find($items[0]['client_id'], $this->owner->id)->id)?->status);
    $this->undoing = fn (array $items): Closure => fn () => ($this->in)(fn () => app(HeldSends::class)->undo($items[0]['client_id'], $this->owner->id, ($this->fresh)())?->status);
    $this->sweep = fn (): Closure => fn () => Artisan::call('igr:inbox:held');
    $this->due = fn () => DB::table('inbox_held_sends')->update(['release_at' => now()->subSeconds(20)]);
    $this->sent = fn (): array => array_map(fn (string $l): string => (string) json_decode($l), array_filter(explode("\n", (string) file_get_contents($this->log))));
    // Los que cedieron el turno en la fila: la cola de las pruebas corre al momento y no repite.
    $this->queue = fn () => ($this->in)(function () {
        foreach (Message::query()->where('direction', 'out')->where('status', 'queued')->orderBy('queued_at')->orderBy('id')->get() as $m) {
            SendMessageJob::dispatchSync($m->workspace_id, $m->id);
        }
    });
    // Lo que un proceso dejó a medias, cuando vence su alquiler.
    $this->finish = function () {
        DB::table('inbox_held_sends')->where('status', 'releasing')->update(['locked_until' => now()->subSecond()]);
        ($this->due)();
        Cache::lock('igr-held:'.$this->chat->id)->forceRelease();
        ($this->sweep)()();
        ($this->queue)();
    };
    $this->outs = fn () => ($this->in)(fn () => Message::query()->where('conversation_id', $this->chat->id)->where('direction', 'out')->orderBy('queued_at')->orderBy('id')->get());
});

afterEach(function () {
    $this->forgetShared();
    if (isset($this->log)) {
        @unlink($this->log);
    }
});

it('soltarlo a la vez desde la pantalla, el trabajo, el comando y otra pestaña lo manda una sola vez y en orden', function (string $store) {
    // Con el candado compartido y también sin él (la caché se vació): lo que manda es el `UPDATE` condicionado.
    config(['cache.default' => $store]);
    foreach (range(1, 6) as $round) {
        $first = ($this->items)(["{$round}a", "{$round}b", "{$round}c"]);
        $second = ($this->items)(["{$round}d"]);
        ($this->hold)($first);
        ($this->hold)($second);
        ($this->due)();
        $results = $this->atOnce([
            ($this->screen)($first), ($this->screen)($second), ($this->job)($first), ($this->job)($second), ($this->sweep)(), ($this->screen)($first),
            // «Volver a enviar» por el camino directo con el mismo identificador.
            fn () => ($this->in)(fn () => app(SendInboxMessage::class)->handle(($this->fresh)(), $first[0], $this->owner->id)['status']),
        ], 1500);
        expect(array_filter($results, fn ($r) => is_string($r) && str_starts_with($r, 'error')))->toBe([]);
        ($this->finish)();
        $expected = ["{$round}a", "{$round}b", "{$round}c", "{$round}d"];
        $sent = array_values(array_filter(($this->sent)(), fn (string $t): bool => str_starts_with($t, (string) $round)));
        $shown = ($this->outs)()->map(fn (Message $m) => ((array) $m->payload)['text'])->slice(-4)->values()->all();
        // Sin el candado, el orden puede cambiar; que salgan una vez, no.
        $store === 'redis' ? expect($sent)->toBe($expected)->and($shown)->toBe($expected) : expect($sent)->toEqualCanonicalizing($expected)->and($shown)->toEqualCanonicalizing($expected);
    }
    expect(DB::table('inbox_held_sends')->where('status', '!=', 'sent')->count())->toBe(0);
})->with(['redis', 'array']);

it('deshacer en el mismo instante en que sale: o salió una vez, o no salió nunca, y se le dice la verdad', function (string $store) {
    config(['cache.default' => $store]);
    foreach (range(1, 14) as $round) {
        $items = ($this->items)(["{$round}x", "{$round}y"]);
        ($this->hold)($items);
        ($this->due)();
        [$undo, , , $again] = $this->atOnce([($this->undoing)($items), ($this->screen)($items), ($this->job)($items), ($this->undoing)($items)], $round % 2 === 0 ? 4000 : 300);
        ($this->finish)();
        $sent = array_values(array_filter(($this->sent)(), fn (string $t): bool => rtrim($t, 'xy') === (string) $round));
        $told = in_array('undone', [$undo, $again], true);
        expect($sent)->toBe($told ? [] : ["{$round}x", "{$round}y"])
            ->and($undo)->toBeIn($told ? ['undone'] : ['releasing', 'sent'])
            ->and($again)->toBeIn($told ? ['undone'] : ['releasing', 'sent'])
            ->and(DB::table('inbox_held_sends')->where('client_id', $items[0]['client_id'])->value('status'))->toBe($told ? 'undone' : 'sent');
    }
})->with(['redis', 'array']);

it('deshacer en el mismo instante en que llega al hub: si se dijo «deshecho», no sale', function () {
    config(['cache.default' => 'redis']);
    foreach (range(1, 14) as $round) {
        $items = ($this->items)(["{$round}x"]);
        $keep = fn (): Closure => fn () => (($r = ($this->hold)($items)) instanceof HeldSend ? $r->status : 'blocked');
        [$undo, $one, $two] = $this->atOnce([($this->undoing)($items), $keep(), $keep()], 1500);
        ($this->finish)();
        expect($undo)->toBe('undone')
            ->and([$one, $two])->each->toBeIn(['held', 'undone'])
            ->and(($this->sent)())->toBe([])
            ->and(DB::table('inbox_held_sends')->where('client_id', $items[0]['client_id'])->pluck('status')->all())->toBe(['undone']);
    }
});

it('cerrar el chat, mandar algo directo y soltarlo a la vez no repite nada ni deja el chat abierto', function () {
    config(['cache.default' => 'redis']);
    foreach (range(1, 5) as $round) {
        DB::table('conversations')->where('id', $this->chat->id)->update(['status' => 'open', 'resolved_at' => null]);
        $items = ($this->items)(["{$round}x"]);
        ($this->hold)($items);
        ($this->due)();
        $results = $this->atOnce([
            fn () => ($this->in)(fn () => app(UpdateConversation::class)->status(($this->fresh)(), 'closed', $this->owner->id)->status),
            ($this->screen)($items),
            ($this->sweep)(),
        ], 1500);
        expect($results[0])->toBe('closed');
        ($this->finish)();
        expect(array_values(array_filter(($this->sent)(), fn (string $t): bool => str_starts_with($t, (string) $round))))->toBe(["{$round}x"])
            ->and(($this->in)(fn () => ($this->fresh)()->status))->toBe('closed');
    }
});

it('lo que una respuesta rápida hace además se hace una sola vez aunque lo suelten todos a la vez, y cerrar no se queda esperando', function () {
    config(['cache.default' => 'redis']);
    $reply = ($this->in)(fn () => QuickReply::query()->create(['shortcut' => 'listo', 'title' => 'Listo', 'body' => 'Listo.', 'steps' => [['type' => 'labels', 'add' => ['Listo'], 'remove' => []], ['type' => 'close']]]));
    foreach (range(1, 5) as $round) {
        DB::table('conversations')->where('id', $this->chat->id)->update(['status' => 'open', 'resolved_at' => null, 'labels' => null]);
        DB::table('conversation_events')->where('conversation_id', $this->chat->id)->delete();
        // Dos personas mandan casi a la vez, y las dos respuestas cierran el chat.
        [$mine, $other] = [($this->items)(["{$round}a"]), ($this->items)(["{$round}b"])];
        foreach ([$mine, $other] as $items) {
            ($this->in)(fn () => app(HeldSends::class)->hold(($this->fresh)(), $this->owner->id, $items[0]['client_id'], 5, $items, false, $reply->publicId()));
        }
        ($this->due)();
        $results = $this->atOnce([($this->screen)($mine), ($this->job)($mine), ($this->screen)($other), ($this->job)($other), ($this->sweep)(), ($this->screen)($mine)], 1500);
        expect(array_filter($results, fn ($r) => is_string($r) && str_starts_with($r, 'error')))->toBe([]);
        ($this->finish)();
        $events = DB::table('conversation_events')->where('conversation_id', $this->chat->id)->pluck('kind')->countBy()->all();
        $chat = ($this->in)(fn () => ($this->fresh)());
        expect(array_values(array_filter(($this->sent)(), fn (string $x): bool => str_starts_with($x, (string) $round))))->toBe(["{$round}a", "{$round}b"])
            ->and([$chat->status, $chat->labels])->toBe(['closed', ['Listo']])
            ->and($events['label'] ?? 0)->toBe(1);
        foreach ([$mine, $other] as $items) {
            expect(($this->in)(fn () => app(HeldSends::class)->release(HeldSends::find($items[0]['client_id'], $this->owner->id), $this->owner->id)->did['missing']))->toBe([]);
        }
    }
});

it('se cae el proceso en cualquier punto: otro lo termina, sin repetir y sin perder nada', function () {
    config(['cache.default' => 'redis']);
    // Cuántas consultas hace un envío completo de tres partes: se prueba cayéndose antes de cada una.
    $count = fn (array $items): Closure => function () use ($items) {
        $n = 0;
        DB::connection()->beforeExecuting(function () use (&$n) {
            $n++;
        });
        ($this->screen)($items)();

        return $n;
    };
    $items = ($this->items)(['0x', '0y', '0z']);
    ($this->hold)($items);
    [$queries] = $this->atOnce([$count($items)]);
    expect($queries)->toBeGreaterThan(30);

    $unsure = 0;
    $step = (int) env('IGR_RACE_STEP', 11); // con 1, todas (un minuto y medio)
    for ($at = 1; $at <= $queries; $at += $step) {
        $items = ($this->items)(["{$at}x", "{$at}y", "{$at}z"]);
        ($this->hold)($items);
        [$result] = $this->atOnce([function () use ($items, $at) {
            $n = 0;
            DB::connection()->beforeExecuting(function () use (&$n, $at) {
                if (++$n === $at) {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            });

            return ($this->screen)($items)();
        }]);
        if ($result !== null) {
            break; // terminó antes de esa consulta: ya se probaron todas
        }
        ($this->finish)();
        // Si se cayó justo mientras le hablaba a WhatsApp no se sabe si llegó: eso ya lo resuelve `igr:messages:stuck` con cualquier envío.
        $texts = ["{$at}x", "{$at}y", "{$at}z"];
        $sending = ($this->in)(fn () => Message::query()->where('direction', 'out')->where('status', 'sending')->get())->map(fn (Message $m) => ((array) $m->payload)['text'])->all();
        $unsure += count(array_intersect($texts, $sending));
        DB::table('messages')->where('status', 'sending')->update(['status' => 'sent']);
        ($this->queue)(); // los que lo esperaban
        $mine = array_values(array_filter(($this->sent)(), fn (string $t): bool => in_array($t, $texts, true)));
        $known = array_values(array_diff($texts, $sending));
        expect(array_values(array_diff($mine, $sending)))->toBe($known, "cayéndose antes de la consulta {$at}")
            ->and(count($mine))->toBe(count(array_unique($mine)))
            ->and(DB::table('inbox_held_sends')->where('client_id', $items[0]['client_id'])->value('status'))->toBe('sent')
            ->and(array_values(array_intersect(($this->outs)()->map(fn (Message $m) => ((array) $m->payload)['text'])->all(), $texts)))->toBe($texts)
            // Cada una quedó anotada una sola vez en la historia del chat.
            ->and(DB::table('conversation_events')->where('conversation_id', $this->chat->id)->where('kind', 'message')
                ->whereIn('message_id', ($this->outs)()->filter(fn (Message $m) => in_array(((array) $m->payload)['text'], $texts, true))->map(fn (Message $m) => $m->publicId()))->count())->toBe(3);
    }
    expect($at)->toBeGreaterThan(30)->and($unsure)->toBeLessThanOrEqual((int) ceil($queries / $step));
});
