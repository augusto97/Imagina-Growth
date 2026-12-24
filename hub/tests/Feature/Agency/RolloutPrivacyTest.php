<?php

use App\Domain\Agency\Models\AgencyTemplateVersion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Knowledge\Models\KnowledgeSource;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Agency\RolloutEdits;
use Tests\Feature\Agency\RolloutPieces;
use Tests\Feature\Agency\RolloutWorld;

/*
 * Lo que es de cada negocio nunca viaja y un cliente no sabe de otro (0.94.0, docs/diseno/para-la-agencia.md §2; docs/cumplimiento.md): se llevan los
 * seis tipos de pieza, con mejoras, y se busca en todas las tablas del que recibe.
 */

/** Todo lo que hay de un negocio en la base, tabla por tabla. @return array<string, string> */
function agrPrRows(string $workspaceId): array
{
    $out = [];
    foreach (Schema::getTableListing(schemaQualified: false) as $table) {
        if (Schema::hasColumn($table, 'workspace_id')) {
            $rows = DB::table($table)->where('workspace_id', $workspaceId)->get();
            if ($rows->isNotEmpty()) {
                $out[$table] = (string) json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    return $out;
}

it('en la cuenta del que recibe no queda nada del otro: ni nombre, ni teléfono, ni dirección, ni en su registro', function () {
    $r = RolloutWorld::make($this, ['uno']);
    $a = $r->w->a;
    $ids = RolloutPieces::all($a, $r->w->owner);
    RolloutPieces::faq($a, '¿Dónde están?', 'En la Calle 10 # 20-30. Llámanos al 300 123 4567 o entra a https://pinturas-la-14.test/contacto.');
    RolloutPieces::in($a, fn () => AgentSettings::query()->sole()->forceFill(['profile' => ['about' => 'Pinturas La 14 vende pinturas', 'policies' => ['envios' => 'Gratis desde $200.000']]])->save());
    $templates = [];
    foreach ($ids as $kind => $id) {
        $templates[$kind] = $r->save($kind, $id);
        $p[$kind] = $r->give($templates[$kind], ['uno'])['uno'];
    }
    // Una mejora que nombra al negocio, a su teléfono y a su sitio.
    foreach ($ids as $kind => $id) {
        RolloutEdits::setOne($kind, $a, $id, $r->w->owner, 'Pinturas La 14: escríbenos al +57 300 123 4567 o a ventas@pinturas-la-14.test, en https://pinturas-la-14.test/hoy');
        $r->improve($templates[$kind]);
        $r->take($templates[$kind], ['uno' => 'update'], publish: true);
        $r->detail($templates[$kind], 'uno');
        $r->table($templates[$kind]);
    }
    $own = ['Pinturas', 'pinturas-la-14', '300 123 4567', '3001234567', '300123', 'Calle 10', $a->id, $a->publicId(), 'Pinturas La 14'];
    foreach (agrPrRows($r->c['uno']->id) as $table => $rows) {
        foreach ($own as $text) {
            expect(str_contains($rows, $text))->toBeFalse("{$table} dice «{$text}»");
        }
    }
    // Lo que viaja tampoco lo guarda: ni las versiones de la plantilla.
    $payload = (string) json_encode(AgencyTemplateVersion::query()->get(['payload', 'changes'])->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach (['Pinturas', 'pinturas-la-14', '300 123 4567', 'Calle 10', '200.000'] as $text) {
        expect(str_contains($payload, $text))->toBeFalse("las versiones dicen «{$text}»");
    }
    // En lugar de lo del otro, lo suyo.
    expect(RolloutEdits::one('template', $r->c['uno'], $p['template']))->toContain('Zapatos Uno')
        ->and(RolloutPieces::in($r->c['uno'], fn () => KnowledgeSource::query()->pluck('question')->all()))->not->toContain('¿Dónde están?');
});

it('el cliente ve en su registro qué cambió la agencia y cuándo, sin nombrar a nadie más', function () {
    $r = RolloutWorld::make($this, ['uno', 'dos']);
    $flow = RolloutPieces::flow($r->w->a, $r->w->owner, publish: true);
    $template = $r->save('flow', $flow->publicId());
    $p = $r->give($template, ['uno', 'dos']);
    $r->turnOn('uno', 'flow', $p['uno']);
    RolloutEdits::setOne('flow', $r->w->a, $flow->publicId(), $r->w->owner, 'La mejora');
    $r->improve($template);
    $rollout = $r->take($template, ['uno' => 'update', 'dos' => 'update'], publish: true);
    $r->act($rollout['id'], 'undo', ['uno']);
    $r->clean();

    $owner = User::query()->findOrFail(DB::table('workspace_user')->where('workspace_id', $r->c['uno']->id)->value('user_id'));
    $this->actingAs($owner);
    $log = $this->getJson($r->w->api($r->c['uno'], 'audit-logs?type=agency'))->assertOk();
    $entries = collect($log->json('data'));
    expect($entries->pluck('action')->all())->toContain('agency.rollout_applied', 'agency.rollout_published', 'agency.rollout_undone', 'agency.template_applied');
    $entry = $entries->firstWhere('action', 'agency.rollout_published');
    // Quién fue, con la marca de la agencia aunque nunca haya entrado a esa cuenta, y qué cambió en palabras.
    expect($entry['actor']['kind'])->toBe('agency_support')->and($entry['actor']['name'])->toContain('Beto Agencia')
        ->and((string) json_encode($entry, JSON_UNESCAPED_UNICODE))->toContain('Gracias por tu compra')->toContain('Cambia el asunto del mensaje 2 (correo)');
    foreach (['Pinturas', 'Zapatos Dos', 'plantilla «', $r->c['dos']->publicId(), $r->w->a->publicId()] as $text) {
        expect($log->getContent())->not->toContain($text);
    }
    // Lo de la agencia (cuántos clientes, qué plantilla) queda en la cuenta de la agencia, no en la del cliente.
    expect(DB::table('audit_logs')->whereIn('action', ['agency.rollout_started', 'agency.template_improved', 'agency.installs_joined'])->whereNotNull('workspace_id')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'agency.rollout_started')->whereNotNull('account_id')->count())->toBe(1);
    // También se puede filtrar por la agencia.
    expect(collect($this->getJson($r->w->api($r->c['uno'], 'audit-logs?type=agency_support'))->assertOk()->json('data'))->pluck('action')->all())->toContain('agency.rollout_applied');
});
