<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Close;

use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Por qué se pierden (0.92.0, docs/diseno/venta-en-el-chat.md §4): la lista corta de motivos del negocio. **La** lista: el embudo, el chat, la página
 * de la cotización, los filtros, los informes, los grupos y la API leen de aquí.
 *
 * Nace apagada con la de fábrica. En el lead van la clave (`lost_reason_key`) y, aparte, lo que alguien escribió (`lost_reason`, el detalle).
 * Cambiar el nombre de un motivo conserva la clave, así los de antes siguen siendo los mismos; quitarlo lo guarda (`off`): ya no se puede
 * elegir, pero lo que se perdió por él se sigue llamando igual. «Otro» siempre está.
 */
final class LostReasons
{
    public const MAX = 15;

    public const LABEL_MAX = 60;

    public const OTHER = 'other';

    /** Los de fábrica, en su orden. */
    public const BUILT_IN = [
        'price' => 'Es caro',
        'competitor' => 'Compró en otro lado',
        'no_answer' => 'No volvió a contestar',
        'timing' => 'No era el momento',
        'not_offered' => 'No tenemos lo que busca',
        'too_far' => 'Estamos lejos',
        self::OTHER => 'Otro',
    ];

    /** @param  array<string, array{key: string, label: string, off: bool}>  $list */
    private function __construct(public readonly bool $on, private readonly array $list) {}

    public static function for(string $workspaceId): self
    {
        return self::from(LeadSettings::for($workspaceId)->lost_reasons);
    }

    /** @param  array<string, mixed>|null  $stored */
    public static function from(?array $stored): self
    {
        $list = [];
        foreach ((array) ($stored['list'] ?? []) as $r) {
            if (is_array($r) && is_string($r['key'] ?? null) && is_string($r['label'] ?? null)) {
                $list[$r['key']] = ['key' => $r['key'], 'label' => $r['label'], 'off' => (bool) ($r['off'] ?? false)];
            }
        }
        if ($list === []) {
            foreach (self::BUILT_IN as $key => $label) {
                $list[$key] = ['key' => $key, 'label' => (string) __($label), 'off' => false];
            }
        }
        $list[self::OTHER] ??= ['key' => self::OTHER, 'label' => (string) __(self::BUILT_IN[self::OTHER]), 'off' => false];

        return new self((bool) ($stored['on'] ?? false), $list);
    }

    /** @return list<array{key: string, label: string, off: bool}> los que se pueden elegir primero; los que se quitaron, al final */
    public function all(): array
    {
        $all = array_values($this->list);

        return [...array_values(array_filter($all, fn (array $r) => ! $r['off'])), ...array_values(array_filter($all, fn (array $r) => $r['off']))];
    }

    /** @return array<string, string> los que se pueden elegir: clave => nombre */
    public function live(): array
    {
        return array_column(array_filter($this->list, fn (array $r) => ! $r['off']), 'label', 'key');
    }

    public function has(?string $key): bool
    {
        return $key !== null && isset($this->list[$key]);
    }

    /** El nombre del motivo, también si ya se quitó de la lista. */
    public function label(?string $key): ?string
    {
        return $key !== null ? ($this->list[$key]['label'] ?? null) : null;
    }

    /** El motivo en una línea, para quien lee texto (el correo, el evento, la API, Imagina Base): «Es caro · Pidió 30% de descuento». */
    public function text(?string $key, ?string $detail): ?string
    {
        $label = $this->label($key);
        $detail = $label !== null ? $this->detail($key, $detail) : self::clean($detail);

        return $label !== null && $detail !== null ? $label.' · '.$detail : ($label ?? $detail);
    }

    /** Lo que se escribió, sin repetir el nombre del motivo. */
    public function detail(?string $key, ?string $text): ?string
    {
        $text = self::clean($text);
        $label = $this->label($key);
        if ($text === null || $label === null) {
            return $text;
        }
        if (LostWords::plain($text) === LostWords::plain($label)) {
            return null;
        }

        return self::clean(str_starts_with(mb_strtolower($text), mb_strtolower($label).' · ') ? mb_substr($text, mb_strlen($label) + 3) : $text);
    }

    /**
     * El motivo y el detalle que quedan en el lead. Una clave que nunca existió se ignora: una automatización o la API no se quedan sin mover el
     * lead por eso. Un texto igual al nombre de un motivo es ese motivo.
     *
     * @return array{0: string|null, 1: string|null}
     */
    public function read(?string $key, ?string $text): array
    {
        $key = $this->has($key) ? $key : null;
        if ($key === null && $this->on && self::clean($text) !== null) {
            $same = array_filter($this->live(), fn (string $label) => LostWords::plain($label) === LostWords::plain((string) $text));
            $key = $same !== [] ? (string) array_key_first($same) : null;
        }
        $detail = $this->detail($key, $text);

        return [$key, $detail !== null ? mb_substr($detail, 0, 120) : null];
    }

    /**
     * El de una venta que viene de otro programa: el motivo con el que se emparejó y, de detalle, lo que decía allá («Es caro · Muy caro para el
     * tamaño»), para no perderlo. Sin la lista es solo un texto: el nombre con el que se emparejó o, si no, como venía.
     *
     * @param  string|null  $label  con cuál de aquí se emparejó
     * @return array{0: string|null, 1: string|null}
     */
    public function brought(?string $label, string $text): array
    {
        [$key, $kept] = $this->read(null, $label ?? $text);

        return $key !== null ? $this->read($key, $text) : [null, $kept];
    }

    /** Lo que eligió una persona: si la lista cambió mientras tanto, se lo dice en vez de guardar otro. */
    public function picked(?string $key): ?string
    {
        if ($key !== null && ! isset($this->live()[$key])) {
            throw ValidationException::withMessages(['lost_reason_key' => __('Ese motivo ya no está en tu lista: elige otro.')]);
        }

        return $key;
    }

    /**
     * La lista nueva: con el nombre y el orden que vienen. Los que faltan se guardan apagados si algún lead los tiene o son de fábrica; uno
     * que se vuelve a escribir con el mismo nombre es el de antes.
     *
     * @param  list<array{key?: string|null, label: string}>  $reasons
     * @param  array<string, int>  $used  cuántos leads tiene cada uno
     */
    public function with(array $reasons, array $used): self
    {
        $list = [];
        $names = [];
        foreach ($reasons as $r) {
            $label = Str::squish($r['label']);
            $plain = LostWords::plain($label);
            if ($label === '' || isset($names[$plain])) {
                throw ValidationException::withMessages(['reasons' => $label === '' ? __('Escribe el nombre de cada motivo.') : __('«:label» está dos veces en la lista.', ['label' => $label])]);
            }
            $names[$plain] = true;
            $key = isset($r['key']) && $this->has($r['key']) && ! isset($list[$r['key']]) ? $r['key'] : null;
            if ($key === null) {
                $same = array_filter($this->list, fn (array $old) => LostWords::plain($old['label']) === $plain && ! isset($list[$old['key']]));
                $key = $same !== [] ? (string) array_key_first($same) : self::newKey($label, $this->list + $list);
            }
            $list[$key] = ['key' => $key, 'label' => $label, 'off' => false];
        }
        $list[self::OTHER] ??= ['off' => false] + $this->list[self::OTHER];
        if (count($list) > self::MAX) {
            throw ValidationException::withMessages(['reasons' => __('Máximo :max motivos: una lista corta se llena mejor.', ['max' => self::MAX])]);
        }
        foreach ($this->list as $key => $old) {
            if (! isset($list[$key]) && (isset(self::BUILT_IN[$key]) || ($used[$key] ?? 0) > 0)) {
                $list[$key] = ['off' => true] + $old;
            }
        }

        return new self($this->on, $list);
    }

    public function switched(bool $on): self
    {
        return new self($on, $this->list);
    }

    public function save(string $workspaceId): void
    {
        $settings = LeadSettings::for($workspaceId);
        $settings->lost_reasons = ['on' => $this->on, 'list' => array_values(array_map(fn (array $r) => ['key' => $r['key'], 'label' => $r['label']] + ($r['off'] ? ['off' => true] : []), $this->list))];
        $settings->save();
    }

    /** @return array<string, int> cuántos leads tiene cada motivo */
    public static function used(): array
    {
        return array_map('intval', Lead::query()->whereNotNull('lost_reason_key')->groupBy('lost_reason_key')->selectRaw('lost_reason_key, COUNT(*) AS n')->pluck('n', 'lost_reason_key')->all());
    }

    /** @param  array<string, mixed>  $taken */
    private static function newKey(string $label, array $taken): string
    {
        $base = trim(mb_substr(Str::slug($label, '_'), 0, 34), '_') ?: 'motivo';
        for ($key = $base, $i = 2; isset($taken[$key]) || isset(self::BUILT_IN[$key]); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    private static function clean(?string $text): ?string
    {
        $text = $text !== null ? trim($text) : '';

        return $text !== '' ? $text : null;
    }
}
