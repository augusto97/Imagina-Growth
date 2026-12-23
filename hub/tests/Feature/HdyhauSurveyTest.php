<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\SiteToken;
use App\Domain\Surveys\Actions\HdyhauSurvey;
use App\Domain\Surveys\Jobs\AttachSurveyResponse;
use App\Domain\Surveys\Models\SurveyResponse;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    [$this->site, $this->secret] = $this->connectedSite($this->ws);
});

function orderToken($test, string $orderId, int $ttl = 600): string
{
    return SiteToken::sign($test->secret, ['order' => $orderId, 'site' => $test->site->publicId(), 'exp' => time() + $ttl]);
}

function answerSurvey($test, string $surveyId, array $body)
{
    return $test->call('POST', "/p/{$test->site->public_key}/surveys/{$surveyId}/answers", [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ORIGIN' => 'https://tienda.co'], json_encode($body));
}

it('ofrece la encuesta solo en la página de gracias, cacheable y con CORS del sitio', function () {
    $res = $this->call('GET', "/p/{$this->site->public_key}/widgets.json?page_type=thankyou", [], [], [], ['HTTP_ORIGIN' => 'https://www.tienda.co'])->assertOk();
    expect($res->json('widgets.0.kind'))->toBe('hdyhau_survey')
        ->and($res->json('widgets.0.question'))->toBe('¿Cómo nos conociste?')
        ->and($res->json('widgets.0.options'))->toHaveCount(10)
        ->and($res->headers->get('Cache-Control'))->toContain('max-age=300')
        ->and($res->headers->get('Access-Control-Allow-Origin'))->toBe('https://www.tienda.co');
    $this->getJson("/p/{$this->site->public_key}/widgets.json?page_type=product")->assertOk()->assertJsonCount(0, 'widgets');
    $this->getJson('/p/pk_'.str_repeat('a', 32).'/widgets.json')->assertNotFound();
});

it('guarda la respuesta con el token del pedido, la vincula al contacto y no acepta duplicados ni tokens falsos', function () {
    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()])]);
    $this->runWorker();
    $surveyId = $this->getJson("/p/{$this->site->public_key}/widgets.json?page_type=thankyou")->json('widgets.0.id');

    answerSurvey($this, $surveyId, ['order_token' => SiteToken::sign('sk_falso', ['order' => '1234', 'site' => $this->site->publicId(), 'exp' => time() + 60]), 'answer' => 'instagram'])->assertStatus(422);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1234'), 'answer' => 'no-existe'])->assertStatus(422);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1234'), 'answer' => 'instagram'])->assertStatus(202);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1234'), 'answer' => 'google'])->assertStatus(409);

    app(CurrentWorkspace::class)->run($this->ws, function () {
        $response = SurveyResponse::query()->firstOrFail();
        $contact = Contact::query()->firstOrFail();
        expect($response->contact_id)->toBe($contact->id)
            ->and($response->order_id)->not->toBeNull()
            ->and($contact->getAttribute('hdyhau'))->toBe('instagram');
    });
    $events = $this->chRows($this->ws, "SELECT contact_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'survey.answered'");
    expect($events)->toHaveCount(1)->and($events[0]['contact_id'])->not->toBe('');
});

it('vincula la respuesta que llegó antes que el pedido en cuanto el pedido llega, y la muestra en el perfil', function () {
    $surveyId = $this->getJson("/p/{$this->site->public_key}/widgets.json?page_type=thankyou")->json('widgets.0.id');
    // Responde en la página de gracias antes de que el outbox del plugin envíe el pedido.
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1234'), 'answer' => 'otro', 'other' => 'Una valla en la autopista', 'anonymous_id' => 'anon-valla'])->assertStatus(202);
    $survey = $this->chRows($this->ws, "SELECT anonymous_id FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'survey.answered'");
    expect($survey[0]['anonymous_id'])->toBe('anon-valla');

    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()], ['identity' => ['anonymous_id' => 'anon-valla']])]);
    $this->runWorker();

    $contact = app(CurrentWorkspace::class)->run($this->ws, function () {
        $response = SurveyResponse::query()->firstOrFail();
        $contact = Contact::query()->firstOrFail();
        expect($response->order_id)->not->toBeNull()
            ->and($response->contact_id)->toBe($contact->id)
            ->and($response->answers['other'])->toBe('Una valla en la autopista')
            ->and($contact->getAttribute('hdyhau'))->toBe('otro');
        // El job de respaldo ya no tiene nada que hacer.
        (new AttachSurveyResponse($this->ws->id, $response->id))->handle();

        return $contact;
    });
    $timeline = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$contact->publicId()}/timeline?groups[]=encuestas")->assertOk();
    expect(array_column($timeline->json('data'), 'event'))->toContain('survey.answered');
});

it('el panel configura las opciones sin romper las claves existentes', function () {
    $url = "/api/w/{$this->ws->publicId()}/surveys/hdyhau";
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertJsonPath('status', 'active');
    $this->actingAs($this->owner)->putJson($url, [
        'status' => 'active', 'title' => 'Ayúdanos', 'question' => '¿Por dónde nos encontraste?', 'thanks' => 'Gracias',
        'options' => [['key' => 'instagram', 'label' => 'Insta'], ['label' => 'Feria de Manizales']], 'allow_other' => false,
    ])->assertOk()->assertJsonPath('questions.options.1.key', 'feria_de_manizales')->assertJsonPath('questions.options.0.key', 'instagram');
    $viewer = $this->addMember($this->ws, WorkspaceRole::Viewer);
    $this->actingAs($viewer)->putJson($url, [])->assertForbidden();
});

it('lo que escriben en «Otro» se lee en la encuesta y la línea de tiempo dice las palabras del negocio, también de una opción que ya no está (0.84.0)', function () {
    $url = "/api/w/{$this->ws->publicId()}/surveys/hdyhau";
    $body = ['status' => 'active', 'title' => 'Una pregunta', 'question' => '¿Cómo nos conociste?', 'thanks' => 'Gracias', 'allow_other' => true, 'other_label' => 'Otra forma'];
    $shop = ['key' => 'tienda_fisica', 'label' => 'En el local de la 23'];
    $rest = [['key' => 'instagram', 'label' => 'Instagram'], ['key' => 'google', 'label' => 'Google']];
    $this->actingAs($this->owner)->putJson($url, $body + ['options' => [$shop, ...$rest]])->assertOk();
    $surveyId = $this->getJson("/p/{$this->site->public_key}/widgets.json?page_type=thankyou")->json('widgets.0.id');

    $this->postSigned($this->site, $this->secret, [$this->envelope($this->site, 'order.paid', ['order' => $this->orderSnapshot()], ['identity' => ['anonymous_id' => 'anon-1']])]);
    $this->runWorker();
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1234'), 'answer' => 'tienda_fisica'])->assertStatus(202);
    // Del mismo cliente en otra compra: lo escribió con sus palabras. Dos personas dijeron lo mismo.
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1235'), 'answer' => 'otro', 'other' => 'Una valla en la autopista', 'anonymous_id' => 'anon-1'])->assertStatus(202);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1236'), 'answer' => 'otro', 'other' => ' una valla  en la AUTOPISTA '])->assertStatus(202);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1237'), 'answer' => 'otro', 'other' => 'Me lo dijo Ana, ana.perez@correo.co'])->assertStatus(202);
    answerSurvey($this, $surveyId, ['order_token' => orderToken($this, '1238'), 'answer' => 'otro'])->assertStatus(202);

    // El negocio quita la opción: lo que ya respondieron se sigue leyendo con sus palabras.
    $res = $this->actingAs($this->owner)->putJson($url, $body + ['options' => $rest])->assertOk();
    expect(collect($res->json('questions.retired'))->firstWhere('key', 'tienda_fisica'))->toBe($shop)
        ->and(array_map(fn (array $o) => [$o['text'], $o['count']], $res->json('responses.others')))->toBe([['Una valla en la autopista', 2], ['Me lo dijo Ana, a********@c*****.co', 1]])
        ->and($res->json('responses.by_answer'))->toBe(['otro' => 4, 'tienda_fisica' => 1]);

    // Y en los grupos se elige por ese texto, no por su clave.
    $answers = collect($this->getJson("/api/w/{$this->ws->publicId()}/segments/options")->assertOk()->json('survey_answers'))->pluck('name', 'key');
    expect($answers['tienda_fisica'])->toBe('En el local de la 23')->and($answers['otro'])->toBe('Otra forma')->and($answers['instagram'])->toBe('Instagram');

    $contact = app(CurrentWorkspace::class)->run($this->ws, fn () => Contact::query()->firstOrFail());
    $timeline = $this->getJson("/api/w/{$this->ws->publicId()}/contacts/{$contact->publicId()}/timeline?groups[]=encuestas")->assertOk();
    expect(collect($timeline->json('data'))->pluck('summary.answer')->sort()->values()->all())->toBe(['En el local de la 23', 'Otra forma: Una valla en la autopista']);
});

it('el tablero suma solo lo pagado y la tasa va sobre los pedidos en los que se mostró, con los mismos filtros', function () {
    config(['igr.analytics.cache' => false]);
    $survey = app(CurrentWorkspace::class)->run($this->ws, fn () => app(HdyhauSurvey::class)->for($this->ws));
    DB::table('survey_definitions')->where('id', $survey->id)->update(['created_at' => now()->subDays(10)]);
    $order = function (array $attrs, ?string $answer = null) use ($survey): void {
        $id = (string) Str::ulid();
        DB::table('orders')->insert($attrs + ['id' => $id, 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => $id, 'status' => 'processing',
            'is_paid' => true, 'paid_at' => now()->subDays(2), 'currency' => 'COP', 'total' => 100000, 'total_ws' => 100000, 'created_via' => 'checkout', 'channel_last' => 'paid_social',
            'shipping_city' => 'Cali', 'created_at' => now()->subDays(2), 'updated_at' => now()]);
        if ($answer !== null) {
            DB::table('survey_responses')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'survey_id' => $survey->id, 'site_id' => $this->site->id, 'order_id' => $id,
                'external_order_id' => $id, 'answer' => $answer, 'answers' => json_encode(['answer' => $answer]), 'created_at' => now()->subDays(2)]);
        }
    };
    // Uno pagado, dos sin pagar (transferencia y contraentrega) que también respondieron, y uno que no respondió.
    $order([], 'instagram');
    $order(['is_paid' => false, 'paid_at' => null, 'status' => 'on-hold'], 'instagram');
    $order(['is_paid' => false, 'paid_at' => null, 'channel_last' => 'organic_search'], 'google');
    $order(['created_via' => 'store-api']);
    // No vieron la encuesta: el que creó el equipo a mano y el del historial, de antes de que existiera.
    $order(['created_via' => 'admin']);
    $order(['created_at' => now()->subDays(15), 'paid_at' => now()->subDays(15)]);

    $url = "/api/w/{$this->ws->publicId()}/analytics/hdyhau?from=".now()->subDays(20)->toDateString().'&to='.now()->toDateString();
    $data = $this->actingAs($this->owner)->getJson($url)->assertOk()->json('data');
    expect($data['responses'])->toBe(3)
        ->and($data['response_rate'])->toEqual(0.75)
        ->and(collect($data['answers'])->pluck('revenue', 'answer')->all())->toEqual(['instagram' => 100000, 'google' => 0]);

    $social = $this->actingAs($this->owner)->getJson($url.'&channel=paid_social')->assertOk()->json('data');
    expect($social['responses'])->toBe(2)->and($social['response_rate'])->toEqual(0.6667)
        ->and(array_column($social['answers'], 'answer'))->toBe(['instagram']);
    expect($this->actingAs($this->owner)->getJson($url.'&channel=email')->assertOk()->json('data'))->toMatchArray(['responses' => 0, 'response_rate' => null]);
});
