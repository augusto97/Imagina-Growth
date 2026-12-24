<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentVersion;
use App\Domain\Messaging\Actions\JoinSplitAccounts;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\ChannelAccountMerge;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Messaging\Support\MessagingFixtures;

/*
 * Los números y las páginas que quedaron en dos cuentas al volver a conectarlos (0.77.0, `igr:channels:repair-splits`): se
 * unen por tandas en la que está conectada, sin mezclar otros números ni otros negocios, sin despertar a la IA y se puede
 * deshacer.
 */

uses(MessagingFixtures::class);

beforeEach(function () {
    $this->setUpMessaging();
    $this->in = fn (callable $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    // `$this->wa` es la que se desconectó; al volver a conectar el mismo número, el hub creaba otra.
    $this->account = fn (array $more = [], ?object $ws = null): ChannelAccount => app(CurrentWorkspace::class)->run($ws ?? $this->ws, fn () => ChannelAccount::query()->create($more + [
        'workspace_id' => ($ws ?? $this->ws)->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'status' => 'active', 'external_id' => '1111', 'identity' => '+57 300 0000000',
        'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-nuevo']]));
    $this->old = tap($this->wa)->forceFill(['status' => 'disconnected', 'is_default' => false, 'config' => ['waba_id' => '2222', 'phone_number_id' => '1111', 'access_token' => 'EAAB-viejo']]);
    ($this->in)(fn () => $this->old->save());
    $this->new = ($this->account)(['is_default' => true]);
    $this->row = function (string $table, ChannelAccount $account, array $more): string {
        $id = (string) Str::ulid();
        DB::table($table)->insert($more + ['id' => $id, 'workspace_id' => $account->workspace_id, 'channel_account_id' => $account->id, 'created_at' => now()->subMonth(), 'updated_at' => now()->subMonth()]);

        return $id;
    };
    $this->person = fn (string $name): string => ($this->in)(fn () => Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => $name])->id);
    $this->message = fn (ChannelAccount $account, ?string $chat, string $contact, string $at, string $direction = 'in'): string => ($this->row)('messages', $account,
        ['conversation_id' => $chat, 'contact_id' => $contact, 'channel' => 'whatsapp', 'direction' => $direction, 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'sent', 'created_at' => $at]);
    $this->repair = fn (array $options = []) => $this->artisan('igr:channels:repair-splits', $options)->assertSuccessful();
    $this->owner_of = fn (string $table, string $id): ?string => DB::table($table)->where('id', $id)->value('channel_account_id');
});

it('toda tabla que guarda la cuenta de un canal tiene decidido qué pasa al unir dos', function () {
    $tables = collect(DB::select("SELECT table_name AS t FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name LIKE '%channel\\_account\\_id'"))->pluck('t');
    // Si esta falla, agrega la tabla nueva a una de las listas de `App\Domain\Messaging\Actions\JoinSplitAccounts`.
    expect($tables->diff([...JoinSplitAccounts::MOVE, ...array_keys(JoinSplitAccounts::MOVE_UNLESS), ...JoinSplitAccounts::OWN])->values()->all())->toBe([]);
});

it('une los chats, los mensajes, las plantillas y las reglas de la vieja en la que está conectada, y se puede deshacer', function () {
    Queue::fake();
    $luis = ($this->person)('Luis');
    $ana = $this->contact->id;
    // Luis solo escribió a la vieja; Ana, a las dos.
    $onlyOld = ($this->row)('conversations', $this->old, ['contact_id' => $luis, 'status' => 'open', 'unread_count' => 2, 'ai_mode' => 'auto', 'assignee_id' => $this->owner->id, 'last_inbound_at' => '2026-09-01 10:00:00', 'last_message_at' => '2026-09-01 10:00:00', 'awaiting_since' => '2026-09-01 10:00:00']);
    $anaOld = ($this->row)('conversations', $this->old, ['contact_id' => $ana, 'status' => 'open', 'unread_count' => 3, 'ai_mode' => 'auto', 'assignee_id' => $this->owner->id, 'labels' => '["mayorista"]', 'handoff_summary' => encrypt('Pidió hablar con Ana'),
        'last_inbound_at' => '2026-09-02 10:00:00', 'last_message_at' => '2026-09-02 10:00:00', 'awaiting_since' => '2026-09-02 10:00:00']);
    $anaNew = ($this->row)('conversations', $this->new, ['contact_id' => $ana, 'status' => 'closed', 'ai_mode' => 'off', 'last_inbound_at' => '2026-10-02 10:00:00', 'last_outbound_at' => '2026-10-02 11:00:00', 'last_message_at' => '2026-10-02 11:00:00']);
    $m1 = ($this->message)($this->old, $onlyOld, $luis, '2026-09-01 10:00:00');
    $m2 = ($this->message)($this->old, $anaOld, $ana, '2026-09-02 10:00:00');
    $m3 = ($this->message)($this->new, $anaNew, $ana, '2026-10-02 10:00:00');
    $campaign = ($this->message)($this->old, null, $luis, '2026-08-01 10:00:00', 'out');
    // La plantilla repetida queda en una y la que solo estaba en la vieja pasa marcada: en Meta ya no existe.
    $template = fn (ChannelAccount $a, string $name): string => ($this->row)('wa_templates', $a, ['name' => $name, 'language' => 'es', 'category' => 'UTILITY', 'status' => 'APPROVED', 'components' => '[]', 'meta_template_id' => Str::random(8), 'synced_at' => now()]);
    [$waOld, $waNew, $waGone] = [$template($this->old, 'pedido'), $template($this->new, 'pedido'), $template($this->old, 'vieja')];
    $linked = (string) Str::ulid();
    DB::table('templates')->insert(['id' => $linked, 'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'name' => 'Pedido', 'wa_template_id' => $waOld]);
    $link = ($this->row)('whatsapp_links', $this->old, ['name' => 'QR', 'code' => 'abc123', 'message' => 'Hola']);
    $campaignRow = ($this->row)('campaigns', $this->old, ['name' => 'Navidad', 'channel' => 'whatsapp', 'audience' => '{}']);
    // El comentario está en las dos: queda el que ya se respondió.
    $comment = fn (ChannelAccount $a, string $id, ?string $replied): string => ($this->row)('social_comments', $a, ['network' => 'facebook', 'external_id' => $id, 'author_id' => '9', 'commented_at' => now(), 'replied_at' => $replied]);
    [$answered, $repeated, $onlyComment] = [$comment($this->old, 'c1', '2026-09-03 10:00:00'), $comment($this->new, 'c1', null), $comment($this->old, 'c2', null)];
    // Reglas de la bandeja y de la IA que nombran la cuenta.
    ($this->in)(function () {
        $this->ws->forceFill(['settings' => ['inbox' => ['rules' => [['when' => ['account' => $this->old->publicId()], 'team' => 'x']]]]])->save();
        DB::table('ai_agent_settings')->updateOrInsert(['workspace_id' => $this->ws->id], ['routing' => json_encode([['conditions' => ['accounts' => [$this->old->publicId()]]]])]);
        AgentVersion::query()->create(['workspace_id' => $this->ws->id, 'number' => 1, 'snapshot' => ['routing' => [['conditions' => ['accounts' => [$this->old->publicId()]]]], 'name' => 'Sofía'], 'published_at' => now()]);
    });

    ($this->repair)();

    $chat = DB::table('conversations')->where('id', $anaNew)->first();
    $of = fn (string $table, string ...$ids) => array_values(array_unique(array_map(fn ($id) => ($this->owner_of)($table, $id), $ids)));
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->toBeNull()
        ->and($of('conversations', $onlyOld, $anaNew))->toBe([$this->new->id])->and(DB::table('conversations')->where('id', $anaOld)->exists())->toBeFalse()
        ->and($of('messages', $m1, $m2, $m3, $campaign))->toBe([$this->new->id])->and(DB::table('messages')->where('id', $m2)->value('conversation_id'))->toBe($anaNew)
        // Lo de ahora manda: el chat viejo no vuelve abierto, sin leer ni esperando respuesta. Quién lo atiende y sus etiquetas, sí.
        ->and([$chat->status, $chat->unread_count, $chat->awaiting_since, $chat->ai_mode, $chat->assignee_id, $chat->labels])->toBe(['closed', 0, null, 'off', $this->owner->id, '["mayorista"]'])
        ->and(DB::table('templates')->where('id', $linked)->value('wa_template_id'))->toBe($waNew)
        ->and(DB::table('wa_templates')->where('channel_account_id', $this->new->id)->orderBy('name')->pluck('status', 'id')->all())->toBe([$waNew => 'APPROVED', $waGone => 'DELETED'])
        ->and([($this->owner_of)('whatsapp_links', $link), ($this->owner_of)('campaigns', $campaignRow), ($this->owner_of)('social_comments', $answered), ($this->owner_of)('social_comments', $onlyComment)])->toBe(array_fill(0, 4, $this->new->id))
        ->and(DB::table('social_comments')->where('id', $repeated)->exists())->toBeFalse()
        ->and((string) DB::table('workspaces')->where('id', $this->ws->id)->value('settings'))->toContain($this->new->publicId())->not->toContain($this->old->id)
        ->and((string) DB::table('ai_agent_settings')->where('workspace_id', $this->ws->id)->value('routing'))->toContain($this->new->publicId())->not->toContain($this->old->id)
        ->and(($this->in)(fn () => AgentVersion::query()->sole()->snapshot))->toBe(['routing' => [['conditions' => ['accounts' => [$this->new->publicId()]]]], 'name' => 'Sofía'])
        ->and(DB::table('audit_logs')->where('action', 'channel.joined')->count())->toBe(1);
    // La IA no responde nada por haberlos unido, y la constancia no lleva textos ni el token.
    Queue::assertNothingPushed();
    $record = (string) DB::table('channel_account_merges')->pluck('snapshot')->implode('');
    expect($record)->not->toContain('handoff_summary":"')
        ->and(json_encode(($this->in)(fn () => ChannelAccountMerge::query()->get()->pluck('snapshot.account.config')->filter()->map(fn ($c) => decrypt($c, false))->values())))->not->toContain('EAAB');

    // Repetirlo no cambia nada.
    $merges = DB::table('channel_account_merges')->count();
    ($this->repair)();
    expect(DB::table('channel_account_merges')->count())->toBe($merges);

    ($this->repair)(['--undo' => $this->old->publicId()]);
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->old->id)?->status)->toBe('disconnected')
        ->and($of('conversations', $onlyOld, $anaOld))->toBe([$this->old->id])->and($of('messages', $m1, $m2, $campaign))->toBe([$this->old->id])
        ->and(($this->owner_of)('messages', $m3))->toBe($this->new->id)->and(DB::table('messages')->where('id', $m2)->value('conversation_id'))->toBe($anaOld)
        ->and(DB::table('conversations')->where('id', $anaOld)->value('status'))->toBe('open')->and(($this->owner_of)('conversations', $anaNew))->toBe($this->new->id);
    // Y no se vuelven a unir solas.
    ($this->repair)();
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->not->toBeNull();
});

it('una mejora de las automatizaciones que espera respuesta pasa a nombrar la que queda', function () {
    $id = strtoupper((string) Str::ulid());
    $step = ['id' => 'wa1', 'type' => 'send_whatsapp', 'config' => ['template_key' => 'wa_abandoned_cart_1', 'channel_account_id' => $this->old->publicId()]];
    DB::table('flow_suggestions')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'flow_id' => (string) Str::ulid(), 'rule' => 'single_try', 'week' => now()->startOfWeek()->toDateString(), 'status' => 'open', 'base_version_id' => (string) Str::ulid(),
        'change' => json_encode(['graph' => ['nodes' => [$step], 'edges' => []], 'marks' => ['added' => ['wa1'], 'changed' => [], 'removed' => []], 'templates' => []]), 'score' => 1, 'created_at' => now(), 'updated_at' => now()]);

    ($this->repair)();

    // Con el número viejo, «Aplicar» publicaría un paso que ya no tiene por dónde salir.
    expect((string) DB::table('flow_suggestions')->where('id', $id)->value('change'))->toContain($this->new->publicId())->not->toContain($this->old->id);
});

it('si lo último que se habló fue por la vieja, queda ese chat, y también se deshace', function () {
    $chat = fn (ChannelAccount $a, string $at): string => ($this->row)('conversations', $a, ['contact_id' => $this->contact->id, 'status' => 'open', 'unread_count' => 1, 'last_inbound_at' => $at, 'last_message_at' => $at, 'awaiting_since' => $at]);
    [$old, $new] = [$chat($this->old, '2026-10-05 10:00:00'), $chat($this->new, '2026-10-01 10:00:00')];
    [$mOld, $mNew] = [($this->message)($this->old, $old, $this->contact->id, '2026-10-05 10:00:00'), ($this->message)($this->new, $new, $this->contact->id, '2026-10-01 10:00:00')];
    ($this->repair)();
    expect(DB::table('conversations')->pluck('channel_account_id', 'id')->all())->toBe([$old => $this->new->id])->and(DB::table('conversations')->value('unread_count'))->toBe(2)
        ->and(DB::table('messages')->where('conversation_id', $old)->where('channel_account_id', $this->new->id)->count())->toBe(2);

    ($this->repair)(['--undo' => $this->old->publicId()]);
    expect([($this->owner_of)('conversations', $old), ($this->owner_of)('conversations', $new), ($this->owner_of)('messages', $mOld), ($this->owner_of)('messages', $mNew)])->toBe([$this->old->id, $this->new->id, $this->old->id, $this->new->id])
        ->and(DB::table('messages')->where('id', $mNew)->value('conversation_id'))->toBe($new);
});

it('va por tandas: lo que no alcanza queda para la próxima vuelta y la vieja sigue hasta terminar', function () {
    foreach (range(1, 5) as $i) {
        $person = ($this->person)("Persona {$i}");
        ($this->message)($this->old, ($this->row)('conversations', $this->old, ['contact_id' => $person]), $person, '2026-09-01 10:00:00');
    }
    ($this->repair)(['--limit' => 3]);
    expect(DB::table('conversations')->where('channel_account_id', $this->new->id)->count())->toBe(3)->and(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->not->toBeNull();
    ($this->repair)(['--limit' => 3]);
    expect(DB::table('conversations')->where('channel_account_id', $this->new->id)->count())->toBe(5)->and(DB::table('messages')->where('channel_account_id', $this->new->id)->count())->toBe(5)
        ->and(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->toBeNull();
});

it('no une otro número, otro negocio, dos conectadas ni otro teléfono con el mismo ID de Imagina Whats', function () {
    $other = $this->workspaceFor($this->userWith2fa(), 'Otro negocio');
    $gone = ['status' => 'disconnected'];
    $apart = [
        ($this->account)(['external_id' => '9999', 'identity' => '+57 311 0000000'] + $gone),
        ($this->account)($gone, $other),
        ($this->account)(['external_id' => '1111', 'identity' => '+57 300 0000000', 'status' => 'paused']),
        ($this->account)(['provider' => 'imagina_whats', 'external_id' => '7', 'identity' => '+57 320 0000000'] + $gone),
        ($this->account)(['provider' => 'imagina_whats', 'external_id' => '7', 'identity' => '+57 321 1111111']),
        ($this->account)(['provider' => 'meta_messenger', 'channel' => 'messenger', 'external_id' => '1111'] + $gone),
    ];
    ($this->repair)();
    foreach ($apart as $account) {
        expect(ChannelAccount::withoutWorkspaceScope()->find($account->id))->not->toBeNull();
    }
    // La que sí era el mismo número, se unió con la conectada.
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->toBeNull()->and(DB::table('channel_account_merges')->pluck('kept_id')->unique()->all())->toBe([$this->new->id]);
    expect(fn () => ($this->in)(fn () => app(JoinSplitAccounts::class)->handle($apart[0], $this->new)))->toThrow(InvalidArgumentException::class);
});

it('el mismo teléfono que volvió con otro ID de Meta también se une', function () {
    ($this->in)(fn () => $this->new->forceFill(['external_id' => '1112', 'config' => ['waba_id' => '3333', 'phone_number_id' => '1112', 'access_token' => 'EAAB']])->save());
    $form = ($this->row)('wa_forms', $this->old, ['kind' => 'form', 'fingerprint' => 'f', 'status' => 'published']);
    ($this->repair)();
    // El formulario era de la otra cuenta de WhatsApp de Meta: se vuelve a publicar.
    expect(ChannelAccount::withoutWorkspaceScope()->find($this->old->id))->toBeNull()->and(DB::table('wa_forms')->where('id', $form)->value('status'))->toBe('retired');
});
