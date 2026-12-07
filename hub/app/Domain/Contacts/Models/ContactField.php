<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Models;

use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un campo propio del contacto (`custom_attribute_defs`, modelo-de-datos.md §2): la definición de un dato que el negocio
 * quiere tener de cada persona (talla, barrio, mascota…). El valor va en `contacts.custom_attributes[key]`, que leen los
 * segmentos (`custom.<key>`), los flujos, la importación y el perfil. Desde la 0.24.0 se crean en el panel y el agente con
 * IA llena los que tienen `ai_fill` (`Agent\Tools\OrganizeTools`). La regla de los valores es `Support\ContactFieldValues`.
 *
 * @property string $id
 * @property string $workspace_id
 * @property string $key no cambia: es lo que guardan los contactos y lo que nombran los segmentos
 * @property string $label
 * @property string $type text | number | date | bool | enum
 * @property list<string>|null $options las opciones de un `enum`
 * @property string|null $source de dónde salió (manual, import…)
 * @property bool $is_sensitive no entra en segmentos de marketing (cumplimiento.md §2) ni lo llena la IA
 * @property bool $ai_fill el agente con IA lo puede llenar con lo que escribe el cliente
 * @property string|null $ai_hint qué guardar aquí (lo lee la IA)
 * @property int $position
 * @property string|null $created_by
 */
class ContactField extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'cfd';

    public const TYPES = ['text', 'number', 'date', 'bool', 'enum'];

    /** Cuántos campos propios puede tener un espacio de trabajo. */
    public const MAX = 50;

    /** Cuántas opciones puede tener un campo de lista, y su largo. */
    public const OPTIONS_MAX = 30;

    public const OPTION_MAX = 60;

    public const LABEL_MAX = 60;

    public const HINT_MAX = 200;

    /** La clave: minúsculas, números y guion bajo, empieza por letra. */
    public const KEY = '/^[a-z][a-z0-9_]{0,39}$/';

    protected $table = 'custom_attribute_defs';

    protected $fillable = ['workspace_id', 'key', 'label', 'type', 'options', 'source', 'is_sensitive', 'ai_fill', 'ai_hint', 'position', 'created_by'];

    protected function casts(): array
    {
        return ['options' => 'array', 'is_sensitive' => 'boolean', 'ai_fill' => 'boolean', 'position' => 'integer'];
    }

    /** ¿Lo puede llenar el agente? (nunca un campo sensible) */
    public function fillableByAi(): bool
    {
        return $this->ai_fill && ! $this->is_sensitive;
    }

    /** @return list<string> */
    public function optionList(): array
    {
        return array_values(array_filter(array_map(fn ($o) => trim((string) $o), (array) ($this->options ?? [])), fn (string $o) => $o !== ''));
    }
}
