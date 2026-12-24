<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Says\AskSays;
use App\Domain\Inbox\Says\Trials\RunTrial;
use App\Domain\Inbox\Says\Trials\Trial;
use App\Domain\Inbox\Says\Trials\TrialSample;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Money\ExchangeRates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Inbox\Support\SaysFixtures;

uses(SaysFixtures::class);

/*
 * «Pruébala con tus chats» (0.93.0, docs/diseno/reglas-y-ritmo.md §3): antes de prenderla se ve en qué mensajes de las últimas dos semanas habría
 * dicho que sí, con la frase marcada, y en cuáles no. No le escribe a nadie, no deja nada en los chats y dice cuánto gasta.
 */

beforeEach(fn () => $this->setUpSays());

function strTry($test, string $phrase, int $status = 201)
{
    return $test->actingAs($test->owner)->postJson("{$test->api}/says/trials", ['phrase' => $phrase])->assertStatus($status);
}

it('muestra en cuáles habría dicho que sí, con la frase marcada, y unos en los que no', function () {
    $ana = $this->chatWith('Ana');
    $this->says($ana, 'hola', tell: false);
    $yes = $this->says($ana, 'Compré ayer y llegó roto, quiero que me devuelvan la plata cuanto antes', tell: false);
    $this->travel(1)->minutes();
    $luis = $this->chatWith('Luis');
    $no = $this->says($luis, 'No quiero que me devuelvan la plata, mándenme otro', tell: false);
    $this->travel(1)->minutes();
    $this->says($this->chatWith('Rosa'), 'gracias', tell: false);
    $old = $this->chatWith('Pedro');
    $this->says($old, 'devuélvanme la plata', tell: false);
    ($this->in)(fn () => DB::table('messages')->where('conversation_id', $old->id)->update(['created_at' => now()->subDays(15)]));
    // El más parecido va primero y la IA se equivoca con el que lo niega: la revisión de la frase lo saca.
    $this->ai->replyJson(['dice' => [['cliente' => 1, 'cita' => 'quiero que me devuelvan la plata', 'idea' => 'f1'], ['cliente' => 2, 'cita' => 'quiero que me devuelvan la plata', 'idea' => 'f1']]]);
    $id = strTry($this, self::REFUND)->json('id');

    $prompt = $this->asked()[0];
    expect($this->asked())->toHaveCount(1)->and($prompt)->toContain('f1: '.self::REFUND)->not->toContain('gracias')->not->toContain('hola')->not->toContain('Ana');
    $view = $this->actingAs($this->owner)->getJson("{$this->api}/says/trials/{$id}")->assertOk()->json();
    expect($view)->toMatchArray(['status' => 'done', 'days' => 14, 'found' => 2, 'total' => 2, 'read' => 2, 'yes_count' => 1, 'error' => null, 'left' => 9])
        ->and($view['yes'][0])->toMatchArray(['id' => $yes->publicId(), 'conversation' => $ana->publicId(), 'name' => 'Ana', 'before' => 'Compré ayer y llegó roto, ', 'mark' => 'quiero que me devuelvan la plata', 'after' => ' cuanto antes'])
        ->and($view['no'])->toHaveCount(1)->and($view['no'][0])->toMatchArray(['id' => $no->publicId(), 'name' => 'Luis', 'before' => 'No quiero que me devuelvan la plata, mándenme otro', 'mark' => '']);

    // No queda nada en los chats, y en lo guardado de la prueba no hay ni una palabra de nadie.
    expect(DB::table('message_condition_reads')->count())->toBe(0)->and(DB::table('messages')->where('direction', 'out')->count())->toBe(0)
        ->and(json_encode(Cache::get('ws:'.$this->ws->id.':says:trial:'.$id), JSON_UNESCAPED_UNICODE))->not->toContain('devuelvan la plata')->toContain(self::REFUND);
});

it('no lee a la familia, al equipo ni a quien bloquearon', function () {
    $rosa = $this->chatWith('Rosa');
    ($this->in)(fn () => Contact::query()->whereKey($rosa->contact_id)->update(['relationship' => 'personal']));
    $this->says($rosa, 'devuélveme la plata que te presté', tell: false);
    $this->says($this->chatWith('Pedro', ['blocked_at' => now(), 'blocked_scope' => 'provider']), 'devuélvanme la plata', tell: false);
    $id = strTry($this, self::REFUND)->json('id');

    expect($this->asked())->toBe([])->and($this->getJson("{$this->api}/says/trials/{$id}")->json())->toMatchArray(['status' => 'done', 'found' => 0, 'total' => 0]);
});

it('con muchos chats lee los que más se parecen y los más recientes, por tandas', function () {
    ($this->in)(function (): void {
        foreach (range(1, 260) as $i) {
            $chat = $this->chatWith('Cliente '.$i);
            $this->says($chat, $i === 1 ? 'necesito un reembolso' : 'pregunta número '.$i.' por el catálogo', tell: false);
        }
    });
    DB::enableQueryLog();
    $this->ai->replyJson(['formas' => ['quiero un reembolso', 'me regresan mi dinero']]);
    foreach (range(1, 10) as $i) {
        $this->ai->replyJson(['dice' => $i === 1 ? [['cliente' => 1, 'cita' => 'necesito un reembolso', 'idea' => 'f1']] : []]);
    }
    $view = strTry($this, self::REFUND)->json();

    // El más viejo de todos salió porque se parece a una de las otras formas de decirlo.
    expect($view)->toMatchArray(['status' => 'done', 'found' => 260, 'total' => TrialSample::LIMIT, 'read' => TrialSample::LIMIT, 'yes_count' => 1])
        ->and($this->asked())->toHaveCount(11)->and($this->asked()[1])->toContain('1. necesito un reembolso')
        ->and(count(DB::getQueryLog()))->toBeLessThan(120);
});

it('una idea que no sirve no gasta: ni IA ni una de las pruebas de hoy', function () {
    strTry($this, 'queja', 422)->assertJsonValidationErrors(['phrase' => 'idea completa']);
    strTry($this, 'dice que está embarazada', 422)->assertJsonValidationErrors(['phrase' => 'la salud de una persona']);
    expect($this->ai->requests)->toBe([])->and($this->getJson("{$this->api}/says")->json('trial.left'))->toBe(Trial::PER_DAY);

    $this->ai->enabled = false;
    strTry($this, self::REFUND, 503)->assertJson(['reason' => 'own_key', 'action' => ['path' => 'ia']])->assertSee('Para probarla hace falta la IA');
    expect(($this->in)(fn () => Trial::left($this->ws)))->toBe(Trial::PER_DAY);
});

it('diez pruebas al día, y la que no alcanzó a leer nada no cuenta', function () {
    $this->says($this->chatWith(), 'devuélvanme la plata', tell: false);
    $this->ai->failWith('budget');
    $view = strTry($this, self::REFUND)->json();
    expect($view)->toMatchArray(['status' => 'failed', 'read' => 0])->and($view['error'])->toContain('tope de gasto en IA')->and(($this->in)(fn () => Trial::left($this->ws)))->toBe(Trial::PER_DAY);

    foreach (range(1, Trial::PER_DAY) as $i) {
        $this->ai->replyJson(['dice' => []]);
        strTry($this, self::REFUND);
    }
    strTry($this, self::REFUND, 422)->assertJsonValidationErrors(['phrase' => '10 pruebas de hoy']);
    $this->travel(1)->days();
    $this->ai->replyJson(['dice' => []]);
    strTry($this, self::REFUND);
});

it('si la IA falla un momento sigue donde iba, y si la persona empieza otra la primera se detiene', function () {
    foreach (range(1, 30) as $i) {
        $this->says($this->chatWith('Cliente '.$i), 'pregunta número '.$i.' por el catálogo', tell: false);
    }
    $this->ai->replyJson(['dice' => []])->failWith('provider')->replyJson(['dice' => []]);
    expect(strTry($this, self::REFUND)->json())->toMatchArray(['status' => 'done', 'read' => 30]);

    Queue::fake([RunTrial::class]);
    $first = strTry($this, self::REFUND)->json('id');
    $second = strTry($this, self::WHOLESALE)->json('id');
    foreach ([$first, $second] as $id) {
        $this->ai->replyJson(['dice' => []])->replyJson(['dice' => []]);
        ($this->in)(fn () => app()->call([new RunTrial($this->ws->id, $id), 'handle']));
    }
    expect($this->getJson("{$this->api}/says/trials/{$first}")->json('status'))->toBe('replaced')->and($this->getJson("{$this->api}/says/trials/{$second}")->json('status'))->toBe('done');
});

it('dice cuánto gasta con los mensajes del negocio, y cuando ya la usa, lo que de verdad ha costado', function () {
    expect($this->actingAs($this->owner)->getJson("{$this->api}/says")->assertOk()->json('cost.currency'))->toBe('USD'); // sin tasa de cambio lo dice en dólares
    DB::table('fx_rates')->insert(['date' => now()->toDateString(), 'base' => 'USD', 'quote' => 'COP', 'rate' => 4000, 'source' => 'open.er-api.com', 'fetched_at' => now()]);
    app()->forgetInstance(ExchangeRates::class);
    Cache::flush();
    $empty = $this->getJson("{$this->api}/says")->json();
    expect($empty)->toMatchArray(['max' => 10, 'ideas' => [], 'ai' => null])->and($empty['cost'])->toMatchArray(['messages' => 0, 'monthly' => null, 'currency' => 'COP', 'own_key' => false])
        ->and($empty['cost']['per_thousand'])->toBeGreaterThan(0)->and($empty['trial'])->toMatchArray(['left' => 10, 'days' => 14]);

    foreach (range(1, 20) as $i) {
        $this->says($this->chatWith('Cliente '.$i), $i % 2 === 0 ? 'Hola' : 'Quiero saber el precio del número '.$i, tell: false);
    }
    Cache::flush();
    $cost = $this->getJson("{$this->api}/says")->json('cost');
    expect($cost['messages'])->toBe(20)->and($cost['monthly'])->toEqualWithDelta($cost['per_thousand'] / 1000 * 10, 0.01); // la mitad saluda

    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => now()->toDateString(), 'feature' => AskSays::FEATURE, 'model' => 'x', 'source' => 'platform', 'provider' => 'anthropic', 'requests' => 100,
        'tokens_in' => 1, 'tokens_out' => 1, 'cost_usd' => 1]);
    Cache::flush();
    $real = $this->getJson("{$this->api}/says")->json('cost');
    expect($real['per_thousand'] / $cost['per_thousand'])->toBeGreaterThan(10);
});

it('la lista dice dónde se usa cada idea y cuántas veces la han dicho', function () {
    $this->useIdeas([self::REFUND, self::REFUND, self::WHOLESALE]);
    $this->aiHears('devuélvanme la plata');
    $this->says($this->chatWith(), 'devuélvanme la plata');
    $ideas = $this->actingAs($this->owner)->getJson("{$this->api}/says")->json('ideas');

    expect($ideas)->toHaveCount(2)->and($ideas[0])->toMatchArray(['phrase' => self::REFUND, 'hits' => 1, 'blocked' => null, 'uses' => [['kind' => 'routing', 'name' => null, 'path' => 'ajustes?seccion=bandeja']]])
        ->and($ideas[1]['hits'])->toBe(0);
});

it('quien solo atiende no entra', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $this->actingAs($agent)->getJson("{$this->api}/says")->assertForbidden();
    $this->actingAs($agent)->postJson("{$this->api}/says/trials", ['phrase' => self::REFUND])->assertForbidden();
});
