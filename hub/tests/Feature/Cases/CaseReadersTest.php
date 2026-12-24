<?php

use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseAccess;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Flows\Actions\ChangeFlowStatus;
use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowRun;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Privacy\Support\ContactDataPdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Messaging\Support\MessagingFixtures;

require_once __DIR__.'/CaseFixtures.php';

uses(MessagingFixtures::class);

/*
 * Quién puede leer un caso y qué pasa con él fuera de su pantalla (0.91.0): el equipo, la persona con su enlace, las automatizaciones, su
 * historia, y sus datos cuando los pide o pide borrarlos.
 */

beforeEach(function () {
    Storage::fake('local');
    casSetup($this);
});

it('cada quien ve lo suyo, lo de su equipo que nadie ha tomado y lo del chat que atiende; quien ve a todos los clientes, todo', function () {
    [$ana, $luis] = [casAgent($this), casAgent($this)];
    $team = casIn($this, fn () => InboxTeam::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Garantías', 'member_ids' => [$ana->id]]));
    $hers = casOpen($this, ['ownerId' => $ana->id]);
    $opened = casOpen($this, ['by' => $ana->id, 'ownerId' => $luis->id]);
    $free = casOpen($this, ['teamId' => $team->id]);
    $taken = casOpen($this, ['teamId' => $team->id, 'ownerId' => $luis->id]);
    $chat = casOpen($this, ['chat' => casChat($this, more: ['assignee_id' => $ana->id]), 'ownerId' => $luis->id]);
    $sees = fn (string $id, bool $all) => casIn($this, fn () => CaseAccess::visible(SupportCase::query(), $id, $all)->orderBy('number')->pluck('number')->all());

    expect($sees($ana->id, false))->toBe([$hers->number, $opened->number, $free->number, $chat->number])
        ->and($sees($luis->id, false))->toBe([$opened->number, $taken->number, $chat->number])->and($sees($luis->id, true))->toHaveCount(5)
        ->and(casIn($this, fn () => CaseAccess::sees($taken, $ana->id, false)))->toBeFalse()->and(casIn($this, fn () => CaseAccess::sees($free, $ana->id, false)))->toBeTrue();
});

it('el enlace abre solo ese caso: no se adivina ni sirve cambiándole una letra', function () {
    [$case, $other] = [casOpen($this), casOpen($this)];
    $find = fn (string $token) => casIn($this, fn () => CaseLink::find($this->ws, $token)?->number);
    $token = CaseLink::token($case);

    expect($token)->toMatch('/^[0-9A-Za-z]{64}$/')->and($find($token))->toBe(1001)
        ->and($find(substr($token, 0, 63).($token[63] === 'a' ? 'b' : 'a')))->toBeNull()
        ->and($find(substr(CaseLink::token($other), 0, 26).substr($token, 26)))->toBeNull('la firma de uno no sirve en otro')
        ->and($find(''))->toBeNull()->and($find(str_repeat('0', 64)))->toBeNull()->and($find($case->publicId()))->toBeNull()
        ->and(casIn($this, fn () => CaseLink::url($this->ws, $case)))->toEndWith('/caso/'.$token);
});

/** Una automatización que empieza con ese evento, escribe la plantilla y espera, con la meta que se le dé. */
function casFlow($test, string $event, ?string $goal = null): Flow
{
    $template = casTemplate($test);

    return casIn($test, function () use ($event, $goal, $template) {
        $flow = app(SaveFlow::class)->handle(null, ['name' => 'Casos', 'trigger' => ['type' => 'event', 'event' => $event, 'filters' => []], 'reentry_policy' => ['mode' => 'always'],
            'goal' => $goal !== null ? ['event' => $goal, 'filters' => []] : null,
            'graph' => ['nodes' => [['id' => 'trigger', 'type' => 'trigger', 'config' => []], ['id' => 'wa', 'type' => 'send_whatsapp', 'config' => ['template_id' => $template->publicId()]],
                ['id' => 'w', 'type' => 'wait', 'config' => ['duration' => ['value' => 2, 'unit' => 'days']]]], 'edges' => [['from' => 'trigger', 'to' => 'wa'], ['from' => 'wa', 'to' => 'w']]]])['flow'];
        app(PublishFlow::class)->handle($flow);
        app(ChangeFlowStatus::class)->handle($flow->refresh(), Flow::ACTIVE);

        return $flow;
    });
}

it('una automatización sabe de qué caso es: cada uno tiene su recorrido y resolver uno no cierra el del otro', function () {
    $flow = casFlow($this, 'case.opened', 'case.resolved');
    $first = casOpen($this, ['tell' => false]);
    $second = casOpen($this, ['tell' => false]);
    $this->artisan('igr:flows:tick')->assertSuccessful();

    expect(array_map(fn ($m) => $m->context['caso']['numero'] ?? null, $this->mailer->dispatched))->toBe(['1001', '1002'])
        ->and($this->mailer->dispatched[0]->context['caso'])->toMatchArray(['novedad' => 'lo recibimos', 'fecha' => '26 de enero', 'enlace' => casIn($this, fn () => CaseLink::url($this->ws, $first))]);
    casDo($this, fn (CaseDesk $d) => $d->resolve($second, 'Listo.', [], false, $this->owner->id));
    expect(casIn($this, fn () => FlowRun::query()->where('flow_id', $flow->id)->orderBy('started_at')->orderBy('id')->pluck('exit_reason')->all()))->toBe([null, 'goal_reached'])
        ->and(casNow($this, $first)->isOpen())->toBeTrue();
});

it('un cambio del caso dice qué cambió, y una nota o un responsable no son un cambio', function () {
    casFlow($this, 'case.updated');
    $case = casOpen($this, ['kind' => 'return', 'tell' => false]);
    casDo($this, fn (CaseDesk $d) => $d->review($case, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Revisar la guía.', [], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->assign($case, casAgent($this)->id, null, $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->step($case, 's1', true, false, $this->owner->id));
    $this->artisan('igr:flows:tick')->assertSuccessful();

    // Es el mismo caso y el primer recorrido sigue esperando: uno por caso.
    expect(array_map(fn ($m) => $m->context['caso']['novedad'], $this->mailer->dispatched))->toBe(['lo estamos revisando'])
        ->and(array_column(casEvents($this, 'case.updated'), 'change'))->toEqualCanonicalizing(['reviewing', 'step']);
});

it('queda en la historia de la persona, con su número y sin lo que contó', function () {
    $case = casOpen($this);
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro.', [], false, $this->owner->id));
    $rows = $this->actingAs($this->owner)->getJson("/api/w/{$this->ws->publicId()}/contacts/{$this->contact->publicId()}/timeline?group=casos")->assertOk()->json('data');

    expect(array_column($rows, 'event'))->toEqualCanonicalizing(['case.opened', 'case.resolved'])
        ->and(array_unique(array_map(fn (array $r) => [$r['summary']['case_number'], $r['summary']['case_kind']], $rows), SORT_REGULAR))->toHaveCount(1)
        ->and(json_encode($rows))->not->toContain('tapa')->not->toContain('Te enviamos');
});

it('la persona recibe sus casos con lo que contó y lo que se le respondió, y no las notas del equipo', function () {
    $case = casOpen($this, ['subject' => 'Tapa rota', 'files' => [UploadedFile::fake()->image('foto.jpg', 5, 5)]]);
    casDo($this, fn (CaseDesk $d) => $d->note($case, 'Este cliente siempre reclama.', [UploadedFile::fake()->image('interna.jpg', 5, 5)], $this->owner->id));
    casDo($this, fn (CaseDesk $d) => $d->resolve($case, 'Te enviamos otro.', [], true, $this->owner->id));
    $data = casIn($this, fn () => app(ExportContactData::class)->handle($this->ws, $this->contact->refresh()));
    $page = json_encode(casIn($this, fn () => ContactDataPdf::view($this->ws, $data)), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    expect($data['support_cases'])->toHaveCount(1)->and($data['support_cases'][0])->toMatchArray(['number' => 1001, 'kind' => 'claim', 'status' => 'resolved', 'subject' => 'Tapa rota', 'answer' => 'Te enviamos otro.'])
        ->and(array_column($data['support_cases'][0]['files'], 'name'))->toBe(['foto.jpg'])->and(json_encode($data['support_cases'], JSON_UNESCAPED_UNICODE))->not->toContain('siempre reclama')
        ->and($page)->toContain('Tus casos y reclamos')->toContain('1001 · reclamo')->toContain('se regó la mitad')->toContain('Te enviamos otro.');
});

it('si pide borrar sus datos quedan el número, el tipo y las fechas; uno abierto se anula y su enlace ya no abre', function () {
    $open = casOpen($this, ['subject' => 'Tapa rota', 'files' => [UploadedFile::fake()->image('foto.jpg', 5, 5)], 'sender' => ['name' => 'Ana', 'email' => 'otro@ejemplo.com', 'phone' => null]]);
    $done = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Te enviamos otro.', [], false, $this->owner->id));
    $luz = casPerson($this, 'Luz', null, 'luz@ejemplo.com');
    $other = casOpen($this, ['contact' => $luz, 'files' => [UploadedFile::fake()->image('de-luz.jpg', 5, 5)]]);
    $counts = casIn($this, fn () => app(DeleteContactData::class)->handle($this->ws, $this->contact->refresh()));

    $rows = DB::table('support_cases')->orderBy('number')->get()->keyBy('id');
    expect($counts['support_cases'])->toBe(2)->and($rows)->toHaveCount(3)
        ->and([$rows[$open->id]->status, $rows[$done->id]->status, $rows[$other->id]->status])->toBe(['cancelled', 'resolved', 'received'])
        ->and($rows[$open->id]->cancelled_at)->toBe('2027-01-04 13:00:00')->and($rows[$done->id]->cancelled_at)->toBeNull()->and($rows[$done->id]->resolved_at)->not->toBeNull();
    foreach ([$open, $done] as $case) {
        expect(array_filter((array) $rows[$case->id], fn ($v, $k) => $v !== null && in_array($k, ['contact_id', 'sender', 'conversation_id', 'subject', 'what', 'answer', 'reference', 'news_at', 'cancel_reason'], true), ARRAY_FILTER_USE_BOTH))->toBe([])
            ->and(DB::table('support_case_events')->where('case_id', $case->id)->whereNotNull('body')->exists())->toBeFalse()
            ->and(casIn($this, fn () => CaseLink::find($this->ws, CaseLink::token($case))))->toBeNull();
    }
    expect(Storage::disk('local')->allFiles('cases'))->toHaveCount(1, 'solo la foto de Luz')->and(DB::table('support_case_files')->pluck('case_id')->all())->toBe([$other->id])
        ->and(casOpen($this, ['contact' => $luz])->number)->toBe(1004, 'el número de uno borrado no se repite');
});

it('lo que dice un caso cerrado dura lo que los mensajes, y nunca menos de un año', function () {
    $old = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this, ['files' => [UploadedFile::fake()->image('foto.jpg', 5, 5)]]), 'Listo.', [], false, $this->owner->id));
    $open = casOpen($this);
    config(['igr.retention.messages' => 30]);
    $this->travelTo(now()->addDays(300));
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(casNow($this, $old)->answer)->toBe('Listo.');

    $this->travelTo(now()->addDays(100));
    $recent = casDo($this, fn (CaseDesk $d) => $d->resolve(casOpen($this), 'Listo.', [], false, $this->owner->id));
    $this->artisan('igr:retention:purge', ['--dry-run' => true])->assertSuccessful();
    expect(casNow($this, $old)->answer)->toBe('Listo.', 'solo contaba');
    config(['igr.retention.messages' => 730]);
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(casNow($this, $old)->answer)->toBe('Listo.', 'los mensajes duran dos años');
    $this->travelTo(now()->addDays(400));
    $this->artisan('igr:retention:purge')->assertSuccessful();

    expect(casNow($this, $old)->only(['number', 'kind', 'status', 'what', 'answer', 'contact_id']))->toBe(['number' => 1001, 'kind' => 'claim', 'status' => 'resolved', 'what' => null, 'answer' => null, 'contact_id' => null])
        ->and(Storage::disk('local')->allFiles('cases'))->toBe([])->and(casNow($this, $open)->what)->not->toBeNull('sigue abierto')->and(casNow($this, $recent)->answer)->toBe('Listo.');
});

it('al unir dos fichas, los casos pasan a la que queda', function () {
    $twin = casPerson($this, 'Ana', '+573005550000');
    $case = casOpen($this, ['contact' => $twin]);
    casIn($this, fn () => app(MergeContacts::class)->handle($this->contact->refresh(), $twin, 'manual'));

    expect(casNow($this, $case)->contact_id)->toBe($this->contact->id);
});
