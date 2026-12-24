<?php

require_once __DIR__.'/../LeadsHelpers.php';

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Intelligence\Ai\Testing\FakeAiGateway;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Testing\FakeMessageDispatcher;
use App\Domain\Privacy\Actions\DeleteContactData;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Close\LeadFiles;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadFile;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Los archivos de una venta (0.92.0, docs/diseno/venta-en-el-chat.md §7): la foto del sitio o el comprobante que llegaron al chat se guardan aparte, y también
 * se suben. No se van cuando se vencen los del chat; sí con la persona, con el lead y con el negocio. El mismo no se guarda dos veces.
 */

beforeEach(function () {
    Storage::fake('local');
    leadsSetUp($this);
    FakeAiGateway::install()->enabled = false;
    FakeMessageDispatcher::install();
    Http::fake();
    $this->base = "/api/w/{$this->ws->publicId()}";
    $this->up = fn (Lead $lead, array $files, $as = null) => $this->actingAs($as ?? $this->owner)->post("{$this->base}/leads/{$lead->publicId()}/files", ['files' => $files], ['Accept' => 'application/json']);
    $this->files = fn (Lead $lead) => $this->actingAs($this->owner)->getJson("{$this->base}/leads/{$lead->publicId()}/files")->assertOk()->json('files');
    $this->keep = fn (MessageAttachment $a, $as = null) => $this->actingAs($as ?? $this->owner)->postJson("{$this->base}/leads/files/from-chat", ['attachment' => $a->publicId()]);
});

/** Un archivo que llegó al chat de esa persona. */
function filesInChat($test, Lead $lead, string $content = 'contenido', string $mime = 'image/jpeg', ?string $filename = null, string $direction = 'in'): MessageAttachment
{
    return leadsRun($test, function () use ($test, $lead, $content, $mime, $filename, $direction) {
        $wa = ChannelAccount::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'external_id' => '1001'], ['channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WA', 'status' => 'active', 'is_default' => true]);
        $chat = Conversation::query()->firstOrCreate(['workspace_id' => $test->ws->id, 'contact_id' => $lead->contact_id, 'channel_account_id' => $wa->id], ['status' => 'open']);
        $message = Message::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $lead->contact_id, 'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'channel_account_id' => $wa->id,
            'provider' => 'meta_cloud', 'status' => 'received', 'conversation_id' => $chat->id, 'payload' => ['media' => ['filename' => $filename]]]);
        Storage::disk('local')->put($path = 'inbox/'.$test->ws->id.'/in/'.strtolower((string) Str::ulid()).'.jpg', $content);

        return MessageAttachment::query()->create(['workspace_id' => $test->ws->id, 'message_id' => $message->id, 'kind' => str_starts_with($mime, 'image/') ? 'image' : 'document', 'mime' => $mime, 'size' => strlen($content), 'disk_path' => $path, 'created_at' => now()]);
    });
}

function filesPdf(string $name = 'plano.pdf', string $more = ''): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF".$more);
}

it('guarda en el lead la foto que llegó al chat, con quién la guardó y de qué chat viene', function () {
    $lead = leadsRow($this);
    $photo = filesInChat($this, $lead);
    ($this->keep)($photo)->assertCreated()->assertJsonPath('already', false)->assertJsonPath('lead', $lead->publicId());

    $file = ($this->files)($lead)[0];
    expect($file)->toMatchArray(['mime' => 'image/jpeg', 'image' => true, 'size' => 9, 'from' => 'chat', 'added_by' => 'Dueña'])
        ->and($file['name'])->toStartWith('Foto')->toEndWith('.jpg')
        ->and($file['conversation'])->toStartWith('cnv_')
        ->and($this->get("{$this->base}/leads/files/{$file['id']}")->assertOk()->streamedContent())->toBe('contenido');
    // Se guarda aparte y el nombre va cifrado.
    $row = DB::table('lead_files')->sole();
    expect($row->path)->toStartWith('leads/'.$this->ws->id.'/')->and($row->name)->not->toContain('Foto');
    expect(leadsActivities($this, $lead)->where('kind', 'file')->sole()->data)->toBe(['count' => 1, 'from' => 'chat']);

    // El del chat se vence: el del lead sigue.
    Storage::disk('local')->delete((string) $photo->getAttribute('disk_path'));
    $this->get("{$this->base}/leads/files/{$file['id']}")->assertOk();
});

it('el mismo archivo no se guarda dos veces, venga del chat o lo suban', function () {
    $lead = leadsRow($this);
    ($this->keep)(filesInChat($this, $lead, 'la misma'))->assertCreated();
    ($this->keep)(filesInChat($this, $lead, 'la misma'))->assertOk()->assertJsonPath('already', true);
    ($this->up)($lead, [filesPdf()])->assertCreated()->assertJsonPath('already', 0);
    ($this->up)($lead, [filesPdf('otro nombre.pdf'), filesPdf('distinto.pdf', 'x')])->assertCreated()->assertJsonPath('already', 1);
    expect(($this->files)($lead))->toHaveCount(3)->and(Storage::disk('local')->allFiles('leads'))->toHaveCount(3);
    // En otro lead sí: es otra venta.
    ($this->up)(leadsRow($this), [filesPdf()])->assertCreated()->assertJsonPath('already', 0);
});

it('dice qué pasa con lo que no se puede guardar, y no deja nada en el disco', function () {
    $lead = leadsRow($this);
    file_put_contents($path = (string) tempnam(sys_get_temp_dir(), 'lfi'), '<?php echo 1;');
    ($this->up)($lead, [new UploadedFile($path, 'foto.jpg', 'image/jpeg', test: true)])->assertStatus(422)->assertJsonValidationErrors('files');
    ($this->up)($lead, [UploadedFile::fake()->image('a.jpg', 5, 5)->size(10241)])->assertStatus(422)->assertJsonValidationErrors(['files' => '10 MB']);
    ($this->up)($lead, [])->assertStatus(422);
    ($this->up)($lead, array_map(fn (int $i) => filesPdf("{$i}.pdf", (string) $i), range(1, 11)))->assertStatus(422);
    expect(Storage::disk('local')->allFiles('leads'))->toBe([]);

    // Ya se venció en el chat.
    $gone = filesInChat($this, $lead);
    Storage::disk('local')->delete((string) $gone->getAttribute('disk_path'));
    expect(($this->keep)($gone)->assertStatus(422)->json('message'))->toContain('ya no está en el chat');

    // El tope: dice cuántos y qué hacer.
    leadsRun($this, function () use ($lead) {
        foreach (range(1, LeadFiles::MAX) as $i) {
            LeadFile::query()->create(['workspace_id' => $this->ws->id, 'lead_id' => $lead->id, 'contact_id' => $lead->contact_id, 'path' => "leads/{$this->ws->id}/x{$i}", 'name' => "{$i}.pdf", 'mime' => 'application/pdf', 'size' => 1, 'sha256' => hash('sha256', "f{$i}")]);
        }
    });
    expect(($this->up)($lead, [filesPdf()])->assertStatus(422)->json('message'))->toContain('30');
    expect(Storage::disk('local')->allFiles('leads'))->toBe([]);
});

it('se borra uno, y con el lead se van todos', function () {
    $lead = leadsRow($this);
    ($this->up)($lead, [filesPdf(), filesPdf('b.pdf', 'b')])->assertCreated();
    [$one] = ($this->files)($lead);
    $this->deleteJson("{$this->base}/leads/files/{$one['id']}")->assertOk();
    expect(($this->files)($lead))->toHaveCount(1)->and(Storage::disk('local')->allFiles('leads'))->toHaveCount(1);
    $this->get("{$this->base}/leads/files/{$one['id']}")->assertNotFound();

    $this->postJson("{$this->base}/leads/review/dismiss", ['lead_ids' => [$lead->publicId()], 'relationship' => 'supplier'])->assertSuccessful();
    expect(leadsRun($this, fn () => Lead::query()->find($lead->id)))->toBeNull()
        ->and(DB::table('lead_files')->count())->toBe(0)->and(Storage::disk('local')->allFiles('leads'))->toBe([]);
});

it('la persona se los lleva, los borra y pasan con ella al unir perfiles', function () {
    $lead = leadsRow($this);
    ($this->up)($lead, [filesPdf('plano de la casa.pdf')])->assertCreated();
    $contact = leadsRun($this, fn () => $lead->contact()->first());
    $export = leadsRun($this, fn () => app(ExportContactData::class)->handle($this->ws, $contact));
    expect($export['leads'][0]['files'][0])->toMatchArray(['name' => 'plano de la casa.pdf', 'size' => DB::table('lead_files')->value('size')]);

    $keep = leadsContact($this, ['email' => 'queda@empresa.co']);
    leadsRun($this, fn () => app(MergeContacts::class)->handle($keep, $contact, 'manual'));
    expect(DB::table('lead_files')->value('contact_id'))->toBe($keep->id);

    leadsRun($this, fn () => app(DeleteContactData::class)->handle($this->ws, $keep->fresh()));
    expect(DB::table('lead_files')->count())->toBe(0)->and(Storage::disk('local')->allFiles('leads'))->toBe([]);
});

it('el rol agente ve y guarda solo en sus leads, y del chat que puede ver', function () {
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent);
    $lead = leadsRow($this);
    $photo = filesInChat($this, $lead);
    ($this->up)($lead, [filesPdf()], $agent)->assertNotFound();
    ($this->keep)($photo, $agent)->assertNotFound();
    ($this->up)($lead, [filesPdf()])->assertCreated();
    $id = ($this->files)($lead)[0]['id'];
    $this->actingAs($agent)->get("{$this->base}/leads/files/{$id}")->assertNotFound();
    $this->actingAs($agent)->deleteJson("{$this->base}/leads/files/{$id}")->assertNotFound();

    leadsRun($this, function () use ($lead, $agent) {
        $lead->forceFill(['owner_id' => $agent->id])->save();
        Conversation::query()->where('contact_id', $lead->contact_id)->update(['assignee_id' => $agent->id]);
    });
    ($this->keep)($photo, $agent)->assertCreated();
    // Sin una venta abierta no hay dónde guardarlo.
    leadsRun($this, fn () => $lead->fresh()->forceFill(['stage' => 'lost', 'lost_at' => now()])->save());
    expect(($this->keep)(filesInChat($this, $lead, 'otra'))->assertStatus(422)->json('message'))->toContain('venta abierta');
});

it('se ve en la página solo lo que no tiene riesgo; lo demás se baja', function () {
    $lead = leadsRow($this);
    ($this->up)($lead, [UploadedFile::fake()->image('sitio.png', 20, 20), filesPdf()])->assertCreated();
    foreach (($this->files)($lead) as $file) {
        $res = $this->get("{$this->base}/leads/files/{$file['id']}?view=1")->assertOk();
        expect($res->headers->get('Content-Disposition'))->toStartWith($file['image'] ? 'inline' : 'attachment')
            ->and($res->headers->get('X-Content-Type-Options'))->toBe('nosniff')->and($res->headers->get('Content-Security-Policy'))->toContain('sandbox');
    }
});
