<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Models;

use App\Domain\AgentApps\Mcp\AppAccess;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Otra app conectada con su enlace (0.90.0, docs/diseno/conexiones-abiertas.md §4 y §9).
 *
 * `secrets` (cifrado, nunca sale por la API ni al imprimir el modelo): `url`, el enlace entero; `key` y `header`, la clave y en qué encabezado va;
 * y de la entrada con cuenta: `access_token`, `refresh_token`, `client_id`, `client_secret`, `auth_method`, `token_endpoint`, `revoke_endpoint`,
 * `issuer`, `resource` y `scope`.
 *
 * `status`: `on` se puede usar; `login`, la app no nos deja entrar y alguien tiene que volver a entrar o cambiar la clave; `down`, no contesta y
 * se vuelve a intentar sola. Lo que se ofrece de ella está en `ai_agent_actions` (`type = mcp`).
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property string $service zapier | make | n8n | notion | other
 * @property string $host
 * @property string $auth none | key | login
 * @property array<string, mixed> $secrets
 * @property string|null $protocol
 * @property list<array<string, mixed>>|null $tools
 * @property int $tools_count
 * @property bool $tools_complete
 * @property string $status on | login | down
 * @property string|null $problem
 * @property Carbon|null $problem_at
 * @property int $failures
 * @property Carbon|null $expires_at
 * @property Carbon|null $checked_at
 * @property Carbon|null $next_check_at
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class AgentApp extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'apg';

    public const NAME_MAX = 60;

    protected $table = 'agent_apps';

    protected $fillable = ['workspace_id', 'name', 'service', 'host', 'auth', 'secrets', 'protocol', 'tools', 'tools_count', 'tools_complete', 'status', 'problem', 'problem_at',
        'failures', 'expires_at', 'checked_at', 'next_check_at', 'created_by'];

    protected $hidden = ['secrets'];

    /** @var array<string, mixed> */
    protected $attributes = ['service' => 'other', 'auth' => 'none', 'status' => 'on', 'failures' => 0, 'tools_count' => 0, 'tools_complete' => true];

    protected function casts(): array
    {
        return [
            'secrets' => 'encrypted:array', 'tools' => 'array', 'tools_count' => 'integer', 'tools_complete' => 'boolean', 'failures' => 'integer',
            'problem_at' => 'datetime', 'expires_at' => 'datetime', 'checked_at' => 'datetime', 'next_check_at' => 'datetime',
        ];
    }

    public function secret(string $name): ?string
    {
        $value = $this->secrets[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Con qué se entra ahora. Un permiso vencido lo renueva `AppTokens`, no esto. */
    public function access(): AppAccess
    {
        $token = $this->auth === 'login' ? $this->secret('access_token') : null;
        $key = $this->auth === 'key' ? $this->secret('key') : null;
        $header = $this->secret('header');

        return new AppAccess((string) $this->secret('url'), match (true) {
            $token !== null => ['Authorization' => 'Bearer '.$token],
            $key !== null && $header !== null => [$header => $key],
            $key !== null => ['Authorization' => 'Bearer '.$key],
            default => [],
        });
    }

    /**
     * Los pedazos que nunca se pueden mostrar, aunque los repita la app: sus claves, el enlace entero y lo que trae adentro.
     *
     * @return list<string>
     */
    public function secretTexts(): array
    {
        $url = (string) $this->secret('url');
        $texts = [$url, (string) parse_url($url, PHP_URL_QUERY)];
        foreach (['key', 'access_token', 'refresh_token', 'client_secret'] as $name) {
            $texts[] = (string) $this->secret($name);
        }
        // De la ruta, lo que parece una clave: largo y con números. «/api/v1/connect» no es un secreto.
        foreach (explode('/', (string) parse_url($url, PHP_URL_PATH)) as $step) {
            $texts[] = strlen($step) >= 12 && preg_match('/\d/', $step) === 1 ? $step : '';
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        array_walk_recursive($query, function (mixed $value) use (&$texts): void {
            $texts[] = is_string($value) ? $value : '';
        });
        $texts = array_values(array_unique(array_filter($texts, fn (string $t): bool => strlen($t) >= 6)));
        usort($texts, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        return $texts;
    }

    /** @return array<string, mixed>|null lo que se sabe de una de sus herramientas (`ToolCatalog`) */
    public function tool(string $name): ?array
    {
        foreach ($this->tools ?? [] as $tool) {
            if ($tool['name'] === $name) {
                return $tool;
            }
        }

        return null;
    }
}
