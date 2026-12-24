<?php

use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\Message;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Agent\Support\TeamApprovalFixtures;

/*
 * El cobro que manda el agente, con su permiso (0.90.0, docs/diseno/conexiones-abiertas.md §5): sin tocar nada manda el enlace como en la
 * 0.80.0; si se eligió, antes lo confirma el cliente o lo autoriza el equipo, que puede cambiar qué se cobra y cuánto.
 */
uses(TeamApprovalFixtures::class);

const CHG_RULES = ['enabled' => true, 'currency' => 'COP', 'items' => [
    ['key' => 'consulta', 'concept' => 'Consulta inicial', 'amount' => '80000', 'kind' => 'payment', 'when' => 'Quiere la primera sesión'],
    ['key' => 'plan', 'concept' => 'Plan mensual', 'amount' => '150000', 'kind' => 'deposit'],
]];

beforeEach(function () {
    $this->setUpTeamApprovals(['charges' => CHG_RULES]);
    $this->account = ($this->in)(fn () => PaymentAccount::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'mercadopago', 'mode' => 'production', 'currency' => 'COP',
        'country' => 'CO', 'is_default' => true, 'status' => 'active', 'config' => ['access_token' => 'token-de-prueba']]));
    $this->mpDown = false;
    $this->mp = 0;
    Http::fake(['api.mercadopago.com/*' => fn () => $this->mpDown ? Http::response(['message' => 'error'], 500)
        : Http::response(['id' => 'pref-'.(++$this->mp), 'init_point' => 'https://www.mercadopago.com.co/checkout/v1/redirect?pref_id='.$this->mp], 201)]);
    $this->is = fn (array $attrs) => ($this->in)(fn () => AgentSettings::query()->sole()->forceFill($attrs)->save());
    $this->permit = fn (string $mode) => ($this->is)(['permissions' => ['charge' => $mode]]);
    $this->links = fn (): array => ($this->in)(fn () => PaymentLink::query()->orderBy('id')->get()->all());
    $this->asks = function (string $reply = 'Déjame confirmar ese cobro con el equipo y te cuento por aquí.', string $charge = 'consulta', string $says = 'Sí, quiero pagar la consulta'): FakeAiGateway {
        $ai = FakeAiGateway::install()->callTool('send_charge', ['charge' => $charge])->reply($reply);
        $this->says($says);

        return $ai;
    };
    $this->lastOut = fn (): Message => ($this->in)(fn () => Message::query()->where('direction', 'out')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
});

it('sin tocar nada manda el cobro como siempre y nadie tiene que decidir', function () {
    $ai = ($this->asks)('¡Listo! La consulta inicial son $80.000. Aquí puedes pagarla.');
    expect(($this->links)())->toHaveCount(1)->and(($this->links)()[0]->created_by)->toBeNull()->and($this->runs())->toBe([])->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)
        ->and(last($this->received()))->toContain('https://go.test/c/')
        ->and($ai->requests[0]['request']->system)->not->toContain('autoriza una persona')->not->toContain('lo confirma con un botón');
});

it('si lo confirma el cliente, con su «Sí» recibe el enlace, una sola vez', function () {
    ($this->permit)('customer');
    ($this->asks)('La consulta inicial son $80.000. ¿Te mando el enlace?');
    expect(($this->links)())->toBe([])->and($this->told())->toContain('Te mando el enlace para pagar Consulta inicial: $80.000. ¿Confirmas?')
        ->and(array_column(end($this->graph)['interactive']['action']['buttons'], 'reply'))->toHaveCount(2);
    FakeAiGateway::install();
    $this->says('Sí');
    $this->says('Sí');
    $link = ($this->links)()[0];
    expect(($this->links)())->toHaveCount(1)->and($link->amount)->toBe('80000.00')->and($link->concept)->toBe('Consulta inicial')->and($link->created_via)->toBe('ai')->and($link->created_by)->toBeNull()
        ->and($link->conversation_id)->toBe($this->chat()->id)->and(implode("\n", $this->received()))->toContain('Aquí tienes el enlace para pagar Consulta inicial: $80.000.')->toContain('https://go.test/c/')
        ->and($link->message_id)->not->toBeNull()->and(($this->in)(fn () => Message::query()->findOrFail($link->message_id)->payload['sell'] ?? null))->toBe(['kind' => 'charge', 'link' => $link->id]);
    // «No» no manda nada.
    ($this->asks)('El anticipo del plan son $150.000. ¿Te mando el enlace?', 'plan', 'También quiero el plan');
    $this->says('No');
    expect(($this->links)())->toHaveCount(1)->and(last($this->received()))->toBe('Listo, no hice ningún cambio.');
});

it('si lo autoriza el equipo, el enlace sale con el valor que se vio y a nombre de quien lo autorizó', function () {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    expect(($this->links)())->toBe([])->and($q->proposal['name'])->toBe('Mandar un cobro')->and($q->proposal['system'])->toBe('tu cuenta de cobros')
        ->and(array_column($q->proposal['fields'], 'text', 'label'))->toBe(['Qué se cobra' => 'Consulta inicial', 'Valor' => '$80.000'])
        // La tarjeta necesita la moneda para mostrar cuánto es mientras se cambia.
        ->and(array_column($q->proposal['fields'], 'currency', 'key'))->toBe(['amount' => 'COP']);
    FakeAiGateway::install()->reply('¡Listo! El equipo lo aprobó: la consulta inicial son $80.000 y la pagas en este enlace.');
    $this->allow($q)->assertOk();
    $link = ($this->links)()[0];
    expect($link->amount)->toBe('80000.00')->and($link->created_by)->toBe($this->owner->id)->and($link->created_via)->toBe('ai')->and(last($this->received()))->toContain('https://go.test/c/')
        ->and($link->message_id)->toBe(($this->lastOut)()->id);
});

it('«Cambiar algo» manda el cobro con el valor nuevo, y deja el antes y el después', function () {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    $ai = FakeAiGateway::install()->reply('¡Listo! El equipo te lo dejó en $60.000. Aquí lo puedes pagar.');
    $this->allow($q, ['changes' => ['amount' => '60000']])->assertOk();
    $link = ($this->links)()[0];
    expect($link->amount)->toBe('60000.00')->and($link->concept)->toBe('Consulta inicial')->and(last($this->received()))->toContain('$60.000')->toContain('https://go.test/c/')
        ->and($this->fresh($q)->proposal['changed'])->toHaveCount(1)->and($this->fresh($q)->proposal['changed'][0])->toMatchArray(['key' => 'amount', 'label' => 'Valor', 'from' => '$80.000', 'to' => '$60.000'])
        ->and(json_encode($ai->requests[0]['request']->messages, JSON_UNESCAPED_UNICODE))->toContain('$60.000');
    // En la actividad queda qué se cambió, sin los datos.
    $log = ($this->in)(fn () => AuditLog::query()->where('action', 'agent.approval_allowed')->sole());
    expect($log->changes['what'])->toBe('Mandar un cobro')->and($log->changes['changed'])->toBe(['Valor']);
});

it('lo que se hizo se puede abrir como cualquier acción, con los datos que se leían y quién lo autorizó', function () {
    ($this->permit)('team');
    ($this->asks)();
    FakeAiGateway::install()->reply('¡Listo! La consulta inicial son $80.000.');
    $this->allow($this->question())->assertOk();
    $run = $this->actingAs($this->owner)->getJson($this->api.'/agent/actions/runs/'.$this->runs()[0]->publicId())->assertOk()->json('run');
    expect($run['action'])->toMatchArray(['id' => null, 'name' => 'Mandar un cobro', 'deleted' => false])->and($run['decided_by'])->toBe($this->owner->name)
        ->and($run['input'])->toBe(['Qué se cobra' => 'Consulta inicial', 'Valor' => '$80.000']);
});

it('un cambio que no vale se dice en su campo y no cobra nada', function (array $changes, string $field, string $message) {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    $this->allow($q, ['changes' => $changes])->assertStatus(422)->assertJsonPath('field', $field)->assertJsonPath('message', $message);
    expect(($this->links)())->toBe([])->and($this->fresh($q)->status)->toBe('pending');
})->with([
    'cero' => [['amount' => '0'], 'amount', 'Escribe un valor mayor que cero.'],
    'negativo' => [['amount' => '-5'], 'amount', 'Escribe un valor mayor que cero.'],
    'letras' => [['amount' => 'gratis'], 'amount', 'Escribe un valor mayor que cero.'],
    'sin concepto' => [['concept' => '  '], 'concept', 'Escribe qué se cobra.'],
    'concepto larguísimo' => [['concept' => str_repeat('Consulta ', 40)], 'concept', 'Escríbelo más corto: máximo 80 letras.'],
]);

it('el enlace que ya tenía por lo mismo se repite sin volver a preguntar', function (string $mode) {
    ($this->asks)('¡Listo! La consulta inicial son $80.000. Aquí puedes pagarla.');
    ($this->permit)($mode);
    ($this->asks)('Claro, este es tu enlace: son $80.000.', says: '¿Me lo mandas otra vez?');
    expect(($this->links)())->toHaveCount(1)->and($this->runs())->toBe([])->and(($this->in)(fn () => TeamQuestion::query()->count()))->toBe(0)
        ->and(last($this->received()))->toContain('https://go.test/c/');
})->with(['customer', 'team']);

it('los topes del día son de lo que la IA cobra por su cuenta: lo que autoriza una persona no los gasta', function () {
    ($this->is)(['charges' => CHG_RULES + ['per_person' => 1, 'per_day' => 1], 'permissions' => ['charge' => 'team']]);
    foreach ([['consulta', '¡Listo! Son $80.000.'], ['plan', '¡Listo! El anticipo son $150.000.']] as [$charge, $reply]) {
        ($this->asks)(charge: $charge, says: "Quiero pagar {$charge}");
        FakeAiGateway::install()->reply($reply);
        $this->allow($this->question())->assertOk();
    }
    expect(($this->links)())->toHaveCount(2);
    // Con el cliente confirmando sigue siendo la IA quien cobra: ahí sí cuentan, y solo los suyos.
    ($this->is)(['charges' => ['items' => [...CHG_RULES['items'], ['key' => 'extra', 'concept' => 'Sesión extra', 'amount' => '50000', 'kind' => 'payment'], ['key' => 'otra', 'concept' => 'Otra sesión', 'amount' => '55000', 'kind' => 'payment']]]
        + CHG_RULES + ['per_person' => 1, 'per_day' => 1], 'permissions' => ['charge' => 'customer']]);
    ($this->asks)('La sesión extra son $50.000. ¿Te mando el enlace?', 'extra', 'Y una sesión extra');
    $this->says('Sí');
    expect(($this->links)())->toHaveCount(3);
    ($this->asks)('Eso te lo cobra una persona del equipo; ya le aviso.', 'otra', 'Y otra más');
    expect(($this->links)())->toHaveCount(3)->and($this->told())->toContain('Se llegó al máximo de cobros');
});

it('si ya no se puede cobrar, quien toca «Hacerlo» lee por qué y la petición sigue esperando', function (Closure $change, string $why) {
    ($this->permit)('team');
    ($this->asks)();
    $q = $this->question();
    $change->call($this);
    FakeAiGateway::install();
    expect($this->allow($q)->assertStatus(409)->json('message'))->toContain($why)->and(($this->links)())->toBe([])->and($this->fresh($q)->status)->toBe('pending');
})->with([
    'sin cuenta' => [fn () => ($this->in)(fn () => $this->account->forceFill(['status' => 'error'])->save()), 'No hay una cuenta activa para cobrar'],
    'en otra moneda' => [fn () => ($this->in)(fn () => $this->account->forceFill(['currency' => 'USD'])->save()), 'Tu cuenta ahora cobra en USD'],
    'cobros apagados' => [fn () => ($this->is)(['charges' => ['enabled' => false] + CHG_RULES]), 'apag'],
    'la pasarela no lo creó' => [function () {
        $this->mpDown = true;
    }, ''],
]);

it('un asesor autoriza en los chats que atiende', function () {
    ($this->permit)('team');
    ($this->asks)();
    $pedro = $this->teammate(WorkspaceRole::Agent);
    $q = $this->question();
    FakeAiGateway::install()->reply('¡Listo! Son $80.000.');
    $this->allow($q, [], $pedro)->assertNotFound();
    $this->giveChatTo($pedro);
    $this->allow($q, [], $pedro)->assertOk();
    expect(($this->links)()[0]->created_by)->toBe($pedro->id);
});
