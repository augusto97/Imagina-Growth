<?php

namespace Tests\Feature\Flows\Support;

use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Actions\SaveFlow;
use App\Domain\Flows\Graph\Graph;
use App\Domain\Flows\Library\FlowLibrary;
use App\Domain\Flows\Library\LibraryAdapter;
use App\Domain\Flows\Models\Flow;
use App\Domain\Flows\Models\FlowSuggestion;
use App\Domain\Flows\Suggestions\FlowCase;
use App\Domain\Flows\Suggestions\FlowFigures;
use App\Domain\Flows\Suggestions\MessagePath;
use App\Domain\Flows\Suggestions\NewMessages;
use App\Domain\Flows\Suggestions\Proposal;
use App\Domain\Flows\Suggestions\ProposeSuggestion;
use App\Domain\Flows\Suggestions\Rules\SuggestionRule;
use App\Domain\Flows\Support\FlowChannels;
use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Templates\Library\WhatsAppLibrary;
use App\Domain\Templates\Models\Template;
use App\Support\Console\KeepGoing;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/** La mejora de la semana (0.89.0): automatizaciones de la biblioteca con sus textos de verdad, y personas que pasaron por ellas. */
trait SuggestionFixtures
{
    use HealthFixtures;

    /** Las plantillas vacías de `flowTemplates` no sirven: aquí importa qué dice cada mensaje. */
    public function suggestionWorld(): void
    {
        $this->healthWorld();
        DB::table('templates')->where('workspace_id', $this->ws->id)->delete();
        DB::table('wa_templates')->where('workspace_id', $this->ws->id)->delete();
        DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->update(['status' => 'disconnected', 'is_default' => false]);
        $this->whatsappNumber('meta_cloud');
    }

    /** El negocio pasa a tener ese WhatsApp, y ninguno más. */
    public function whatsappNumber(?string $provider): void
    {
        DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->delete();
        if ($provider !== null) {
            $this->in(fn () => ChannelAccount::query()->create([
                'workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => $provider, 'display_name' => 'Ventas', 'status' => 'active', 'quality_rating' => 'GREEN', 'is_default' => true,
                'config' => ['waba_id' => '1000', 'phone_number_id' => '2000', 'access_token' => 'token'],
            ]));
        }
    }

    public function noEmail(): void
    {
        DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'email')->delete();
    }

    /** Un mensaje de la biblioteca ya instalado; si es de WhatsApp, aprobado por Meta. */
    public function libraryTemplate(string $key): Template
    {
        return $this->in(function () use ($key): Template {
            $template = TemplateLibrary::install($this->ws, $key);
            if ($template->channel === 'whatsapp' && $template->wa_template_id === null) {
                $compiled = WhatsAppLibrary::compile((array) TemplateLibrary::entry($key), (string) $template->body_text);
                $id = $this->approvedWaTemplate($compiled['name']);
                $account = DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->value('id');
                DB::table('wa_templates')->where('id', $id)->update(['name' => $compiled['name'], 'components' => json_encode(WhatsAppLibrary::components($compiled)), 'channel_account_id' => $account]);
                $template->forceFill(['wa_template_id' => $id, 'variables' => $compiled['variables']])->save();
            }

            return $template->refresh();
        });
    }

    /**
     * Una automatización de la biblioteca encendida hace 90 días, con sus mensajes instalados. `$whatsapp` y `$email` en false la dejan como
     * queda en un negocio que no tenía ese canal al crearla.
     *
     * @param  array<string, mixed>  $more
     */
    public function libraryFlow(string $key, bool $whatsapp = true, bool $email = true, array $more = []): Flow
    {
        $definition = LibraryAdapter::forWorkspace((array) FlowLibrary::find($key), $this->ws->id, $whatsapp, $email, $whatsapp, false);
        foreach ($definition['graph']['nodes'] as $node) {
            if (is_string($node['config']['template_key'] ?? null)) {
                $this->libraryTemplate($node['config']['template_key']);
            }
        }

        return $this->liveFlow((array) $definition['trigger'], (string) $definition['name'], more: $more + [
            'template_key' => $key, 'goal' => $definition['goal'], 'reentry_policy' => $definition['reentry_policy'], 'graph' => $definition['graph'],
        ]);
    }

    /**
     * Una automatización hecha a mano: los pasos en orden, cada uno conectado con el siguiente.
     *
     * @param  array<string, array{0: string, 1?: array<string, mixed>}>  $steps
     * @param  list<array{0: string, 1: string, 2?: string}>|null  $edges
     * @param  array<string, mixed>  $more
     */
    public function handmade(string $event, array $steps, ?array $edges = null, array $more = []): Flow
    {
        $nodes = [['id' => 'trigger', 'type' => 'trigger', 'config' => [], 'position' => ['x' => 0, 'y' => 0]]];
        $links = [];
        $from = 'trigger';
        foreach ($steps as $id => $step) {
            $nodes[] = ['id' => $id, 'type' => $step[0], 'config' => $step[1] ?? [], 'position' => ['x' => 0, 'y' => count($nodes) * 220]];
            $links[] = [$from, $id];
            $from = $id;
        }

        return $this->liveFlow($event, 'Hecha a mano', more: $more + [
            'goal' => ['event' => 'order.paid', 'window' => ['value' => 7, 'unit' => 'days']],
            'graph' => ['nodes' => $nodes, 'edges' => array_map(fn (array $e): array => ['from' => $e[0], 'to' => $e[1]] + (isset($e[2]) ? ['branch' => $e[2]] : []), $edges ?? $links)],
        ]);
    }

    /**
     * Personas que pasaron por la automatización y los mensajes que recibieron (`$got`: el paso y lo que hicieron con él).
     *
     * @param  array<string, string>  $got  paso → '' | 'opened' | 'clicked' | 'replied'
     * @param  array{won?: bool, whatsapp?: bool, country?: string, ago?: int, version?: string, holdout?: bool, test?: bool}  $more  `ago`: hace cuántos días
     * @return list<string> los contactos
     */
    public function people(Flow $flow, int $n, array $got = [], array $more = []): array
    {
        $at = CarbonImmutable::now()->subDays($more['ago'] ?? 10);
        $channels = [];
        foreach ($this->in(fn () => $flow->currentVersion()?->parsed()->nodes ?? []) as $node) {
            $channels[$node['id']] = str_replace('send_', '', $node['type']);
        }
        $rows = ['contacts' => [], 'contact_consents' => [], 'flow_runs' => [], 'messages' => []];
        $ulid = fn (): string => strtoupper((string) Str::ulid());
        $moment = $at->utc()->toDateTimeString();
        for ($i = 0; $i < $n; $i++) {
            $contact = $ulid();
            $run = $ulid();
            $won = $more['won'] ?? false;
            $rows['contacts'][] = ['id' => $contact, 'workspace_id' => $this->ws->id, 'first_name' => 'Persona', 'country' => $more['country'] ?? 'CO', 'phone_bidx' => hash('sha256', $contact), 'lifecycle_stage' => 'lead', 'created_at' => $moment, 'updated_at' => $moment];
            if ($more['whatsapp'] ?? false) {
                $rows['contact_consents'][] = ['id' => $ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel' => 'whatsapp', 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout', 'granted_at' => $moment, 'created_at' => $moment, 'updated_at' => $moment];
            }
            $rows['flow_runs'][] = [
                'id' => $run, 'workspace_id' => $this->ws->id, 'flow_id' => $flow->id, 'flow_version_id' => $more['version'] ?? $flow->current_version_id, 'contact_id' => $contact, 'status' => 'completed',
                'trigger_key' => ($more['test'] ?? false ? 'test:' : 'event:').Str::uuid7(), 'context' => json_encode(['trigger' => $flow->triggerEvent(), 'site_id' => $this->site->id, 'props' => []]), 'is_holdout' => $more['holdout'] ?? false,
                'started_at' => $moment, 'ended_at' => $at->addDays(3)->utc()->toDateTimeString(), 'exit_reason' => $won ? 'goal_reached' : 'completed', 'created_at' => $moment, 'updated_at' => $moment,
            ];
            foreach (array_keys($got) as $step => $node) {
                $sent = $at->addHours(1 + $step * 20)->utc()->toDateTimeString();
                $did = $got[$node];
                $rows['messages'][] = [
                    'id' => $ulid(), 'workspace_id' => $this->ws->id, 'contact_id' => $contact, 'channel' => $channels[$node], 'direction' => 'out', 'kind' => 'marketing', 'source_type' => 'flow', 'source_id' => $run, 'flow_id' => $flow->id,
                    'idempotency_key' => "run:{$run}:{$node}:1", 'status' => 'delivered', 'sent_at' => $sent, 'delivered_at' => $sent, 'opened_at' => in_array($did, ['opened', 'clicked'], true) ? $sent : null,
                    'clicked_at' => $did === 'clicked' ? $sent : null, 'replied_at' => $did === 'replied' ? CarbonImmutable::parse($sent)->addHour()->toDateTimeString() : null, 'created_at' => $sent, 'updated_at' => $sent,
                ];
            }
        }
        foreach ($rows as $table => $all) {
            foreach (array_chunk($all, 200) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }

        return array_column($rows['contacts'], 'id');
    }

    /**
     * Pedidos contraentrega de esas personas: compraron y todavía no han pagado.
     *
     * @param  list<string>  $contacts
     * @param  int  $ago  hace cuántos días
     */
    public function ordered(array $contacts, int $ago, string $status = 'processing'): void
    {
        $at = CarbonImmutable::now()->subDays($ago)->utc()->toDateTimeString();
        DB::table('orders')->insert(array_map(fn (string $contact): array => [
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'site_id' => $this->site->id, 'external_id' => (string) Str::ulid(), 'contact_id' => $contact, 'status' => $status,
            'is_paid' => false, 'is_cod' => true, 'currency' => 'COP', 'total' => 90000, 'created_at' => $at, 'updated_at' => $at,
        ], $contacts));
    }

    public function figures(Flow $flow): FlowFigures
    {
        return new FlowFigures($this->ws->refresh(), [$flow->id => (string) $flow->refresh()->current_version_id], CarbonImmutable::now());
    }

    /** Lo que propone esa regla para esa automatización. */
    public function propose(SuggestionRule $rule, Flow $flow): ?Proposal
    {
        return $this->in(function () use ($rule, $flow): ?Proposal {
            $connected = FlowChannels::connected();

            return $rule->propose(new FlowCase($this->ws->refresh(), $flow->refresh(), $flow->currentVersion() ?? throw new \RuntimeException('sin versión'), $this->figures($flow),
                $connected->has('whatsapp') && LibraryAdapter::whatsappSendsMarketing($this->ws->id), $connected->has('email')));
        });
    }

    /** La mejora de esta semana, como la elige la tarea. Ninguna regla puede fallar. */
    public function suggest(): ?FlowSuggestion
    {
        $failed = [];
        Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$failed): void {
            $failed = $log->message === KeepGoing::LOG ? [...$failed, $log->context] : $failed;
        });
        $suggestion = $this->in(fn () => app(ProposeSuggestion::class)->handle($this->ws->refresh()));
        expect($failed)->toBe([]);

        return $suggestion;
    }

    /** Un carrito que manda dos correos a gente que acepta WhatsApp: propone escribir también por ahí. */
    public function emailCart(int $people = 25, string $name = 'Carrito'): Flow
    {
        foreach (['abandoned_cart_1', 'abandoned_checkout'] as $key) {
            $this->libraryTemplate($key);
        }
        $flow = $this->handmade('cart.abandoned', [
            'w1' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'hours']]], 'em1' => ['send_email', ['template_key' => 'abandoned_cart_1', 'kind' => 'marketing']],
            'w2' => ['wait', ['mode' => 'duration', 'duration' => ['value' => 1, 'unit' => 'days']]], 'em2' => ['send_email', ['template_key' => 'abandoned_checkout', 'kind' => 'marketing']],
        ], more: ['name' => $name]);
        $this->people($flow, $people, ['em1' => 'opened'], ['whatsapp' => true]);

        return $flow;
    }

    /** La propuesta se publica sin errores; devuelve el recorrido publicado. */
    public function published(Proposal $proposal): Graph
    {
        return $this->in(function () use ($proposal): Graph {
            foreach ($proposal->edit->graph()->nodesOfType('send_whatsapp') as $node) {
                if (is_string($node['config']['template_key'] ?? null)) {
                    $this->libraryTemplate($node['config']['template_key']);
                }
            }
            app(NewMessages::class)->install($this->ws, $proposal->change(), null);
            $change = app(NewMessages::class)->create($this->ws, $proposal->change(), null);
            $flow = $proposal->case->flow->refresh();
            app(SaveFlow::class)->saveDraft($flow, $change['graph']);
            app(PublishFlow::class)->handle($flow->refresh());

            return $flow->refresh()->currentVersion()->parsed();
        });
    }

    /** @return list<string> «de → a» o «de:rama → a», en orden */
    public function links(Graph $graph): array
    {
        $out = array_map(fn (array $e): string => $e['from'].($e['branch'] !== null ? ':'.$e['branch'] : '').' → '.$e['to'], $graph->edges);
        sort($out);

        return $out;
    }

    /** Los mensajes que recibe una persona, por turnos, con su texto. @return list<array<string, string>> */
    public function messagesOf(Graph $graph): array
    {
        return $this->in(function () use ($graph): array {
            $out = [];
            foreach (MessagePath::of($graph)?->turns() ?? [] as $turn) {
                $texts = [];
                foreach ($turn as $node) {
                    $id = TemplateRef::resolve($this->ws->id, str_replace('send_', '', $node['type']), $node['config']['template_id'] ?? null, $node['config']['template_key'] ?? null);
                    $template = Template::query()->find($id);
                    $texts[$node['id']] = (string) ($template?->library_key ?? $template?->name);
                }
                $out[] = $texts;
            }

            return $out;
        });
    }
}
