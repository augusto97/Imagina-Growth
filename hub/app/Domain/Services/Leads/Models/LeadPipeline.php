<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Pipeline de leads: etapas con su tipo (`open`, `won`, `lost`). El simple (nuevo →
 * contactado → calificado → propuesta → ganado o perdido) se crea solo.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $name
 * @property list<array{key: string, label: string, kind: string}> $stages
 * @property bool $is_default
 * @property array<string, mixed>|null $stage_rules lo que hace la IA en cada etapa (0.46.0, `Support\StageRules`)
 * @property array<string, mixed>|null $intake qué leads nuevos entran solos a un embudo propio (0.78.0): `{services, origins}`
 */
class LeadPipeline extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'lpl';

    protected $fillable = ['workspace_id', 'name', 'stages', 'is_default', 'stage_rules', 'intake'];

    protected function casts(): array
    {
        return ['stages' => 'array', 'is_default' => 'boolean', 'stage_rules' => 'array', 'intake' => 'array'];
    }

    /**
     * La regla de entrada con las dos listas siempre presentes. El principal no tiene: recibe lo que ningún otro pide.
     *
     * @return array{services: list<string>, origins: list<string>}
     */
    public function intakeRule(): array
    {
        $rule = $this->is_default ? [] : (array) ($this->intake ?? []);
        $list = fn (string $key): array => array_values(array_filter((array) ($rule[$key] ?? []), fn ($v) => is_string($v) && trim($v) !== ''));

        return ['services' => $list('services'), 'origins' => $list('origins')];
    }

    /** ¿Un lead nuevo con ese origen o ese servicio entra a este embudo? Basta con que coincida uno. */
    public function takes(string $origin, ?string $service): bool
    {
        $rule = $this->intakeRule();
        if (in_array($origin, $rule['origins'], true)) {
            return true;
        }
        $service = mb_strtolower(trim((string) $service));
        foreach ($service !== '' ? $rule['services'] : [] as $word) {
            // Igual que el reparto por servicio de los vendedores (AssignLead): el nombre aparece en el del lead.
            if (str_contains($service, mb_strtolower(trim($word)))) {
                return true;
            }
        }

        return false;
    }

    /** @return array{key: string, label: string, kind: string}|null */
    public function stage(string $key): ?array
    {
        foreach ($this->stages as $stage) {
            if ($stage['key'] === $key) {
                return $stage;
            }
        }

        return null;
    }

    public function kindOf(string $key): string
    {
        return $this->stage($key)['kind'] ?? 'open';
    }
}
