<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Gallery;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Support\Net\SafeUrl;
use Illuminate\Validation\ValidationException;

/**
 * Lo que la persona pegó o eligió para una app de la lista, revisado (0.90.0, docs/diseno/conexiones-abiertas.md §3).
 *
 * Una clave nunca se devuelve: al cambiar la acción, la que quedó en blanco es la guardada. Dos claves que van juntas (Trello) se vuelven a
 * pedir juntas, porque guardadas son una sola. Y si la dirección pasa a ser de otro lugar, la clave guardada no la sigue: hay que ponerla otra vez.
 *
 * @phpstan-import-type AppInput from GalleryApp
 */
final class AppInputs
{
    /**
     * @param  array<string, string>  $marks  con qué se llena cada `[[x]]` de la llamada (sin las claves)
     * @param  array<string, array{value: string, label: string|null}>  $kept  lo que se guarda para volver a mostrarlo: ni claves ni direcciones que lo sean
     * @param  string|null  $secret  la clave, como va en la cabecera
     * @param  string|null  $hidden  la dirección, cuando ella es la clave
     */
    private function __construct(public readonly array $marks, public readonly array $kept, public readonly ?string $secret, public readonly ?string $hidden) {}

    /**
     * @param  array<string, mixed>  $given  `{inputs: {clave: valor}, labels: {clave: texto}, forget: [clave]}`
     * @param  list<string>|null  $marks  solo lo que hace falta para llenar esas marcas (al traer una lista a mitad de camino); null, todo
     *
     * @throws ValidationException
     */
    public static function read(GalleryApp $app, array $given, ?AgentAction $action, ?array $marks = null): self
    {
        $typed = (array) ($given['inputs'] ?? []);
        $filled = $kept = [];
        $hidden = null;
        foreach ($app->inputs as $input) {
            $key = $input['key'];
            if ($input['type'] === 'secret' || ($marks !== null && array_intersect(self::gives($input), $marks) === [])) {
                continue;
            }
            $value = self::clean($typed[$key] ?? null);
            $value = $value !== '' ? $value : ($input['secret'] ? (string) ($action->hidden_url ?? '') : (string) $input['default']);
            if ($value === '') {
                if (! $input['optional']) {
                    throw self::missing($input);
                }
                $filled[$key] = '';

                continue;
            }
            $value = self::checked($app, $input, $value);
            $filled = [$key => $value] + $filled + self::parts($input, $value);
            if ($input['secret']) {
                $hidden = $value;
            } else {
                $label = self::clean(((array) ($given['labels'] ?? []))[$key] ?? null);
                $kept[$key] = ['value' => $value, 'label' => $label === '' ? null : mb_substr($label, 0, 120)];
            }
        }

        return new self($filled, $kept, self::secret($app, $typed, (array) ($given['forget'] ?? []), $action, $hidden), $hidden);
    }

    /**
     * La clave lista para la cabecera, o null si no lleva.
     *
     * @param  array<array-key, mixed>  $typed
     * @param  array<array-key, mixed>  $forget
     */
    private static function secret(GalleryApp $app, array $typed, array $forget, ?AgentAction $action, ?string $hidden): ?string
    {
        $inputs = array_values(array_filter($app->inputs, fn (array $i): bool => $i['type'] === 'secret'));
        if ($app->auth === null || $inputs === []) {
            return null;
        }
        $values = [];
        foreach ($inputs as $input) {
            $values[$input['key']] = self::clean($typed[$input['key']] ?? null);
        }
        if (implode('', $values) === '') {
            $saved = (string) ($action->auth_secret ?? '');
            if ($saved !== '' && array_intersect(array_keys($values), $forget) === []) {
                $before = (string) ($action->hidden_url ?? '');
                if ($hidden !== null && $before !== '' && AgentAction::hostOnly($hidden) !== AgentAction::hostOnly($before)) {
                    throw ValidationException::withMessages(['inputs.'.$inputs[0]['key'] => __('La dirección es de otro lugar. Pon otra vez la clave, o quítala si allá no la usas.')]);
                }

                return $saved;
            }
        }
        $any = implode('', $values) !== '';
        foreach ($inputs as $input) {
            if ($values[$input['key']] !== '') {
                self::checked($app, $input, $values[$input['key']]);
            } elseif ($any || ! $input['optional']) {
                throw self::missing($input);
            }
        }

        return $any ? AppFill::text($app->auth['value'], $values) : null;
    }

    /**
     * @param  AppInput  $input
     *
     * @throws ValidationException
     */
    private static function checked(GalleryApp $app, array $input, string $value): string
    {
        $wrong = null;
        if ($input['type'] === 'address') {
            $value = str_contains($value, '://') ? $value : 'https://'.$value;
            if (SafeUrl::problem($value) !== null || preg_match('/[\s{}\[\]]/', $value) === 1) {
                $wrong = __('Esa dirección no sirve: debe empezar por https:// y poder abrirse desde internet. Cópiala completa de :app.', ['app' => $app->app]);
            }
        } elseif ($input['type'] === 'secret') {
            $wrong = preg_match('/[\s"\'<>]/u', $value) === 1 ? __('Va sin espacios ni comillas. Cópiala otra vez, completa.') : null;
        } elseif ($input['type'] === 'choice') {
            $manual = $input['manual']['pattern'] ?? null;
            $wrong = preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value) !== 1 || ($manual !== null && preg_match('~'.$manual.'~', $value) !== 1)
                ? ($input['manual']['wrong'] ?? __('Elige :what otra vez.', ['what' => mb_lcfirst($input['label'])])) : null;
        }
        if ($wrong === null && mb_strlen($value) > $input['max']) {
            $wrong = __('Es demasiado largo: copia solo eso.');
        }
        if (($input['pattern'] !== null && preg_match('~'.$input['pattern'].'~', $value) !== 1) || ($input['parts'] !== null && preg_match('~'.$input['parts'].'~', $value) !== 1)) {
            $wrong = $input['wrong'] !== '' ? $input['wrong'] : $wrong;
        }
        if ($wrong !== null) {
            throw ValidationException::withMessages(['inputs.'.$input['key'] => $wrong]);
        }

        return $value;
    }

    /**
     * Las partes de una dirección que la llamada usa por separado (la base y la tabla).
     *
     * @param  AppInput  $input
     * @return array<string, string>
     */
    private static function parts(array $input, string $value): array
    {
        if ($input['parts'] === null || preg_match('~'.$input['parts'].'~', $value, $m) !== 1) {
            return [];
        }

        return array_filter($m, is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Las marcas que llena.
     *
     * @param  AppInput  $input
     * @return list<string>
     */
    private static function gives(array $input): array
    {
        preg_match_all('/\(\?<([a-z_]+)>/', (string) $input['parts'], $m);

        return [$input['key'], ...$m[1]];
    }

    /** Sin lo que se cuela al copiar: espacios, comillas o los `< >` de un ejemplo. */
    private static function clean(mixed $value): string
    {
        return is_scalar($value) ? trim((string) preg_replace('/^[\s"\'“”«»<]+|[\s"\'“”«»>]+$/u', '', (string) $value)) : '';
    }

    /** @param  AppInput  $input */
    private static function missing(array $input): ValidationException
    {
        $what = ['what' => mb_lcfirst($input['label'])];

        return ValidationException::withMessages(['inputs.'.$input['key'] => $input['type'] === 'choice' ? __('Elige :what.', $what) : __('Falta :what.', $what)]);
    }
}
