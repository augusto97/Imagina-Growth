<?php

use App\Domain\Api\Models\ApiClient;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Invitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Agency\AgencyWorld;

require_once __DIR__.'/../Feature/Api/ApiHelpers.php';

/*
 * Auditoría de seguridad 0.67.0, frente A: quién crea accesos y negocios nuevos.
 * - D6: desde una entrada de soporte de la plataforma no se crean accesos que duran más que la entrada (tokens,
 *   conexiones, invitaciones ni cambios de rol).
 * - A7/D4: una persona abre como mucho `igr.self_service_accounts` cuentas propias sin plan, y crear negocios tiene tope
 *   por hora.
 */

beforeEach(function () {
    Mail::fake();
    apiEntitlements();
});

describe('soporte de la plataforma (D6)', function () {
    beforeEach(function () {
        $this->admin = $this->userWith2fa(['name' => 'Ana Plataforma', 'is_platform_admin' => true]);
        $this->owner = $this->userWith2fa(['name' => 'Laura Dueña']);
        $this->ws = $this->workspaceFor($this->owner, 'Negocio A');
        $this->member = $this->addMember($this->ws, WorkspaceRole::Marketing);
        $this->actingAs($this->admin)
            ->postJson("/api/platform/workspaces/{$this->ws->publicId()}/support", ['reason' => 'Revisar la conexión de WhatsApp'])
            ->assertCreated();
        $this->api = fn (string $path) => "/api/w/{$this->ws->publicId()}/{$path}";
    });

    it('desde una entrada de soporte no se crean tokens, conexiones, invitaciones ni roles', function () {
        $this->actingAs($this->admin)->getJson(($this->api)('integrations/tokens'))->assertOk(); // sí ve y ayuda
        $this->actingAs($this->admin)->postJson(($this->api)('integrations/tokens'), ['name' => 'x', 'scopes' => ['contacts:read']])->assertForbidden();
        $this->actingAs($this->admin)->postJson(($this->api)('integrations/ecosystem/crm'), [])->assertForbidden();
        $this->actingAs($this->admin)->postJson(($this->api)('invitations'), ['email' => 'yo@atacante.co', 'role' => 'admin'])->assertForbidden();
        $this->actingAs($this->admin)->patchJson(($this->api)("members/{$this->member->publicId()}"), ['role' => 'admin'])->assertForbidden();

        expect(ApiClient::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0)
            ->and(Invitation::withoutWorkspaceScope()->where('workspace_id', $this->ws->id)->count())->toBe(0)
            ->and(DB::table('workspace_user')->where('user_id', $this->member->id)->value('role'))->toBe('marketing');
    });

    it('el dueño del negocio sí los crea', function () {
        $this->actingAs($this->owner)->postJson(($this->api)('integrations/tokens'), ['name' => 'Zapier', 'scopes' => ['contacts:read']])->assertCreated();
        $this->actingAs($this->owner)->postJson(($this->api)('invitations'), ['email' => 'nuevo@tienda.co', 'role' => 'admin'])->assertCreated();
    });
});

describe('negocios propios (A7/D4)', function () {
    beforeEach(function () {
        config(['igr.self_service_accounts' => 2]);
    });

    it('una persona invitada abre como mucho dos cuentas propias sin plan', function () {
        $owner = $this->userWith2fa();
        $ws = $this->workspaceFor($owner);
        $viewer = $this->addMember($ws, WorkspaceRole::Viewer);
        $create = fn ($user, string $name) => $this->actingAs($user)->postJson('/api/workspaces', ['name' => $name, 'country' => 'CO']);

        $create($viewer, 'Uno')->assertCreated();
        $create($viewer, 'Dos')->assertCreated();
        $before = Account::query()->count();
        $create($viewer, 'Tres')->assertUnprocessable()->assertJsonValidationErrors('name');
        expect(Account::query()->count())->toBe($before);

        // Una cuenta con un plan que asignó la plataforma no cuenta: un cliente que paga sigue abriendo negocios.
        $account = DB::table('workspaces')->join('workspace_user', 'workspace_user.workspace_id', '=', 'workspaces.id')
            ->where('workspace_user.user_id', $viewer->id)->where('workspaces.name', 'Uno')->value('workspaces.account_id');
        DB::table('accounts')->where('id', $account)->update(['plan_id' => 'conversaciones']);
        $create($viewer, 'Tres')->assertCreated();
    });

    it('quien administra la plataforma no tiene tope y una agencia sigue creando clientes en su cuenta', function () {
        $admin = $this->userWith2fa(['is_platform_admin' => true]);
        foreach (['A', 'B', 'C'] as $name) {
            $this->actingAs($admin)->postJson('/api/workspaces', ['name' => "Plataforma {$name}", 'country' => 'CO'])->assertCreated();
        }
        $w = AgencyWorld::make($this);
        foreach (['Cliente 1', 'Cliente 2', 'Cliente 3'] as $name) {
            $this->actingAs($w->member)->postJson('/api/workspaces', ['name' => $name, 'account_id' => 'acc_'.$w->agency->id])->assertCreated();
        }
    });

    it('crear negocios tiene tope por hora para cada persona', function () {
        config(['igr.self_service_accounts' => 0]);
        $user = $this->userWith2fa();
        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($user)->postJson('/api/workspaces', ['name' => "Negocio {$i}", 'country' => 'CO'])->assertCreated();
        }
        $this->actingAs($user)->postJson('/api/workspaces', ['name' => 'Negocio 11', 'country' => 'CO'])->assertStatus(429)->assertHeader('Retry-After');
        // Otra persona no se ve afectada.
        $this->actingAs($this->userWith2fa())->postJson('/api/workspaces', ['name' => 'Otro', 'country' => 'CO'])->assertCreated();
    });
});
