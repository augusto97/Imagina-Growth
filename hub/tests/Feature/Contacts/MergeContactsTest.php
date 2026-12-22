<?php

use App\Domain\Contacts\Actions\MergeContacts;
use App\Domain\Contacts\Actions\RevertContactMerge;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Contacts\Support\ContactTables;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Loyalty\Ledger\DatabaseLoyaltyLedger;
use App\Domain\Messaging\Channels\Data\InboundMessage;
use App\Domain\Messaging\Inbound\InboundHandler;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Segments\Jobs\EvaluateContactSegmentsJob;
use App\Domain\Segments\Models\Segment;
use App\Domain\Segments\Support\DependencyIndex;
use App\Domain\Segments\Support\PendingSegmentEvaluation;
use App\Support\Pii\BlindIndex;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * Unir dos perfiles (0.75.0, modulos.md M03): pasa todo lo del absorbido, tabla por tabla (`ContactTables`), con un solo
 * chat por número; una baja de cualquiera de los dos gana; se puede deshacer; y las uniones de antes se reparan solas.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-08 10:00:00', 'America/Bogota'));
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    ($this->in)(function () {
        $this->account = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
            'display_name' => 'WA', 'status' => 'active', 'is_default' => true, 'external_id' => '1111', 'config' => []]);
        $this->winner = mergePerson($this, 'Ana', '+573001110001');
        $this->loser = mergePerson($this, 'Ana María', '+573001110002');
    });
    $this->merge = fn (): ContactMerge => app(MergeContacts::class)->handle($this->winner, $this->loser, 'manual', $this->owner->id)['merge'];
});

function mergePerson($t, string $name, string $phone, array $more = []): Contact
{
    $contact = Contact::query()->create($more + ['workspace_id' => $t->ws->id, 'first_name' => $name, 'phone' => $phone, 'phone_bidx' => BlindIndex::phone($t->ws->id, $phone), 'country' => 'CO']);
    DB::table('contact_identities')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $t->ws->id, 'contact_id' => $contact->id, 'type' => 'phone_hash',
        'value' => $contact->phone_bidx, 'first_seen_at' => now(), 'last_seen_at' => now()]);

    return $contact;
}

function mergeChat($t, Contact $contact, array $more = []): Conversation
{
    $chat = Conversation::query()->create($more + ['workspace_id' => $t->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $t->account->id, 'status' => 'open', 'last_message_at' => now()]);
    Message::query()->create(['workspace_id' => $t->ws->id, 'contact_id' => $contact->id, 'channel_account_id' => $t->account->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud',
        'conversation_id' => $chat->id, 'direction' => 'in', 'kind' => 'service', 'source_type' => 'inbox', 'status' => 'received', 'payload' => ['type' => 'text', 'text' => 'Hola'], 'queued_at' => now()]);

    return $chat;
}

/** Una fila mínima de cualquier tabla: lo obligatorio con un valor de su tipo. */
function mergeRow($t, string $table, ?string $contactId, array $set = []): string|int
{
    $row = [];
    foreach (DB::select('SELECT column_name AS name, data_type AS type, is_nullable AS nullable, column_default AS def, extra, character_maximum_length AS len FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?', [$table]) as $c) {
        if (array_key_exists($c->name, $set) || $c->extra === 'auto_increment' || ($c->nullable === 'YES' || $c->def !== null) && $c->name !== 'id') {
            continue;
        }
        $row[$c->name] = match (true) {
            $c->type === 'char' => (int) $c->len === 26 ? (string) Str::ulid() : str_repeat('C', (int) $c->len),
            in_array($c->type, ['varchar', 'text', 'mediumtext'], true) => mb_substr('x'.Str::random(20), 0, (int) ($c->len ?? 20)),
            in_array($c->type, ['timestamp', 'datetime', 'date'], true) => now()->toDateTimeString(),
            $c->type === 'longtext' => '[]',
            default => 1,
        };
    }
    $row = $set + ['workspace_id' => $t->ws->id] + ($contactId !== null ? ['contact_id' => $contactId] : []) + $row;
    if (isset($row['id'])) {
        DB::table($table)->insert($row);

        return $row['id'];
    }

    return DB::table($table)->insertGetId($row);
}

it('toda tabla que guarda a una persona o cuelga de un chat tiene decidido qué pasa al unir dos perfiles', function () {
    $tables = fn (string $like) => collect(DB::select('SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name LIKE ?', [$like]));

    // Si esta falla, agrega la tabla nueva a `App\Domain\Contacts\Support\ContactTables`.
    expect($tables('%contact\_id')->pluck('t')->unique()->diff(ContactTables::known())->values()->all())->toBe([])
        ->and($tables('%conversation\_id')->map(fn ($r) => $r->t.'.'.$r->c)->unique()
            ->diff(collect(ContactTables::CHATS)->map(fn ($c, $t) => "{$t}.{$c}"))
            ->diff(collect(ContactTables::CHAT_MARKS)->flatMap(fn ($cs, $t) => array_map(fn ($c) => "{$t}.{$c}", array_keys($cs))))->values()->all())->toBe([]);
    foreach (ContactTables::known() as $table) {
        expect(Schema::hasTable($table))->toBeTrue($table);
    }
    expect(array_intersect(ContactTables::MOVE, array_keys(ContactTables::MOVE_UNLESS + ContactTables::OWN + ContactTables::KEEP)))->toBe([]);
});

it('pasa lo del perfil absorbido en cada tabla y lo devuelve al deshacer', function () {
    ($this->in)(function () {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        $order = mergeRow($this, 'orders', $this->loser->id);
        $chat = mergeRow($this, 'conversations', $this->loser->id);
        $campaign = mergeRow($this, 'campaigns', null);
        $rows = [];
        foreach ([...ContactTables::MOVE, ...array_keys(ContactTables::MOVE_UNLESS)] as $table) {
            $rows[$table] = $table === 'orders' ? $order : mergeRow($this, $table, $this->loser->id, match ($table) {
                'review_requests' => ['order_id' => $order],
                'ai_conversation_scores' => ['conversation_id' => $chat],
                'campaign_recipients' => ['campaign_id' => $campaign],
                default => [],
            });
        }
        $rows['conversations'] = $chat;
        $owners = fn () => collect($rows)->map(fn ($id, $table) => DB::table($table)->where('id', $id)->value('contact_id'));

        $merge = ($this->merge)();
        expect($owners()->reject(fn ($c) => $c === $this->winner->id)->keys()->all())->toBe([])
            ->and($merge->data_moved_at)->not->toBeNull();

        app(RevertContactMerge::class)->handle($merge->fresh());
        expect($owners()->reject(fn ($c) => $c === $this->loser->id)->keys()->all())->toBe([]);
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    });
});

it('el lead, la cita y el chat del absorbido siguen vivos en el perfil que queda, con el número desde el que escribe', function () {
    ($this->in)(function () {
        $chat = mergeChat($this, $this->loser, ['last_inbound_at' => now(), 'assignee_id' => $this->owner->id]);
        $lead = mergeRow($this, 'leads', $this->loser->id);
        ($this->merge)();

        $winner = $this->winner->fresh();
        // La respuesta sale al teléfono del contacto: tiene que ser el del chat, no el otro.
        expect($chat->fresh()->contact_id)->toBe($winner->id)->and($chat->fresh()->assignee_id)->toBe($this->owner->id)
            ->and(DB::table('leads')->where('id', $lead)->value('contact_id'))->toBe($winner->id)
            ->and($winner->phone)->toBe('+573001110002')
            ->and(DB::table('contacts')->where('id', $this->loser->id)->value('phone_bidx'))->toBeNull()
            ->and(Conversation::query()->count())->toBe(1);
    });
});

it('con dos chats en el mismo número queda uno, con los mensajes, el asesor, las etiquetas, lo sin leer y la ventana de los dos', function () {
    ($this->in)(function () {
        $old = mergeChat($this, $this->winner, ['last_message_at' => now()->subDays(3), 'last_inbound_at' => now()->subDays(3), 'last_outbound_at' => now()->subDays(2), 'unread_count' => 1,
            'labels' => ['vip'], 'assignee_id' => $this->owner->id, 'window_expires_at' => now()->subDays(2), 'ai_mode' => 'off', 'ai_hold' => 'person']);
        $new = mergeChat($this, $this->loser, ['last_inbound_at' => now()->subHour(), 'awaiting_since' => now()->subHour(), 'unread_count' => 2, 'labels' => ['mayorista'],
            'window_expires_at' => now()->addHours(23), 'ai_mode' => 'auto']);
        $note = mergeRow($this, 'inbox_reminders', null, ['conversation_id' => $old->id]);
        DB::table('notices')->insert(['id' => (string) Str::ulid(), 'workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'kind' => 'inbox', 'title' => 'x', 'subject_type' => 'conversation',
            'subject_id' => $old->id, 'url' => '/inbox/'.$old->publicId(), 'created_at' => now()]);

        $merge = ($this->merge)();
        $chat = Conversation::query()->sole();
        expect($chat->id)->toBe($new->id)->and($chat->contact_id)->toBe($this->winner->id)
            ->and($chat->unread_count)->toBe(3)->and($chat->labels)->toEqualCanonicalizing(['vip', 'mayorista'])
            ->and($chat->assignee_id)->toBe($this->owner->id)->and($chat->ai_hold)->toBe('person')->and($chat->ai_mode)->toBe('off')
            ->and($chat->window_expires_at?->equalTo(now()->addHours(23)))->toBeTrue()
            ->and($chat->awaiting_since?->equalTo(now()->subHour()))->toBeTrue()
            ->and(Message::query()->where('conversation_id', $new->id)->where('contact_id', $this->winner->id)->count())->toBe(2)
            ->and(DB::table('inbox_reminders')->where('id', $note)->value('conversation_id'))->toBe($new->id)
            ->and(DB::table('notices')->value('url'))->toBe('/inbox/'.$new->publicId());

        // Al deshacer vuelven los dos chats, cada uno con lo suyo.
        app(RevertContactMerge::class)->handle($merge->fresh());
        expect(Conversation::query()->find($old->id)?->contact_id)->toBe($this->winner->id)
            ->and(Conversation::query()->find($new->id)?->contact_id)->toBe($this->loser->id)
            ->and(Message::query()->where('conversation_id', $old->id)->where('contact_id', $this->winner->id)->count())->toBe(1)
            ->and($this->winner->fresh()->phone)->toBe('+573001110001');
    });
});

it('una baja de cualquiera de los dos gana, aunque el otro haya aceptado después, y se respeta la preferencia más baja', function (bool $loserOut) {
    ($this->in)(function () use ($loserOut) {
        [$out, $in] = $loserOut ? [$this->loser, $this->winner] : [$this->winner, $this->loser];
        mergeRow($this, 'contact_consents', $out->id, ['channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'revoked', 'revoked_at' => now()->subYear()]);
        mergeRow($this, 'contact_consents', $in->id, ['channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'granted_at' => now()->subDay()]);
        DB::table('contact_preferences')->insert([
            ['contact_id' => $out->id, 'workspace_id' => $this->ws->id, 'topics' => '["ofertas","novedades"]', 'frequency' => 'normal'],
            ['contact_id' => $in->id, 'workspace_id' => $this->ws->id, 'topics' => '["novedades"]', 'frequency' => 'monthly'],
        ]);
        $merge = ($this->merge)();
        $prefs = DB::table('contact_preferences')->where('workspace_id', $this->ws->id)->get();
        expect(DB::table('contact_consents')->where('contact_id', $this->winner->id)->value('status'))->toBe('revoked')
            ->and($prefs)->toHaveCount(1)->and($prefs[0]->contact_id)->toBe($this->winner->id)
            ->and($prefs[0]->topics)->toBe('["novedades"]')->and($prefs[0]->frequency)->toBe('monthly');

        app(RevertContactMerge::class)->handle($merge->fresh());
        expect(DB::table('contact_consents')->where('contact_id', $in->id)->value('status'))->toBe('granted')
            ->and(DB::table('contact_preferences')->where('contact_id', $out->id)->value('frequency'))->toBe('normal');
    });
})->with([true, false]);

it('no pierde los puntos, el saldo, el nivel, las etiquetas ni los campos propios, y no los duplica', function () {
    ($this->in)(function () {
        mergeRow($this, 'loyalty_programs', null, ['status' => 'active', 'earn_rules' => '{}']);
        $ledger = app(DatabaseLoyaltyLedger::class);
        $ledger->forgetProgram();
        $ledger->earnPoints($this->winner->id, 100, 'campaign', 'w:1');
        $ledger->earnPoints($this->loser->id, 150, 'campaign', 'l:1');
        $ledger->creditWallet($this->loser->id, '5000', 'manual', 'l:2');
        $tiers = [];
        foreach ([1, 2] as $rank) {
            $tiers[$rank] = mergeRow($this, 'loyalty_tiers', null, ['rank' => $rank]);
        }
        $this->winner->forceFill(['tier_id' => $tiers[1], 'tags' => ['vip'], 'custom_attributes' => ['talla' => 'M']])->save();
        $this->loser->refresh()->forceFill(['tier_id' => $tiers[2], 'tags' => ['vip', 'mayorista'], 'custom_attributes' => ['talla' => 'S', 'color' => 'rojo'], 'relationship' => 'supplier'])->save();
        $merge = ($this->merge)();
        $winner = $this->winner->fresh();
        expect($ledger->pointsBalance($winner->id))->toBe(250)->and((int) $winner->points_balance)->toBe(250)
            ->and($ledger->walletBalance($winner->id))->toBe('5000.00')
            ->and((int) $this->loser->fresh()->points_balance)->toBe(0)
            ->and($winner->tier_id)->toBe($tiers[2])->and($winner->tags)->toBe(['vip', 'mayorista'])
            ->and($winner->custom_attributes)->toBe(['talla' => 'M', 'color' => 'rojo'])->and($winner->relationship)->toBe('supplier');
        // La pasada de cada noche no los vuelve a sumar.
        $ledger->absorbMerged($winner->id);
        expect($ledger->pointsBalance($winner->id))->toBe(250);

        app(RevertContactMerge::class)->handle($merge->fresh());
        expect((int) $winner->fresh()->points_balance)->toBe(100)->and((int) $this->loser->fresh()->points_balance)->toBe(150)
            ->and($winner->fresh()->tier_id)->toBe($tiers[1])->and($winner->fresh()->custom_attributes)->toBe(['talla' => 'M']);
    });
});

it('una campaña o una automatización en la que iban los dos le llega una sola vez', function () {
    ($this->in)(function () {
        $campaign = mergeRow($this, 'campaigns', null);
        $mine = mergeRow($this, 'campaign_recipients', $this->winner->id, ['campaign_id' => $campaign, 'status' => 'pending']);
        $theirs = mergeRow($this, 'campaign_recipients', $this->loser->id, ['campaign_id' => $campaign, 'status' => 'sent']);
        $flow = (string) Str::ulid();
        $keep = mergeRow($this, 'flow_runs', $this->winner->id, ['flow_id' => $flow, 'status' => 'waiting']);
        $stop = mergeRow($this, 'flow_runs', $this->loser->id, ['flow_id' => $flow, 'status' => 'waiting', 'next_run_at' => now()->addDay()]);
        ($this->merge)();
        expect(DB::table('campaign_recipients')->where('id', $mine)->first(['status', 'reason']))->toEqual((object) ['status' => 'skipped', 'reason' => 'merged'])
            ->and(DB::table('campaign_recipients')->where('id', $theirs)->value('status'))->toBe('sent')
            ->and(DB::table('flow_runs')->where('id', $keep)->value('status'))->toBe('waiting')
            ->and(DB::table('flow_runs')->where('id', $stop)->first(['status', 'exit_reason', 'next_run_at']))->toEqual((object) ['status' => 'exited', 'exit_reason' => 'merged', 'next_run_at' => null]);
    });
});

it('repara sola las uniones de antes, sin tocar lo que la persona aceptó después, y repetirla no cambia nada', function () {
    ($this->in)(function () {
        // Una unión como las hacía la 0.74: el chat, el lead y los campos propios quedaron en el absorbido.
        $chat = mergeChat($this, $this->loser, ['last_inbound_at' => now()]);
        $lead = mergeRow($this, 'leads', $this->loser->id);
        $bidx = $this->loser->phone_bidx;
        $merge = ContactMerge::query()->create(['workspace_id' => $this->ws->id, 'winner_id' => $this->winner->id, 'loser_id' => $this->loser->id, 'reason' => 'phone',
            'snapshot' => ['identities' => [], 'loser_bidx' => ['email_bidx' => null, 'phone_bidx' => $bidx]]]);
        $this->loser->forceFill(['merged_into_id' => $this->winner->id, 'phone_bidx' => null, 'custom_attributes' => ['color' => 'rojo']])->save();
        foreach (['whatsapp' => now()->addDay(), 'email' => now()->subDay()] as $channel => $granted) {
            mergeRow($this, 'contact_consents', $this->loser->id, ['channel' => $channel, 'purpose' => 'marketing', 'status' => 'revoked', 'revoked_at' => now()->subYear()]);
            mergeRow($this, 'contact_consents', $this->winner->id, ['channel' => $channel, 'purpose' => 'marketing', 'status' => 'granted', 'granted_at' => $granted]);
        }
        $this->travel(2)->days();

        $this->artisan('igr:contacts:repair-merges')->assertSuccessful();
        $winner = $this->winner->fresh();
        $state = fn () => [$chat->fresh()->contact_id, DB::table('leads')->where('id', $lead)->value('contact_id'), $this->winner->fresh()->only(['phone_bidx', 'custom_attributes']),
            DB::table('contact_consents')->where('contact_id', $winner->id)->pluck('status', 'channel')->sortKeys()->all()];
        expect($state())->toBe([$winner->id, $winner->id, ['phone_bidx' => $bidx, 'custom_attributes' => ['color' => 'rojo']], ['email' => 'revoked', 'whatsapp' => 'granted']])
            ->and($merge->fresh()->data_moved_at)->not->toBeNull();
        $before = $state();
        $this->artisan('igr:contacts:repair-merges')->assertSuccessful();
        expect($state())->toBe($before);

        // Todavía se puede deshacer, con lo que pasó la reparación.
        app(RevertContactMerge::class)->handle($merge->fresh());
        expect($chat->fresh()->contact_id)->toBe($this->loser->id)->and($winner->fresh()->phone)->toBe('+573001110001');
    });
});

it('si escribe desde su otro número, el chat es el mismo y la respuesta sale a ese número', function () {
    ($this->in)(function () {
        $chat = mergeChat($this, $this->winner, ['last_inbound_at' => now()]);
        ($this->merge)();
        app(InboundHandler::class)->handle($this->account, new InboundMessage(providerMessageId: 'wamid.X1', from: '573001110002', type: 'text', text: 'Soy yo', at: CarbonImmutable::now()));
        expect(Conversation::query()->sole()->id)->toBe($chat->id)
            ->and($this->winner->fresh()->phone)->toBe('+573001110002')
            ->and(Contact::query()->whereNull('merged_into_id')->count())->toBe(1);
    });
});

it('lo de una persona unida dos veces entra en su copia y en su borrado', function () {
    ($this->in)(function () {
        $last = mergePerson($this, 'Ana M.', '+573001110003');
        ($this->merge)();
        app(MergeContacts::class)->handle($last, $this->winner->fresh(), 'manual');
        expect(ExportContactData::contactIds($last->fresh()))->toEqualCanonicalizing([$last->id, $this->winner->id, $this->loser->id]);
    });
});

it('al deshacer, cada quien vuelve con lo suyo y no se pierde lo que se corrigió después (0.78.0)', function () {
    ($this->in)(function () {
        $memory = fn (Contact $c, array $texts, ?string $pending = null) => ContactMemory::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $c->id,
            'facts' => array_map(fn (string $t) => ['text' => $t, 'quote' => $t], $texts), 'pending' => $pending]);
        $memory($this->winner, ['Usa talla M'], 'Enviarle el catálogo');
        $this->travel(1)->minutes();
        $memory($this->loser, ['Es alérgica al níquel'], 'Confirmar la cita');
        $this->winner->forceFill(['tags' => ['vip'], 'custom_attributes' => ['talla' => 'M']])->save();
        $this->loser->forceFill(['tags' => ['mayorista'], 'custom_attributes' => ['zona' => 'Norte'], 'city' => 'Cali', 'region_code' => 'CO-VAC'])->save();
        $sync = mergeRow($this, 'base_syncs', null, ['source' => 'contacts', 'list_name' => 'Clientes', 'options' => '{}']);
        foreach ([[$this->winner, 10], [$this->loser, 11]] as [$who, $id]) {
            mergeRow($this, 'base_records', null, ['sync_id' => $sync, 'source_id' => $who->id, 'record_id' => $id]);
        }
        $referral = mergeRow($this, 'referrals', null, ['referrer_contact_id' => $this->winner->id, 'friend_contact_id' => $this->loser->id, 'status' => 'ordered', 'qualifies_at' => now()->addDays(5)]);

        $merge = ($this->merge)();
        expect(DB::table('referrals')->where('id', $referral)->value('status'))->toBe('rejected')
            ->and((string) json_encode($merge->fresh()->snapshot))->not->toContain('níquel')->not->toContain('3001110001');

        // Después de unir: la IA aprende algo más y el equipo corrige la ciudad y agrega una etiqueta y un campo.
        $winner = $this->winner->fresh();
        $winner->forceFill(['city' => 'Palmira', 'tags' => [...(array) $winner->tags, 'feria'], 'custom_attributes' => (array) $winner->custom_attributes + ['color' => 'Rojo']])->save();
        $now = ContactMemory::query()->where('contact_id', $winner->id)->sole();
        $now->forceFill(['facts' => [...$now->facts, ['text' => 'Prefiere la mañana', 'quote' => 'x']]])->save();
        app(RevertContactMerge::class)->handle($merge->fresh());

        [$winner, $loser] = [$this->winner->fresh(), $this->loser->fresh()];
        $texts = fn (Contact $c) => ContactMemory::query()->where('contact_id', $c->id)->sole()->texts();
        expect($texts($winner))->toBe(['Usa talla M', 'Prefiere la mañana'])->and($texts($loser))->toBe(['Es alérgica al níquel'])
            ->and(ContactMemory::query()->where('contact_id', $winner->id)->sole()->pending)->toBe('Enviarle el catálogo')
            ->and($winner->city)->toBe('Palmira')->and($winner->region_code)->toBeNull()
            ->and($winner->tags)->toBe(['vip', 'feria'])->and($winner->custom_attributes)->toBe(['talla' => 'M', 'color' => 'Rojo'])
            ->and($loser->custom_attributes)->toBe(['zona' => 'Norte'])
            ->and(DB::table('base_records')->orderBy('record_id')->pluck('source_id', 'record_id')->all())->toBe([10 => $winner->id, 11 => $loser->id])
            ->and(DB::table('referrals')->where('id', $referral)->value('status'))->toBe('ordered')
            ->and(DB::table('referrals')->where('id', $referral)->value('rejected_reason'))->toBeNull();
    });
});

it('al deshacer, los dos no quedan con el mismo teléfono y el que se corrigió después se respeta (0.78.0)', function (string $after, string $expected) {
    ($this->in)(function () use ($after, $expected) {
        // Solo el absorbido estaba en la lista de Imagina Base: su registro pasa y vuelve con él.
        $record = mergeRow($this, 'base_records', null, ['source_id' => $this->loser->id, 'record_id' => 7,
            'sync_id' => mergeRow($this, 'base_syncs', null, ['source' => 'contacts', 'list_name' => 'Clientes', 'options' => '{}'])]);
        $merge = ($this->merge)();
        expect(DB::table('base_records')->where('id', $record)->value('source_id'))->toBe($this->winner->id);
        $this->winner->fresh()->forceFill(['phone' => $after, 'phone_bidx' => BlindIndex::phone($this->ws->id, $after)])->save();
        app(RevertContactMerge::class)->handle($merge->fresh());
        expect($this->winner->fresh()->phone)->toBe($expected)->and($this->winner->fresh()->phone_bidx)->toBe(BlindIndex::phone($this->ws->id, $expected))
            ->and($this->loser->fresh()->phone_bidx)->toBe(BlindIndex::phone($this->ws->id, '+573001110002'))
            ->and(DB::table('base_records')->where('id', $record)->value('source_id'))->toBe($this->loser->id);
    });
})->with(['otro número' => ['+573009990000', '+573009990000'], 'el que era del otro' => ['+573001110002', '+573001110001']]);

it('al unir y al separar, los grupos de los dos se revisan (0.78.0)', function () {
    Queue::fake([EvaluateContactSegmentsJob::class]);
    ($this->in)(function () {
        $segment = Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => 'Con compras', 'kind' => 'dynamic', 'last_computed_at' => now(),
            'definition' => ['op' => 'and', 'conditions' => [['type' => 'purchase', 'field' => 'orders_count', 'operator' => 'gte', 'value' => 1]]]]);
        DependencyIndex::forget($this->ws->id);
        $merge = ($this->merge)();
        expect(PendingSegmentEvaluation::take($this->ws->id, $this->winner->id))->toContain($segment->id);
        app(RevertContactMerge::class)->handle($merge->fresh());
        expect(PendingSegmentEvaluation::take($this->ws->id, $this->winner->id))->toContain($segment->id)
            ->and(PendingSegmentEvaluation::take($this->ws->id, $this->loser->id))->toContain($segment->id);
    });
});
