<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseMark;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Segments\Actions\RecomputeSegment;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Messaging/Support/WebChatCheckFixtures.php';

/*
 * Los casos en el chat de la web (0.93.0, con «Comprobar quién es» de la 0.90.0): los de otra parte, solo si comprobó quién es; el que abrió en ese
 * mismo chat, siempre. Sin esa opción, el enlace va al correo o al WhatsApp con el que se abrió, y nadie sabe por el chat si ese caso existe.
 */

beforeEach(function () {
    checkSetUp($this);
    ($this->in)(fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6, 'persona_name' => 'Sofía',
        'handoff_rules' => AgentSettings::defaultHandoff(), 'discount_rules' => ['enabled' => false], 'permissions' => [OwnThings::OPEN_CASE => 'alone']]));
    $this->ai = FakeAiGateway::install();
});

/** @param  array<string, mixed>  $more */
function cwcOpens($test, array $more = [], string $reply = 'Listo, el equipo lo revisa.'): void
{
    $test->ai->callTool('open_case', $more + ['kind' => 'claim', 'subject' => 'Llegó rota', 'what' => 'La lámpara llegó rota.', 'order' => null, 'appointment_id' => null, 'files' => false, 'different' => false])->reply($reply);
}

/** El que abrió el equipo con esa persona, en otra parte. */
function cwcCase($test, ?Contact $contact = null): SupportCase
{
    return ($test->in)(fn () => app(CaseDesk::class)->open(new CaseInput(kind: 'claim', what: 'Llegó sin tornillos.', contact: $contact ?? $test->ana, tell: false), 'team', $test->owner->id));
}

/** Lo que recibió la IA la última vez que usó una herramienta. */
function cwcOut($test, int $call = 0): array
{
    $turn = ($test->in)(fn () => AgentTurn::query()->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());

    return (array) json_decode((string) ($turn->tool_calls[$call]['output'] ?? ''), true);
}

function cwcSaid($test): string
{
    return (string) (($test->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('id')->firstOrFail())->payload['text'] ?? '');
}

it('un visitante abre su caso, lo consulta ahí mismo y, cuando comprueba quién es, pasa a ser suyo', function () {
    cwcOpens($this);
    $token = checkSay($this, 'Me llegó la lámpara rota')->assertCreated()->json('chat_token');
    $case = ($this->in)(fn () => SupportCase::query()->sole());
    $url = ($this->in)(fn () => CaseLink::url($this->ws->fresh(), $case));
    expect($case)->toMatchArray(['created_via' => 'agent', 'known' => false, 'conversation_id' => checkChat($this, $token)->id])->and($case->contact_id)->not->toBe($this->ana->id)
        ->and(cwcSaid($this))->toContain((string) $case->number)->toContain(basename($url));

    $this->travel(20)->seconds();
    $this->ai->callTool('my_cases', ['number' => null])->reply('Tu caso ya lo recibimos.');
    checkSay($this, '¿Y en qué va?', $token);
    expect(cwcOut($this)['cases'][0])->toMatchArray(['number' => $case->number, 'state' => 'Recibido'])->toHaveKey('url');

    // Un grupo de «Tiene un caso abierto» (0.94.0) también cambia de persona, sin esperar a la noche.
    $group = ($this->in)(fn () => tap(Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Con un caso', 'kind' => Segment::KIND_DYNAMIC,
        'definition' => ['op' => 'and', 'conditions' => [['type' => 'case', 'field' => 'has_open', 'operator' => 'is_true']]]]), fn (Segment $s) => app(RecomputeSegment::class)->handle($s, false)));
    DependencyIndex::forget($this->ws->id);
    $inside = fn (): array => DB::table('segment_memberships')->where('segment_id', $group->id)->pluck('contact_id')->all();
    expect($inside())->toBe([$case->contact_id]);

    ($this->in)(fn () => app(ChatChecks::class)->ask($this->ws->fresh(), checkChat($this, $token)));
    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $this->ai->reply('Gracias, Ana.');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
    expect($inside())->toBe([$this->ana->id]);
    expect($case->fresh())->toMatchArray(['contact_id' => $this->ana->id, 'known' => true])
        ->and(($this->in)(fn () => CaseMark::of(Contact::query()->findOrFail($this->ana->id))))->toBe(CaseMark::UPSET)
        ->and(($this->in)(fn () => Contact::query()->where('case_open', '>', 0)->count()))->toBe(1);
});

it('pregunta por uno que abrió en otra parte: primero comprueba quién es', function () {
    $case = cwcCase($this);
    $this->ai->callTool('my_cases', ['number' => $case->number])->reply('Para contarte, comprueba que eres tú en la tarjeta.');
    $token = checkSay($this, "¿En qué va mi caso {$case->number}?")->assertCreated()->json('chat_token');
    expect(cwcOut($this))->toMatchArray(['needs_identity' => true])->not->toHaveKey('cases');

    $this->travel(20)->seconds();
    $this->ai->callTool('add_to_case', ['number' => $case->number, 'text' => 'Faltan 4 tornillos.', 'files' => false, 'not_solved' => false])->reply('Para agregarlo, comprueba que eres tú.');
    checkSay($this, 'Agrégale que faltan 4 tornillos', $token);
    expect(cwcOut($this))->toMatchArray(['needs_identity' => true])->and(($this->in)(fn () => $case->events()->where('kind', 'added')->count()))->toBe(0);

    checkPost($this, 'chat/check', ['chat_token' => $token, 'to' => 'ana@correo.co'])->assertOk();
    $this->travel(20)->seconds();
    $this->ai->callTool('my_cases', ['number' => $case->number])->reply('Tu caso ya lo recibimos.');
    checkPost($this, 'chat/check/code', ['chat_token' => $token, 'code' => checkLastCode()])->assertOk();
    expect(cwcOut($this)['cases'][0]['number'] ?? null)->toBe($case->number);
});

it('sin «Comprobar quién es», el enlace va a donde se abrió y la respuesta es la misma si ese caso no existe', function () {
    checkSwitch($this, $this->widget, false);
    $case = cwcCase($this);
    $this->ai->callTool('my_cases', ['number' => $case->number, 'email_or_phone' => null])->reply('¿Con qué correo lo abriste?');
    $token = checkSay($this, "¿En qué va mi caso {$case->number}?")->assertCreated()->json('chat_token');
    expect(cwcOut($this))->toMatchArray(['cases' => []])->and(cwcOut($this)['note'])->toContain('el correo o el WhatsApp');
    $before = count(checkMails());
    $outs = [];
    foreach ([[$case->number, 'otra@correo.co'], [9999, 'ana@correo.co'], [$case->number, 'ana@correo.co']] as [$number, $to]) {
        $this->travel(20)->seconds();
        $this->ai->callTool('my_cases', ['number' => $number, 'email_or_phone' => $to])->reply("Si ese caso existe, te llega el enlace al correo {$to}.");
        checkSay($this, "Es el {$number}, con {$to}", $token);
        $outs[] = cwcOut($this);
    }
    expect(array_unique($outs, SORT_REGULAR))->toHaveCount(1)->and($outs[0])->toMatchArray(['cases' => [], 'link_requested' => true])
        ->and(count(checkMails()))->toBe($before + 1)->and(json_encode(last(checkMails())))->toContain((string) $case->number);
});

it('el equipo no ve en el registro del turno el correo que escribió', function () {
    checkSwitch($this, $this->widget, false);
    $this->ai->callTool('my_cases', ['number' => 1001, 'email_or_phone' => 'ana@correo.co'])->reply('Si existe, te llega el enlace.');
    checkSay($this, 'Es el 1001, con ana@correo.co')->assertCreated();
    $turn = ($this->in)(fn () => AgentTurn::query()->orderByDesc('id')->firstOrFail());
    expect(json_encode($turn->tool_calls))->not->toContain('ana@correo.co');
});
