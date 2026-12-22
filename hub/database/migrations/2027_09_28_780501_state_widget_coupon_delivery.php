<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los widgets guardados con los textos de fábrica que prometían enviar el cupón (0.78.0) pasan a decir que se recibe: sale
 * en la pantalla siempre y por el canal solo si se puede. Un texto que el negocio cambió queda como está. Los que se
 * titulan «… primera compra» y dan un cupón quedan solo para quien no ha comprado, como dice su título.
 */
return new class extends Migration
{
    private const TEXTS = [
        'Déjanos tu WhatsApp y te enviamos el cupón al instante.' => 'Déjanos tu WhatsApp y recibe tu cupón al instante.',
        'Déjanos tu correo y te enviamos el cupón al instante.' => 'Déjanos tu correo y recibe tu cupón al instante.',
        'Déjanos tu correo y te lo enviamos.' => 'Déjanos tu correo y recíbelo al instante.',
        '¿Te lo enviamos también por WhatsApp?' => '¿Quieres recibir también nuestras ofertas por WhatsApp?',
        'Déjanos tu WhatsApp y te enviamos el regalo para tu primera compra.' => 'Déjanos tu WhatsApp y recibe el regalo para tu primera compra.',
        'Déjanos tu WhatsApp y te enviamos el cupón para que termines tu compra cuando quieras.' => 'Déjanos tu WhatsApp y recibe tu cupón para terminar tu compra cuando quieras.',
        'Enviarme el cupón' => 'Quiero mi cupón',
    ];

    public function up(): void
    {
        $this->each(function (array $row): array {
            $coupon = $row['coupon_config'];
            if (($coupon['enabled'] ?? false) === true && ! array_key_exists('first_purchase_only', $coupon)) {
                $titles = [$row['content']['title'] ?? '', ...array_map(fn ($v) => $v['content']['title'] ?? '', $row['variants'])];
                if (array_filter($titles, fn ($t) => is_string($t) && str_contains(mb_strtolower($t), 'primera compra')) !== []) {
                    $row['coupon_config'] = ['first_purchase_only' => true] + $coupon;
                }
            }

            return $row;
        }, self::TEXTS);
    }

    public function down(): void
    {
        $this->each(function (array $row): array {
            unset($row['coupon_config']['first_purchase_only']);

            return $row;
        }, array_diff_key(array_flip(self::TEXTS), ['Quiero mi cupón' => true]));
    }

    /**
     * @param  Closure(array<string, array<mixed>>): array<string, array<mixed>>  $change
     * @param  array<string, string>  $texts
     */
    private function each(Closure $change, array $texts): void
    {
        $columns = ['content', 'variants', 'coupon_config'];
        DB::table('onsite_widgets')->whereIn('kind', ['popup', 'embedded_form', 'bar', 'teaser', 'two_step', 'quiz', 'referral_welcome'])
            ->select(['id', ...$columns])->chunkById(200, function ($widgets) use ($change, $texts, $columns): void {
                foreach ($widgets as $widget) {
                    $row = [];
                    foreach ($columns as $column) {
                        $row[$column] = (array) json_decode((string) $widget->{$column}, true);
                    }
                    $new = $change($row);
                    foreach (['content', 'variants'] as $column) {
                        array_walk_recursive($new[$column], function (&$value) use ($texts): void {
                            $value = is_string($value) ? ($texts[$value] ?? $value) : $value;
                        });
                    }
                    $update = [];
                    foreach ($columns as $column) {
                        if ($new[$column] !== $row[$column]) {
                            $update[$column] = json_encode($new[$column], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                        }
                    }
                    if ($update !== []) {
                        DB::table('onsite_widgets')->where('id', $widget->id)->update($update);
                    }
                }
            });
    }
};
