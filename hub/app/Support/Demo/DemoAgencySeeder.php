<?php

declare(strict_types=1);

namespace App\Support\Demo;

use App\Domain\Billing\Plans\PlanCatalog;
use App\Domain\Billing\Plans\PlanResolver;
use App\Domain\Workspaces\Actions\CreateWorkspace;
use App\Domain\Workspaces\Data\WorkspaceData;
use App\Domain\Workspaces\Enums\AccountRole;
use App\Domain\Workspaces\Enums\AccountType;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Demo de agencia (`igr:seed-demo --agencia`, 0.34.0, revisión de módulos A14, modulos.md M22): una cuenta de agencia
 * «Agencia Demo» con su dueño (`agencia@growth.test`, la misma clave de la demo de siempre), su propio negocio y tres
 * clientes de Colombia, México y Venezuela sin miembros directos. Así se ve el panel de agencia y, al entrar a un
 * cliente, la franja «Estás como soporte en …» con la sesión de soporte de verdad.
 *
 * Repetirla no duplica nada: busca la cuenta, el negocio y cada cliente por su nombre y solo crea lo que falta. No se
 * conecta ningún sitio ni se inventan ventas: el panel muestra a los clientes como recién creados.
 */
final class DemoAgencySeeder
{
    public const EMAIL = 'agencia@growth.test';

    /** La misma clave pública de la demo (`demo@growth.test`): no es un secreto y solo sirve fuera de producción. */
    public const PASSWORD = 'demo-growth-2026';

    public const ACCOUNT = 'Agencia Demo';

    public const PLAN = 'agencias';

    /** @var list<array{name: string, country: string, timezone: string, currency: string, locale: string, industry: string|null}> */
    public const CLIENTS = [
        ['name' => 'Café La Montaña', 'country' => 'CO', 'timezone' => 'America/Bogota', 'currency' => 'COP', 'locale' => 'es-CO', 'industry' => null],
        ['name' => 'Consultorio Dental Sonrisa', 'country' => 'MX', 'timezone' => 'America/Mexico_City', 'currency' => 'MXN', 'locale' => 'es-MX', 'industry' => 'salud_bienestar'],
        ['name' => 'Repuestos El Llano', 'country' => 'VE', 'timezone' => 'America/Caracas', 'currency' => 'USD', 'locale' => 'es-VE', 'industry' => null],
    ];

    public function __construct(private readonly CreateWorkspace $create, private readonly PlanResolver $plans) {}

    /**
     * @return array{created: bool, user: User, account: Account, own: Workspace, clients: list<Workspace>}
     */
    public function handle(): array
    {
        $result = DB::transaction(function (): array {
            $user = User::query()->firstOrCreate(['email' => self::EMAIL], ['name' => 'Agencia demo', 'password' => Hash::make(self::PASSWORD)]);
            $created = false;

            $account = $user->accounts()->where('accounts.name', self::ACCOUNT)->first();
            if (! $account instanceof Account) {
                $account = Account::query()->create(['type' => AccountType::Agency, 'name' => self::ACCOUNT, 'country' => 'CO', 'status' => 'active']);
                $account->users()->attach($user->id, ['role' => AccountRole::AgencyOwner->value]);
                $created = true;
            }
            if (PlanCatalog::ensure(self::PLAN)) {
                DB::table('accounts')->where('id', $account->id)->whereNull('plan_id')->update(['plan_id' => self::PLAN, 'updated_at' => now()]);
            }

            // El negocio de la propia agencia, del que su dueño sí es miembro: «/» lleva ahí y desde ahí al panel.
            $own = $this->find($account, self::ACCOUNT);
            if ($own === null) {
                $own = $this->create->createInAccount($account, new WorkspaceData(name: self::ACCOUNT), $user, $user);
                $created = true;
            }

            $clients = [];
            foreach (self::CLIENTS as $client) {
                $workspace = $this->find($account, $client['name']);
                if ($workspace === null) {
                    $workspace = $this->create->createInAccount($account, new WorkspaceData(
                        name: $client['name'], country: $client['country'], timezone: $client['timezone'],
                        currency: $client['currency'], locale: $client['locale'], industry: $client['industry'],
                    ), null, $user);
                    $created = true;
                }
                $clients[] = $workspace;
            }

            return ['created' => $created, 'user' => $user, 'account' => $account, 'own' => $own, 'clients' => $clients];
        });

        $this->plans->refreshAccount($result['account']);

        return $result;
    }

    private function find(Account $account, string $name): ?Workspace
    {
        return Workspace::query()->where('account_id', $account->id)->where('name', $name)->first();
    }
}
