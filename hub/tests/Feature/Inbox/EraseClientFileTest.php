<?php

use App\Domain\Api\Http\V1\Presenters;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Inbox\Actions\RecordPaymentReceipt;
use App\Domain\Inbox\Erase\EraseClientFile;
use App\Domain\Inbox\Erase\ErasedFile;
use App\Domain\Inbox\Erase\FileWords;
use App\Domain\Inbox\Jobs\StoreInboundMedia;
use App\Domain\Inbox\Media\InboxMedia;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Inbox\Push\FakePushNotifier;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Understanding\Actions\TranscribeVoiceNote;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Inbox\Understanding\Transcription\Transcript;
use App\Domain\Inbox\Understanding\Transcription\VoiceTranscriber;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Support\SharedContent;
use App\Domain\Notices\Models\Notice;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\AuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * «Borrar este archivo» (0.88.0, docs/diseno/equipo-en-orden.md §8.2, `EraseClientFile`): la cédula o la tarjeta que mandó un cliente se
 * va del disco, del mensaje y de donde la IA la copió; queda quién la borró, cuándo y por qué. No se borra el comprobante de un pago por
 * revisar, y lo que se estaba bajando o leyendo no vuelve.
 */
uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Bogota'));
    Storage::fake(InboxMedia::DISK);
    FakePushNotifier::install();
    Http::fake(['graph.test/*' => fn () => Http::response(['messages' => [['id' => 'wamid.OUT'.Str::random(6)]]])]);
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->chat = ($this->in)(fn () => Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'channel_account_id' => $this->wa->id,
        'status' => 'open', 'opened_at' => now(), 'last_inbound_at' => now(), 'window_expires_at' => now()->addHours(24)]));
    $this->url = "/api/w/{$this->ws->publicId()}/inbox/conversations/{$this->chat->publicId()}";
    $this->message = fn (array $payload, string $direction = 'in'): Message => ($this->in)(function () use ($payload, $direction) {
        $m = new Message;
        $m->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'conversation_id' => $this->chat->id, 'channel_account_id' => $this->wa->id, 'channel' => 'whatsapp',
            'provider' => 'meta_cloud', 'provider_message_id' => 'wamid.'.Str::random(12), 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox',
            'status' => $direction === 'in' ? 'received' : 'sent', 'payload' => $payload, 'queued_at' => now()])->save();

        return $m;
    });
    // Un archivo del cliente ya bajado. `$seen`: lo que la IA vio en él.
    $this->file = function (string $type = 'image', ?array $seen = null, array $payload = [], ?string $path = null): Message {
        $m = ($this->message)(['type' => $type, 'media' => ['id' => 'M1', 'mime' => 'image/jpeg']] + $payload + ($seen !== null ? ['vision' => ['status' => 'done'] + $seen] : []));
        ($this->in)(function () use ($m, $type, $path): void {
            $path ??= InboxMedia::putInbound($this->ws->id, 'contenido', 'image/jpeg');
            Storage::disk(InboxMedia::DISK)->put($path, 'contenido');
            MessageAttachment::query()->create(['workspace_id' => $this->ws->id, 'message_id' => $m->id, 'kind' => $type, 'mime' => 'image/jpeg', 'size' => 9, 'disk_path' => $path, 'caption' => $m->payload['text'] ?? null, 'created_at' => now()]);
        });

        return $m;
    };
    $this->att = fn (Message $m): ?MessageAttachment => ($this->in)(fn () => MessageAttachment::query()->where('message_id', $m->id)->first());
    $this->erase = fn (Message $m, array $body = [], $as = null) => $this->actingAs($as ?? $this->owner)->postJson("{$this->url}/messages/{$m->publicId()}/erase", ['reason' => 'id_document', ...$body]);
    $this->ask = fn (Message $m, $as = null) => $this->actingAs($as ?? $this->owner)->getJson("{$this->url}/messages/{$m->publicId()}/erase");
    $this->fresh = fn (Message $m): Message => ($this->in)(fn () => Message::query()->findOrFail($m->id));
    $this->cedula = ['kind' => 'document', 'description' => 'Cédula de ciudadanía colombiana número 1.012.345.678, expedida en Medellín'];
});

it('lo quita del disco, del mensaje y de la API, y deja quién lo borró y por qué', function () {
    $m = ($this->file)('image', $this->cedula, ['text' => 'Aquí va mi cédula']);
    $a = ($this->att)($m);
    $link = "/api/w/{$this->ws->publicId()}/inbox/attachments/{$a->publicId()}";
    $first = $this->actingAs($this->owner)->get($link)->assertOk();
    // El navegador no la vuelve a mostrar sin preguntar: 304 mientras exista.
    expect($first->headers->get('Cache-Control'))->toContain('no-cache')->not->toContain('max-age');
    $this->get($link, ['If-None-Match' => $first->headers->get('ETag')])->assertStatus(304);

    $row = ($this->erase)($m)->assertOk()->json('data');

    expect($row)->toMatchArray(['id' => $m->publicId(), 'type' => 'erased', 'text' => 'Aquí va mi cédula', 'attachments' => [], 'media_url' => null, 'vision' => null, 'transcript' => null])
        ->and($row['erased'])->toMatchArray(['what' => 'image', 'reason' => 'id_document', 'by' => $this->owner->name])
        ->and(Storage::disk(InboxMedia::DISK)->allFiles())->toBe([])
        ->and(($this->att)($m))->toBeNull()
        ->and(json_encode(($this->fresh)($m)->payload))->not->toContain('1.012')->not->toContain('Medell');
    $this->get($link)->assertNotFound();
    $this->get($link, ['If-None-Match' => $first->headers->get('ETag')])->assertNotFound();
    // En la API, en la lista, en un aviso y en lo que lee la IA.
    ($this->in)(function () use ($m): void {
        expect(Presenters::message(($this->fresh)($m), null, collect(), true))->toMatchArray(['type' => 'erased', 'text' => 'Aquí va mi cédula', 'attachments' => []]);
        expect(SharedContent::forAi((array) ($this->fresh)($m)->payload))->toBe("Aquí va mi cédula\n[Envió una foto y el equipo lo borró del chat por privacidad: documento de identidad]")
            ->and(MediaUnderstanding::unreadable(($this->fresh)($m)))->toBeNull()
            ->and(ChatPreview::line((array) ($this->fresh)($m)->payload))->toBe('Aquí va mi cédula');
    });
    // Quien ya lo tenía en la pantalla, aunque sea de más arriba, se entera con el chat.
    expect(collect($this->getJson($this->url)->json('events'))->firstWhere('kind', 'file_erased'))
        ->toMatchArray(['actor' => ['kind' => 'user', 'name' => $this->owner->name], 'data' => ['reason' => 'id_document', 'what' => 'image', 'message' => $m->publicId()]]);
    $list = $this->getJson("/api/w/{$this->ws->publicId()}/inbox/conversations")->json('data.0.preview');
    expect($list)->toMatchArray(['type' => 'erased', 'erased' => 'image', 'text' => 'Aquí va mi cédula']);
    // Actividad: quién, qué y por qué, sin el contenido.
    $log = AuditLog::query()->where('action', 'inbox.file_erased')->sole();
    expect($log->user_id)->toBe($this->owner->id)->and($log->changes)->toBe(['file' => 'image', 'reason' => 'id_document']);
    // Lo borró quien administra: no hay a quién avisar.
    expect(($this->in)(fn () => Notice::query()->where('kind', 'conversation.file_erased')->count()))->toBe(0);
});

it('borra también lo que escribió junto a la foto si se pide, y no vuelve por editar el mensaje', function () {
    $m = ($this->file)('image', $this->cedula, ['text' => 'Es la 1012345678 de Medellín']);
    expect(($this->ask)($m)->assertOk()->json('data'))->toMatchArray(['what' => 'image', 'state' => 'free', 'text' => 'Es la 1012345678 de Medellín', 'text_too' => true]);

    $row = ($this->erase)($m, ['text' => true])->assertOk()->json('data');
    expect($row['text'])->toBeNull()->and($row['erased']['text'])->toBeTrue()
        ->and(($this->in)(fn () => ChatPreview::line((array) ($this->fresh)($m)->payload)))->toBe('Mandó una foto que el equipo borró');

    // Ya no hay nada que borrar, ni otra vez.
    ($this->erase)($m)->assertStatus(409)->assertJsonPath('code', 'erase_gone');
    ($this->ask)($m)->assertStatus(409);
});

it('lo borra de donde la IA lo copió y deja lo que el cliente dijo por aparte', function () {
    ($this->message)(['type' => 'text', 'text' => 'Hola, quiero la pintura blanca para una sala de 20 metros en Envigado']);
    $m = ($this->file)('image', $this->cedula);
    $this->travel(2)->minutes();
    $ids = ($this->in)(function () use ($m) {
        $turn = AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'inbound_message_id' => $m->id, 'mode' => 'suggest', 'status' => 'suggested',
            'suggestion' => 'Gracias, ya tengo tu cédula 1012345678. ¿Te la enviamos a Envigado?',
            'tool_calls' => [['name' => 'save_field', 'input' => ['value' => '1012345678'], 'output' => '{"ok":true,"saved":"1.012.345.678","total":20}', 'error' => null]],
            'validation' => ['ask_team' => Crypt::encryptString((string) json_encode([['question' => '¿Vale la cédula 1012345678?', 'context' => null, 'options' => [], 'reusable' => false]]))], 'basis' => null]);
        $note = fn (?string $who, string $body) => ConversationNote::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'user_id' => $who, 'body' => $body])->id;
        $score = ConversationScore::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'contact_id' => $this->contact->id, 'latest' => true, 'score' => 3, 'resolution' => 'ai', 'sentiment' => 'neutral',
            'reason' => 'Mandó su cédula 1.012.345.678 y nadie le confirmó', 'window_from' => now()->subHour(), 'window_until' => now(), 'scored_at' => now()]);
        $lesson = AgentLesson::query()->create(['workspace_id' => $this->ws->id, 'lesson' => 'No pidas la cédula', 'kind' => 'behavior', 'status' => 'active', 'source' => 'correction', 'conversation_id' => $this->chat->id,
            'lesson_hash' => 'h1', 'example' => ['customer' => '[Envió un documento: Cédula de ciudadanía colombiana número 1.012.345.678]', 'ai' => 'Gracias']]);
        $training = AgentTraining::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'status' => 'chat', 'conversation_id' => $this->chat->id,
            'context' => ['kind' => 'turn', 'customer' => 'Cédula 1012345678', 'reply' => 'Gracias']]);
        $case = AgentTestCase::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Manda la cédula 1012345678', 'messages' => ['Mi cédula es 1012345678', '¿Llega a Envigado?'], 'criteria' => [], 'status' => 'active',
            'origin' => 'chat', 'source_conversation_id' => $this->chat->id]);
        $run = AgentActionRun::query()->create(['workspace_id' => $this->ws->id, 'action_id' => (string) Str::ulid(), 'action_key' => 'registrar', 'action_name' => 'Registrar', 'kind' => 'write', 'conversation_id' => $this->chat->id,
            'status' => 'awaiting_confirmation', 'input' => ['cedula' => 1012345678, 'ciudad' => 'Envigado'], 'output' => null, 'is_test' => false]);
        $question = TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'question' => '¿Sirve la cédula 1.012.345.678?', 'context' => null, 'options' => null, 'reusable' => false, 'status' => 'pending']);
        $asks = fn (string $status, ?string $answer): string => TeamQuestion::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'kind' => 'approval', 'reusable' => false, 'status' => $status,
            'question' => 'Registrar. Cédula: 1.012.345.678, Ciudad: Envigado', 'answer' => $answer, 'proposal' => ['action' => null, 'key' => 'registrar', 'name' => 'Registrar', 'type' => 'http', 'kind' => 'write', 'version' => 'v1',
                'system' => 'erp.test', 'values' => ['cedula' => '1012345678', 'ciudad' => 'Envigado'], 'fields' => [['key' => 'cedula', 'label' => 'Cédula', 'type' => 'string', 'options' => [], 'value' => '1012345678',
                    'text' => '1012345678', 'required' => true, 'editable' => true]]]])->id;
        $approvals = [$asks('pending', null), $asks('answered', 'Listo. Cédula: 1.012.345.678')];
        $memory = ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'pending' => 'Confirmar la cédula 1012345678', 'facts' => [
            ['text' => 'Su sala tiene 20 metros y está en Envigado', 'quote' => 'una sala de 20 metros en Envigado'],
            ['text' => 'Su cédula es 1.012.345.678', 'quote' => 'número 1.012.345.678'],
        ]]);
        $merge = ContactMerge::query()->create(['workspace_id' => $this->ws->id, 'winner_id' => $this->contact->id, 'loser_id' => (string) Str::ulid(), 'reason' => 'manual',
            'snapshot' => ['memory' => ['winner' => $memory->getAttributes(), 'loser' => $memory->getAttributes()]]]);
        $this->contact->forceFill(['custom_attributes' => ['documento' => '1012345678', 'ciudad' => 'Envigado'],
            'ai_attributes' => ['documento' => ['v' => '1012345678', 'at' => 'x', 'c' => $this->chat->publicId()], 'ciudad' => ['v' => 'Envigado', 'at' => 'x', 'c' => $this->chat->publicId()]]])->save();
        $lead = Lead::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'stage' => 'new',
            'brief' => ['need' => ['value' => 'pintura blanca', 'quote' => 'la pintura blanca', 'by' => 'ai'], 'city' => ['value' => '1012345678', 'quote' => 'x', 'by' => 'ai'], 'zone' => ['value' => '1012345678', 'quote' => null, 'by' => 'user']]]);
        $notice = Notice::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'kind' => 'conversation.assigned', 'title' => 'Ana te escribió', 'body' => 'Foto: cédula 1.012.345.678', 'subject_type' => 'conversation', 'subject_id' => $this->chat->id]);
        $this->chat->forceFill(['handoff_summary' => 'Quiere pintura blanca. Mandó su cédula 1012345678.'])->save();
        Cache::put(RedisKey::for($this->ws->id, 'inbox:recap:'.$this->chat->id.':'.$m->id), ['recap' => ['wants' => 'cédula 1012345678', 'status' => 'x']], 600);

        return ['turn' => $turn->id, 'ia' => $note(null, 'Mandó la cédula 1012345678 y quiere pintura blanca'), 'persona' => $note($this->owner->id, 'Su cédula es 1012345678'), 'score' => $score->id, 'lesson' => $lesson->id,
            'training' => $training->id, 'case' => $case->id, 'run' => $run->id, 'question' => $question->id, 'approvals' => $approvals, 'memory' => $memory->id, 'merge' => $merge->id, 'lead' => $lead->id, 'notice' => $notice->id];
    });

    ($this->erase)($m)->assertOk();

    ($this->in)(function () use ($ids, $m): void {
        $turn = AgentTurn::query()->findOrFail($ids['turn']);
        // Lo que iba a responder no se ofrece a medias.
        expect($turn->suggestion)->toBeNull()
            ->and($turn->tool_calls[0]['input'])->toBe(['value' => ''])
            ->and($turn->tool_calls[0]['output'])->toBe('{"ok":true,"saved":"","total":20}')
            ->and(Crypt::decryptString($turn->validation['ask_team']))->toContain('¿Vale la cédula •••?')->not->toContain('1012')
            ->and(ConversationNote::query()->findOrFail($ids['ia'])->body)->toBe('Mandó la cédula ••• y quiere pintura blanca')
            // La de una persona es suya.
            ->and(ConversationNote::query()->findOrFail($ids['persona'])->body)->toBe('Su cédula es 1012345678')
            ->and(ConversationScore::query()->findOrFail($ids['score'])->reason)->toBe('Mandó su cédula ••• y nadie le confirmó')
            ->and(AgentLesson::query()->findOrFail($ids['lesson']))->lesson->toBe('No pidas la cédula')->example->customer->not->toContain('1.012')
            ->and(AgentTraining::query()->findOrFail($ids['training'])->context['customer'])->toBe('Cédula •••')
            ->and(AgentTestCase::query()->findOrFail($ids['case']))->messages->toBe(['Mi cédula es •••', '¿Llega a Envigado?'])->name->toBe('Manda la cédula •••')
            ->and(AgentActionRun::query()->findOrFail($ids['run']))->status->toBe('expired')->input->toBe(['cedula' => null, 'ciudad' => 'Envigado'])
            ->and(TeamQuestion::query()->findOrFail($ids['question'])->question)->toBe('¿Sirve la cédula •••?')
            // Lo que esperaba permiso para hacerse con ese dato ya no se hace; lo que se hizo queda, sin él.
            ->and(TeamQuestion::query()->findOrFail($ids['approvals'][0]))->status->toBe('canceled')->question->toBe('Registrar. Cédula: •••, Ciudad: Envigado')
            ->and(TeamQuestion::query()->findOrFail($ids['approvals'][1]))->status->toBe('answered')->answer->toBe('Listo. Cédula: •••')
            ->and((string) json_encode(TeamQuestion::query()->findMany($ids['approvals'])->pluck('proposal')))->not->toContain('1012345678')->toContain('Envigado')
            ->and(ContactMemory::query()->findOrFail($ids['memory']))->texts()->toBe(['Su sala tiene 20 metros y está en Envigado'])->pending->toBe('Confirmar la cédula •••')
            ->and($this->contact->fresh()->custom_attributes)->toBe(['ciudad' => 'Envigado'])
            ->and(array_keys((array) $this->contact->fresh()->ai_attributes))->toBe(['ciudad'])
            // Lo que puso una persona en la ficha se queda.
            ->and(array_keys((array) Lead::query()->findOrFail($ids['lead'])->brief))->toBe(['need', 'zone'])
            ->and(Notice::query()->findOrFail($ids['notice'])->body)->toBe('Foto: cédula •••')
            ->and(Conversation::query()->findOrFail($this->chat->id)->handoff_summary)->toBe('Quiere pintura blanca. Mandó su cédula •••.')
            ->and(Cache::get(RedisKey::for($this->ws->id, 'inbox:recap:'.$this->chat->id.':'.$m->id)))->toBeNull();
        $snapshot = (array) ContactMerge::query()->findOrFail($ids['merge'])->snapshot;
        expect((new ContactMemory)->setRawAttributes($snapshot['memory']['loser'])->texts())->toBe(['Su sala tiene 20 metros y está en Envigado']);
    });
});

it('reconoce lo que decía el archivo aunque esté escrito de otra forma', function () {
    $words = FileWords::of(['Me llamo Pedro Pérez y mi cuenta de ahorros es la 3001 2345 6789 de Bancolombia', '85000.00'], ['Ana Gómez', 'Quiero la cuenta de cobro']);
    expect($words->strike('Se llama PEDRO PEREZ'))->toBe('Se llama •••')
        ->and($words->strike('Cuenta terminada en 6789'))->toBe('Cuenta terminada en •••')
        ->and($words->strike('Pagó $85.000 hoy'))->toBe('Pagó $••• hoy')
        ->and($words->strike('Dijo que su cuenta de ahorros es la nueva'))->toBe('Dijo que su ••• la nueva')
        ->and($words->strike('Quiere la cuenta de cobro de 2026 por $90.000'))->toBe('Quiere la cuenta de cobro de 2026 por $90.000')
        ->and($words->strike('300123456789'))->toBe('')
        // Un identificador no se rompe porque tenga esas cifras.
        ->and($words->strikeIn(['id' => 'cnv_01MA6789KQ6789', 'n' => 85000, 'ok' => true]))->toBe(['id' => 'cnv_01MA6789KQ6789', 'n' => null, 'ok' => true]);
    // Si el cliente lo dijo por aparte, no salió del archivo.
    expect(FileWords::of(['Cédula 1012345678'], ['Mi cédula es 1.012.345.678'])->strike('Cédula 1012345678'))->toBe('Cédula 1012345678');
});

it('no borra el comprobante de un pago por revisar hasta que se resuelva', function () {
    $receipt = ['kind' => 'payment_receipt', 'description' => 'Comprobante de transferencia', 'receipt' => ['amount' => '85000.00', 'currency' => 'COP', 'bank' => 'Bancolombia', 'reference' => 'M1234567']];
    [$site] = $this->connectedSite($this->ws);
    $order = ($this->in)(fn () => Order::query()->create(['workspace_id' => $this->ws->id, 'site_id' => $site->id, 'external_id' => '1055', 'number' => '1055', 'contact_id' => $this->contact->id, 'status' => 'on-hold',
        'is_paid' => false, 'currency' => 'COP', 'subtotal' => '85000.00', 'total' => '85000.00', 'total_ws' => '85000.00', 'refunded' => '0.00', 'created_at' => now()->subHour()]));
    $m = ($this->file)('image', $receipt);

    $ask = ($this->ask)($m)->assertOk()->json('data');
    expect($ask['state'])->toBe('hold')->and($ask['state_text'])->toContain('#1055')->toContain('85.000');
    // Ni diciendo que ya lo revisó.
    ($this->erase)($m, ['reviewed' => true])->assertStatus(409)->assertJsonPath('code', 'erase_hold');
    expect(($this->att)($m))->not->toBeNull()->and(($this->fresh)($m)->payload)->toHaveKey('vision');

    // El de otro valor pide decir que ya se revisó.
    $other = ($this->file)('image', ['receipt' => ['amount' => '20000.00', 'currency' => 'COP']] + $receipt);
    expect(($this->ask)($other)->json('data.state'))->toBe('check');
    ($this->erase)($other)->assertStatus(409)->assertJsonPath('code', 'erase_check');
    ($this->erase)($other, ['reviewed' => true])->assertOk();

    // Con el pedido pagado, ya se puede.
    ($this->in)(fn () => $order->forceFill(['is_paid' => true, 'status' => 'processing', 'paid_at' => now()])->save());
    expect(($this->ask)($m)->json('data.state'))->toBe('free');
    ($this->erase)($m, ['reason' => 'card'])->assertOk();
});

it('el comprobante de un cobro, del saldo de una cita y uno que nadie esperaba', function () {
    $receipt = fn (?string $amount): array => ['kind' => 'payment_receipt', 'description' => 'Comprobante', 'receipt' => array_filter(['amount' => $amount, 'currency' => 'COP'])];
    // Sin nada registrado: se puede si dice que ya lo revisó.
    $alone = ($this->file)('image', $receipt('50000.00'));
    expect(($this->ask)($alone)->json('data.state'))->toBe('check');

    $link = ($this->in)(fn () => PaymentLink::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'manual', 'contact_id' => $this->contact->id, 'conversation_id' => $this->chat->id, 'kind' => 'custom', 'concept' => 'Anticipo de obra',
        'amount' => '50000.00', 'currency' => 'COP', 'status' => 'pending', 'created_via' => 'panel']));
    $ask = ($this->ask)($alone)->json('data');
    expect($ask['state'])->toBe('hold')->and($ask['state_text'])->toContain('Anticipo de obra');
    // Si no se alcanza a leer cuánto dice, espera lo mismo; y una foto que la IA no miró pide decir que no es el comprobante.
    expect(($this->ask)(($this->file)('image', $receipt(null)))->json('data.state'))->toBe('hold')
        ->and(($this->ask)(($this->file)('image'))->json('data.state'))->toBe('check')
        ->and(($this->ask)(($this->file)('image', $this->cedula))->json('data.state'))->toBe('free');
    ($this->in)(fn () => $link->forceFill(['status' => 'paid', 'paid_at' => now(), 'paid_amount' => '50000.00'])->save());
    expect(($this->ask)($alone)->json('data.state'))->toBe('free');

    ($this->in)(fn () => (new Appointment)->forceFill(['workspace_id' => $this->ws->id, 'contact_id' => $this->contact->id, 'service_id' => (string) Str::ulid(), 'staff_id' => (string) Str::ulid(), 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(),
        'status' => 'confirmed', 'channel' => 'panel', 'payment_status' => 'paid', 'price' => '30000.00', 'currency' => 'COP', 'total' => '100000.00', 'balance_due' => '70000.00'])->save());
    expect(($this->ask)(($this->file)('image', $receipt('70000.00')))->json('data.state_text'))->toContain('saldo de su cita');
});

it('quien confirmó el pago con esa foto la puede borrar, y se van la nota y el monto que salieron de ella', function () {
    $m = ($this->file)('image', ['kind' => 'payment_receipt', 'description' => 'Comprobante', 'receipt' => ['amount' => '85000.00', 'currency' => 'COP', 'bank' => 'Nequi', 'reference' => 'M1234567']]);
    ($this->in)(function () use ($m): void {
        app(RecordPaymentReceipt::class)->handle($m);
        ConversationEvent::record($this->ws->id, $this->chat->id, 'payment_confirmed', $this->owner->id, ['receipt' => $m->publicId(), 'number' => '1055']);
        expect(ConversationNote::query()->sole()->body)->toContain('Nequi')->toContain('M1234567');
    });
    ($this->erase)($m, ['reason' => 'card'])->assertOk();
    ($this->in)(function () use ($m): void {
        expect(ConversationNote::query()->count())->toBe(0)
            ->and(ConversationEvent::query()->where('kind', 'payment_receipt')->sole()->data)->toBe(['message' => $m->publicId()])
            ->and(Notice::query()->where('kind', 'inbox.payment_receipt')->get()->every(fn (Notice $n) => ! str_contains((string) $n->body, '85.000')))->toBeTrue();
    });
});

it('una respuesta por aprobar que repite lo del archivo ya no se puede mandar', function () {
    $m = ($this->file)('image', $this->cedula);
    $turn = ($this->in)(function () use ($m) {
        $turn = AgentTurn::query()->create(['workspace_id' => $this->ws->id, 'conversation_id' => $this->chat->id, 'inbound_message_id' => $m->id, 'mode' => 'auto', 'status' => 'awaiting_approval', 'approval_status' => 'pending',
            'approval_topic' => 'price', 'approval_due_at' => now()->addHour(), 'suggestion' => 'Anoté tu cédula 1012345678', 'tool_calls' => []]);
        $this->chat->forceFill(['ai_review_turn_id' => $turn->id, 'ai_hold' => 'review', 'ai_mode' => 'auto'])->save();

        return $turn;
    });
    ($this->erase)($m)->assertOk();
    ($this->in)(function () use ($turn): void {
        expect(AgentTurn::query()->findOrFail($turn->id))->approval_status->toBe('discarded')->suggestion->toBeNull()
            ->and(Conversation::query()->findOrFail($this->chat->id)->ai_review_turn_id)->toBeNull();
    });
});

it('lo que se estaba bajando cuando lo borraron no queda suelto en el disco', function () {
    $m = ($this->message)(['type' => 'image', 'media' => ['url' => 'https://93.184.216.34/f.jpg', 'mime' => 'image/jpeg']]);
    $a = ($this->in)(fn () => MessageAttachment::query()->create(['workspace_id' => $this->ws->id, 'message_id' => $m->id, 'kind' => 'image', 'mime' => 'image/jpeg', 'created_at' => now()]));
    Http::fake(['https://93.184.216.34/*' => function () use ($m) {
        ($this->in)(fn () => app(EraseClientFile::class)->handle($this->ws, $this->chat, $m, $this->owner->id, 'private_photo'));

        return Http::response('jpeg', 200, ['Content-Type' => 'image/jpeg']);
    }]);
    ($this->in)(fn () => (new StoreInboundMedia($this->ws->id, $a->id))->handle());
    expect(($this->fresh)($m)->payload)->toHaveKey('erased')->not->toHaveKeys(['media', 'media_problem'])
        ->and(Storage::disk(InboxMedia::DISK)->allFiles())->toBe([]);
});

it('ni lo que la IA estaba oyendo vuelve a escribirse', function () {
    config(['igr-ai.media.transcription.provider' => 'local']);
    $m = ($this->file)('audio', null, ['transcript' => ['status' => 'pending']]);
    app()->instance(VoiceTranscriber::class, new class(fn () => ($this->erase)($m, ['reason' => 'mistake'])->assertOk()) implements VoiceTranscriber
    {
        public function __construct(private readonly Closure $while) {}

        public function transcribe(string $bytes, string $mime, string $language, int $maxSeconds): Transcript
        {
            ($this->while)();

            return new Transcript('Mi clave del banco es 4455', 'local', 'es');
        }
    });
    $a = ($this->att)($m);
    ($this->in)(fn () => app(TranscribeVoiceNote::class)->handle($m, $a));
    expect(($this->fresh)($m)->payload)->not->toHaveKey('transcript')->toHaveKey('erased')
        ->and(Storage::disk(InboxMedia::DISK)->allFiles())->toBe([]);
});

it('una reacción o la copia del historial que llegan después no lo devuelven', function () {
    $m = ($this->file)('image', $this->cedula);
    ($this->erase)($m)->assertOk();
    $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2222', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '1111'], 'contacts' => [['wa_id' => '573001234567', 'profile' => ['name' => 'Ana']]],
        'messages' => [['from' => '573001234567', 'id' => 'wamid.REACT', 'timestamp' => (string) now()->getTimestamp(), 'type' => 'reaction', 'reaction' => ['message_id' => $m->provider_message_id, 'emoji' => '👍']]],
    ]]]]]]);
    $this->call('POST', '/webhooks/meta', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', (string) $body, 'meta-app-secret')], $body)->assertOk();
    expect(($this->fresh)($m)->payload)->toHaveKeys(['erased', 'reaction'])->not->toHaveKey('media');
    ($this->in)(function () use ($m): void {
        MediaUnderstanding::record($m, MediaUnderstanding::VISION, ['status' => 'done', 'description' => 'cédula']);
        InboxMedia::recordProblem($m, ['code' => 'download']);
        expect(ErasedFile::gone((array) ($this->fresh)($m)->payload))->toBeTrue()->and(($this->fresh)($m)->payload)->not->toHaveKeys(['vision', 'media_problem']);
    });
});

it('no rompe el de otro mensaje que usa el mismo archivo', function () {
    $one = ($this->file)();
    $path = ($this->att)($one)->getAttribute('disk_path');
    $two = ($this->file)('image', null, [], $path);
    ($this->erase)($one)->assertOk();
    $this->get("/api/w/{$this->ws->publicId()}/inbox/attachments/".($this->att)($two)->publicId())->assertOk();
    ($this->erase)($two)->assertOk();
    expect(Storage::disk(InboxMedia::DISK)->exists($path))->toBeFalse();
});

it('si el disco no deja, no cambia nada y lo dice', function () {
    $m = ($this->file)('image', $this->cedula);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->andReturnFalse();
    $disk->shouldReceive('exists')->andReturnTrue();
    Storage::set(InboxMedia::DISK, $disk);
    ($this->erase)($m)->assertStatus(503)->assertJsonPath('code', 'erase_disk');
    expect(($this->fresh)($m)->payload)->toHaveKeys(['media', 'vision'])->not->toHaveKey('erased')
        ->and(($this->att)($m))->not->toBeNull()
        ->and(AuditLog::query()->where('action', 'inbox.file_erased')->exists())->toBeFalse();
});

it('lo puede borrar quien ve el chat; si no administra, avisa a quienes administran', function () {
    $m = ($this->file)('document', $this->cedula);
    $agent = $this->addMember($this->ws, WorkspaceRole::Agent, true);
    ($this->erase)($m, [], $agent)->assertNotFound();
    ($this->erase)($m, [], $this->addMember($this->ws, WorkspaceRole::Viewer, true))->assertForbidden();
    ($this->in)(fn () => $this->chat->forceFill(['assignee_id' => $agent->id])->save());
    ($this->erase)($m, ['reason' => 'otra'], $agent)->assertStatus(422);
    $row = ($this->erase)($m, ['reason' => 'other', 'note' => ' Era de otra persona '], $agent)->assertOk()->json('data.erased');
    expect($row)->toMatchArray(['what' => 'document', 'reason' => 'other', 'note' => 'Era de otra persona', 'by' => $agent->name]);
    $notice = ($this->in)(fn () => Notice::query()->where('kind', 'conversation.file_erased')->get());
    expect($notice->pluck('user_id')->all())->toBe([$this->owner->id])
        ->and($notice[0]->title)->toBe("{$agent->name} borró un documento del chat de Ana")
        ->and($notice[0]->body)->toBe('Motivo: otro motivo. No se puede recuperar.');

    // Lo que mandó el negocio, un texto o el mensaje de otro chat no son un archivo del cliente.
    ($this->erase)(($this->message)(['type' => 'image', 'media' => ['type' => 'image', 'filename' => 'x.jpg']], 'out'))->assertNotFound();
    ($this->erase)(($this->message)(['type' => 'text', 'text' => 'Hola']))->assertStatus(409);
});
