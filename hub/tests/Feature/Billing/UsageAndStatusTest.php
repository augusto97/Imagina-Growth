<?php

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Billing\Mail\BillingNoticeMail;
use App\Domain\Billing\Mail\UsageAlertMail;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Billing\Usage\BillingStatus;
use App\Domain\Billing\Usage\ComputeUsage;
use App\Domain\Billing\Usage\EvaluateBillingStatus;
use App\Domain\Billing\Usage\UsageCalculator;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Intelligence\Ai\Keys\Models\AiProviderKey;
use App\Domain\Intelligence\Ai\Support\AiMeter;
use App\Domain\Intelligence\Ai\Support\AiRouter;
use App\Domain\Notices\Models\Notice;
use App\Domain\Workspaces\Models\Account;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->artisan('igr:plans:sync')->assertSuccessful();
    $this->owner = $this->userWith2fa(['email' => 'duena@pinturas.co']);
    $this->ws = $this->workspaceFor($this->owner);
    DB::table('accounts')->where('id', $this->ws->account_id)->update(['plan_id' => 'tienda_inicio', 'billing_email' => 'cobros@pinturas.co']);
    app(PlanResolver::class)->refresh($this->ws);
    Mail::fake();
});

function billingOrders($ws, int $n, ?CarbonImmutable $at = null): void
{
    $rows = [];
    for ($i = 0; $i < $n; $i++) {
        $rows[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $ws->id, 'site_id' => 'S1', 'external_id' => (string) Str::uuid(), 'status' => 'processing', 'is_paid' => true, 'currency' => 'COP', 'total' => 50000, 'created_at' => $at ?? now(), 'updated_at' => now()];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('orders')->insert($chunk);
    }
}

it('calcula el uso del mes: pedidos, contactos activos, mensajes por canal, tokens de IA', function () {
    billingOrders($this->ws, 5);
    billingOrders($this->ws, 3, CarbonImmutable::now()->subMonths(2)); // otro mes: no cuenta
    $other = $this->workspaceFor($this->userWith2fa(), 'Otra');
    billingOrders($other, 7); // otro espacio: no cuenta
    $msg = fn (string $channel, string $kind) => ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'channel' => $channel, 'direction' => 'out', 'kind' => $kind, 'source_type' => 'flow', 'status' => 'delivered', 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    DB::table('messages')->insert([$msg('email', 'marketing'), $msg('email', 'transactional'), $msg('whatsapp', 'marketing'), $msg('whatsapp', 'utility'), $msg('whatsapp', 'service'), $msg('sms', 'marketing')]);
    DB::table('ai_usage')->insert(['workspace_id' => $this->ws->id, 'date' => now('America/Bogota')->toDateString(), 'feature' => 'analyst', 'model' => 'm', 'requests' => 1, 'tokens_in' => 1000, 'tokens_out' => 500, 'cost_usd' => 0.42]);

    app(CurrentWorkspace::class)->run($this->ws, function () {
        Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Activa', 'email_bidx' => str_repeat('a', 64), 'last_seen_at' => now()]);
        Contact::query()->create(['workspace_id' => $this->ws->id, 'first_name' => 'Dormida', 'email_bidx' => str_repeat('b', 64), 'last_seen_at' => now()->subMonths(3)]);
    });

    $values = app(ComputeUsage::class)->handle($this->ws);

    expect($values['orders'])->toBe(5)
        ->and($values['contacts'])->toBe(1)
        ->and($values['emails'])->toBe(2)
        ->and($values['wa_marketing'])->toBe(1)
        ->and($values['wa_utility'])->toBe(1)
        ->and($values['wa_service'])->toBe(1)
        ->and($values['sms'])->toBe(1)
        ->and($values['ai_tokens'])->toBe(1500);
    $row = DB::table('usage_counters')->where('workspace_id', $this->ws->id)->where('period', UsageCalculator::currentPeriod($this->ws))->first();
    expect((int) $row->orders)->toBe(5)->and($row->computed_at)->not->toBeNull();
});

it('avisa al 80 % y al 100 % una sola vez por umbral y periodo', function () {
    billingOrders($this->ws, 240); // 80 % de 300
    app(ComputeUsage::class)->handle($this->ws);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, fn (UsageAlertMail $m) => $m->threshold === 80 && $m->metric === 'orders');
    Mail::assertSent(UsageAlertMail::class, 2); // dueña + correo de cobro, una vez

    billingOrders($this->ws, 60); // 100 %
    app(ComputeUsage::class)->handle($this->ws);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, 4);
    Mail::assertSent(UsageAlertMail::class, fn (UsageAlertMail $m) => $m->threshold === 100 && $m->hasTo('cobros@pinturas.co'));
    $sent = json_decode((string) DB::table('usage_counters')->where('workspace_id', $this->ws->id)->value('alerts_sent'), true);
    expect(array_keys($sent))->toEqualCanonicalizing(['orders:80', 'orders:100']);
});

it('pasado el 100 % entra en gracia, suspende al terminar la gracia y vuelve a activa con el plan correcto', function () {
    billingOrders($this->ws, 300);
    app(ComputeUsage::class)->handle($this->ws);
    $account = Account::query()->find($this->ws->account_id);
    expect(BillingStatus::forWorkspace($this->ws))->toBe(BillingStatus::GRACE)
        ->and(BillingStatus::of($account->id))->toBe(BillingStatus::ACTIVE); // 0.81.0: el volumen es del negocio
    $graceEnds = CarbonImmutable::parse((string) DB::table('workspaces')->where('id', $this->ws->id)->value('usage_grace_ends_at'));
    expect((int) round(now()->diffInDays($graceEnds)))->toBe(7);
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->status === 'grace' && $m->reason === 'overage');

    // Durante la gracia todo sigue.
    expect(app(Entitlements::class)->allows($this->ws, 'marketing_sends'))->toBeTrue();

    app(EvaluateBillingStatus::class)->handle($account, CarbonImmutable::now()->addDays(8));
    expect(BillingStatus::forWorkspace($this->ws))->toBe(BillingStatus::SUSPENDED)
        ->and(app(Entitlements::class)->allows($this->ws, 'marketing_sends'))->toBeFalse()
        ->and(app(Entitlements::class)->allows($this->ws, 'imports'))->toBeFalse();
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->status === 'suspended');

    // Sube de plan: el uso ya cabe y la cuenta vuelve a activa.
    DB::table('accounts')->where('id', $account->id)->update(['plan_id' => 'tienda_crece']);
    app(PlanResolver::class)->refresh($this->ws);
    app(EvaluateBillingStatus::class)->handle($account);
    expect(BillingStatus::forWorkspace($this->ws))->toBe(BillingStatus::ACTIVE)
        ->and(DB::table('workspaces')->where('id', $this->ws->id)->value('usage_grace_ends_at'))->toBeNull();
});

it('una factura vencida también abre la gracia', function () {
    DB::table('billing_invoices')->insert(['id' => strtoupper((string) Str::ulid()), 'account_id' => $this->ws->account_id, 'number' => 'IGR-2026-9999', 'period' => '2026-10-01', 'lines' => '[]', 'total' => 10, 'currency' => 'USD', 'status' => 'overdue', 'created_at' => now(), 'updated_at' => now()]);
    $account = Account::query()->find($this->ws->account_id);
    expect(app(EvaluateBillingStatus::class)->reasons($account))->toBe(['overdue'])
        ->and(app(EvaluateBillingStatus::class)->handle($account))->toBe(BillingStatus::GRACE);
    Mail::assertSent(BillingNoticeMail::class, fn (BillingNoticeMail $m) => $m->reason === 'overdue' && str_contains($m->render(), 'factura vencida'));
});

it('el comando recorre los espacios y acepta uno solo', function () {
    billingOrders($this->ws, 2);
    $this->artisan('igr:billing:usage', ['--workspace' => $this->ws->publicId()])->assertSuccessful();
    expect((int) DB::table('usage_counters')->where('workspace_id', $this->ws->id)->value('orders'))->toBe(2);
    $this->artisan('igr:billing:usage', ['--workspace' => 'ws_no_existe'])->assertFailed();
    $this->artisan('igr:billing:usage')->assertSuccessful();
});

it('los correos de aviso salen bien renderizados y con la marca', function () {
    billingOrders($this->ws, 300);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, function (UsageAlertMail $m) {
        $html = $m->render();

        return str_contains($html, '/facturacion') && str_contains($html, 'pedidos');
    });
});

/** Lo que ya gastó este mes la IA: la que paga la plataforma o la de la clave del negocio. */
function billingAiSpent($ws, float $usd, string $source = 'platform'): void
{
    DB::table('ai_usage')->upsert([['workspace_id' => $ws->id, 'date' => now()->toDateString(), 'feature' => 'sales_agent', 'model' => 'm', 'source' => $source,
        'provider' => 'anthropic', 'requests' => 1, 'tokens_in' => 1, 'tokens_out' => 1, 'cost_usd' => $usd]], ['workspace_id', 'date', 'feature', 'model', 'source', 'provider'], ['cost_usd']);
}

/** @return list<string> */
function billingAiNotices($test): array
{
    return app(CurrentWorkspace::class)->run($test->ws, fn () => Notice::query()->where('kind', 'ai.budget')->where('user_id', $test->owner->id)->orderBy('id')->pluck('title')->all());
}

it('avisa al 80 % y al 100 % del cupo de IA, con lo que pasa con el agente, una vez por cupo', function () {
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => 'mixed']);
    app(CurrentWorkspace::class)->run($this->ws, fn () => AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6]));
    $limit = app(AiMeter::class)->budgetFor($this->ws);
    expect($limit)->toBeGreaterThan(0.0);

    billingAiSpent($this->ws, $limit * 0.79);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertNotSent(UsageAlertMail::class);

    billingAiSpent($this->ws, $limit * 0.8);
    app(ComputeUsage::class)->handle($this->ws);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, 2); // dueña + correo de cobro
    Mail::assertSent(UsageAlertMail::class, function (UsageAlertMail $m) {
        $html = $m->render();

        return $m->metric === 'ai_cost_usd' && $m->threshold === 80 && str_contains($html, 'deja de contestar') && str_contains($html, 'Ajustes → IA') && ! str_contains($html, 'No cortamos nada');
    });

    billingAiSpent($this->ws, $limit * 1.01);
    app(ComputeUsage::class)->handle($this->ws);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, 4);
    Mail::assertSent(UsageAlertMail::class, fn (UsageAlertMail $m) => $m->threshold === 100 && str_contains($m->render(), 'dejó de contestar'));
    expect(billingAiNotices($this))->toBe(['Ya usaste el 80 % de tu cupo de IA de este mes', 'Se acabó tu cupo de IA de este mes']);

    // Sube de plan: con el cupo nuevo se vuelve a avisar solo cuando se acerque.
    DB::table('plans')->where('id', 'tienda_inicio')->update(['limits' => json_encode(['ai_budget_usd' => (int) ceil($limit * 10)])]);
    app(PlanResolver::class)->refresh($this->ws);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, 4);
});

it('lo que gasta la clave del negocio no cuenta para el cupo, y de golpe al 100 % es un solo aviso', function () {
    config(['igr-ai.enabled' => true, 'igr-ai.api_key' => 'sk-ant-plataforma-0000', 'igr-ai.billing' => 'mixed']);
    $limit = app(AiMeter::class)->budgetFor($this->ws);
    billingAiSpent($this->ws, $limit * 5, 'own');
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertNotSent(UsageAlertMail::class);

    // El agente va con la clave del negocio: sigue, y el correo lo dice.
    app(CurrentWorkspace::class)->run($this->ws, function () {
        AgentSettings::query()->create(['workspace_id' => $this->ws->id, 'enabled' => true, 'default_mode' => 'auto', 'max_steps' => 6]);
        AiProviderKey::query()->create(['workspace_id' => $this->ws->id, 'provider' => 'openai', 'secret' => 'sk-proj-propia', 'hint' => 'opia', 'models' => ['m1'], 'status' => 'active']);
    });
    $settings = $this->ws->settings ?? [];
    data_set($settings, 'ai.models', ['main' => ['provider' => 'openai', 'model' => 'm1', 'effort' => null], 'fast' => null, 'features' => []]);
    $this->ws->forceFill(['settings' => $settings])->save();
    AiRouter::forget($this->ws->id);
    billingAiSpent($this->ws, $limit);
    app(ComputeUsage::class)->handle($this->ws);
    Mail::assertSent(UsageAlertMail::class, 2);
    Mail::assertSent(UsageAlertMail::class, fn (UsageAlertMail $m) => $m->threshold === 100 && str_contains($m->render(), 'sigue contestando') && ! str_contains($m->render(), 'dejó de contestar'));
});
