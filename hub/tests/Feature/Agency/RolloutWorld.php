<?php

declare(strict_types=1);

namespace Tests\Feature\Agency;

use App\Domain\Flows\Actions\PublishFlow;
use App\Domain\Flows\Models\Flow;
use App\Domain\Intelligence\Ai\Agent\Support\AgentConfig;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * «Llevar a mis clientes» de punta a punta (0.94.0): la agencia de `AgencyWorld`, varios clientes con canales y sitio, y lo que hace la pantalla
 * por la API. Los clientes se nombran por su clave («igual», «otra»); `a` es el de donde sale la mejora.
 */
final class RolloutWorld
{
    public const FIVE = ['igual', 'otra', 'misma', 'borrada', 'nunca'];

    public AgencyWorld $w;

    /** @var array<string, Workspace> */
    public array $c = [];

    private TestCase $t;

    /** @param list<string> $clients */
    public static function make(TestCase $t, array $clients = self::FIVE): self
    {
        $r = new self;
        $r->t = $t;
        $r->w = AgencyWorld::make($t);
        RolloutPieces::channels($r->w->a);
        $t->connectedSite($r->w->a, 'pinturas-la-14.test');
        foreach ($clients as $key) {
            $r->c[$key] = RolloutPieces::client($t, $r->w, 'Zapatos '.ucfirst($key));
            $t->connectedSite($r->c[$key], "zapatos-{$key}.test");
        }
        $t->actingAs($r->w->member);

        return $r;
    }

    public function url(string $path): string
    {
        return $this->w->api($this->w->a, 'agency/'.$path);
    }

    /** Guarda una pieza del primer cliente en la biblioteca. */
    public function save(string $kind, string $id): string
    {
        return $this->t->postJson($this->url('templates'), ['source_workspace' => $this->w->a->publicId(), 'kind' => $kind, 'id' => $id])->assertCreated()->json('template.id');
    }

    /**
     * La copia a esos clientes, como hoy.
     *
     * @param  list<string>  $keys
     * @return array<string, string> cliente => el ID de su pieza
     */
    public function give(string $template, array $keys): array
    {
        $results = collect($this->t->postJson($this->url("templates/{$template}/apply"), ['workspaces' => array_map(fn (string $k): string => $this->c[$k]->publicId(), $keys)])->assertOk()->json('results'));
        expect($results->pluck('ok')->unique()->all())->toBe([true]);
        $by = $results->pluck('id', 'workspace_id');

        return array_combine($keys, array_map(fn (string $k): string => $by[$this->c[$k]->publicId()], $keys));
    }

    /** «Guardar esta mejora»: en qué versión quedó. */
    public function improve(string $template): int
    {
        return $this->t->postJson($this->url("templates/{$template}/versions"))->assertCreated()->json('template.version');
    }

    /** La tabla completa. @return array<string, mixed> */
    public function sheet(string $template): array
    {
        return $this->t->getJson($this->url("templates/{$template}/clients"))->assertOk()->json();
    }

    /** La tabla: cliente => su fila. @return array<string, array<string, mixed>> */
    public function table(string $template): array
    {
        $rows = collect($this->sheet($template)['clients'])->keyBy('id');

        return array_filter(array_map(fn (Workspace $ws): ?array => $rows[$ws->publicId()] ?? null, ['a' => $this->w->a, 'b' => $this->w->b] + $this->c));
    }

    /** @return array<string, string> cliente => en qué está */
    public function states(string $template): array
    {
        return array_map(fn (array $row): string => $row['state'], array_intersect_key($this->table($template), $this->c));
    }

    /** @return array<string, mixed> */
    public function detail(string $template, string $key, string $unit = 'main'): array
    {
        return $this->t->getJson($this->url("templates/{$template}/clients/{$this->c[$key]->publicId()}?unit={$unit}"))->assertOk()->json();
    }

    /** La lleva. @param array<string, string> $actions cliente => qué hacer @return array<string, mixed> */
    public function take(string $template, array $actions, bool $publish = false, string $unit = 'main'): array
    {
        $clients = array_map(fn (string $key, string $action): array => ['id' => $this->c[$key]->publicId(), 'action' => $action, 'unit' => $unit], array_keys($actions), $actions);

        return $this->t->postJson($this->url("templates/{$template}/rollouts"), ['publish' => $publish, 'clients' => $clients])->assertStatus(202)->json('rollout');
    }

    /** Cómo quedó un cliente en un envío. @return array<string, mixed> */
    public function piece(string $rollout, string $key): array
    {
        $show = $this->t->getJson($this->url("rollouts/{$rollout}"))->assertOk()->json('rollout');

        return collect($show['clients'])->firstWhere('id', $this->c[$key]->publicId())['pieces'][0] ?? [];
    }

    /** Publicar, intentar otra vez o deshacer. @param list<string>|null $keys */
    public function act(string $rollout, string $verb, ?array $keys = null, bool $force = false): TestResponse
    {
        return $this->t->postJson($this->url("rollouts/{$rollout}/{$verb}"), array_filter(['clients' => $keys === null ? null : array_map(fn (string $k): string => $this->c[$k]->publicId(), $keys), 'force' => $force]));
    }

    /** Ningún cliente quedó con una falla. */
    public function clean(): void
    {
        expect(DB::table('agency_rollout_clients')->whereNotNull('error')->pluck('error')->all())->toBe([]);
    }

    /** Su equipo la publica y la prende; en una automatización completan antes su teléfono. */
    public function turnOn(string $key, string $kind, string $id): void
    {
        $ws = $this->c[$key] ?? $this->w->a;
        RolloutPieces::in($ws, function () use ($ws, $kind, $id): void {
            if ($kind === 'agent') {
                app(AgentConfig::class)->publish($ws, $this->w->owner->id);

                return;
            }
            $flow = Flow::findByPublicId($id);
            $thanks = RolloutEdits::step($flow, 'thanks');
            $thanks?->update(['body_html' => str_replace('[teléfono]', '+57 310 555 0000', (string) $thanks->body_html)]);
            app(PublishFlow::class)->handle($flow, $this->w->owner->id);
            $flow->refresh()->forceFill(['status' => Flow::ACTIVE, 'activated_at' => now()])->save();
        });
    }
}
