<?php

use App\Domain\Segments\Library\SegmentLibrary;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/*
 * Un solo nombre (0.81.0): en el panel, los correos y los mensajes de error se dice «grupo de clientes», no «segmento».
 * Las rutas, los permisos, las claves de la API y las cabeceras de los CSV no cambian.
 */

it('ni los textos del panel ni los de lang dicen «segmento»', function () {
    // Palabras del buscador, para quien escribe «segmentos» (`imagina_base.php`: el nombre del campo que ya se creó en Base).
    $allowed = ['segmentos audiencias rfm'];
    $found = [];
    foreach ([resource_path('js/locales/es-CO.json'), ...glob(resource_path('js/locales/*/*.json'))] as $file) {
        $walk = function (array $items, string $path) use (&$walk, &$found, $allowed, $file): void {
            foreach ($items as $key => $value) {
                if (is_array($value)) {
                    $walk($value, $path.'.'.$key);
                } elseif (is_string($value) && preg_match('/\bsegmentos?\b/iu', $value) === 1 && ! in_array($value, $allowed, true)) {
                    $found[] = basename($file).$path.'.'.$key.': '.$value;
                }
            }
        };
        $walk((array) json_decode((string) file_get_contents($file), true), '');
    }
    foreach (glob(lang_path('es/*.php')) as $file) {
        if (basename($file) === 'imagina_base.php') {
            continue;
        }
        foreach (Arr::dot((array) require $file) as $key => $value) {
            if (is_string($value) && preg_match('/\bsegmentos?\b/iu', $value) === 1) {
                $found[] = basename($file).'.'.$key.': '.$value;
            }
        }
    }
    expect($found)->toBe([]);
});

it('los errores del constructor hablan de grupos', function () {
    $owner = $this->userWith2fa();
    $ws = $this->workspaceFor($owner);
    $res = $this->actingAs($owner)->postJson("/api/w/{$ws->publicId()}/segments/preview", ['definition' => ['op' => 'and', 'conditions' => [
        ['type' => 'segment', 'segment_id' => 'sg_01J0000000000000000000000A', 'operator' => 'in'],
    ]]])->assertStatus(422);
    expect(json_encode($res->json(), JSON_UNESCAPED_UNICODE))->toContain('El grupo no existe.')->not->toContain('segmento ');
});

it('en Referidos los textos valen también para una clínica: ni tienda ni productos', function () {
    $texts = Arr::dot((array) json_decode((string) file_get_contents(resource_path('js/locales/es-CO/referrals.json')), true));
    // El cupón «en tu tienda» solo sale con WooCommerce conectado.
    expect(array_filter($texts, fn ($v, $k) => ! str_starts_with((string) $k, 'referrals.storeCoupon.') && is_string($v) && preg_match('/tienda|producto/iu', $v) === 1, ARRAY_FILTER_USE_BOTH))->toBe([]);
});

it('los grupos RFM ya creados cambian de descripción, y se puede deshacer; los de la persona no se tocan', function () {
    $ws = $this->workspaceFor($this->userWith2fa());
    app(SegmentLibrary::class)->install($ws);
    $describe = fn (string $key) => (string) DB::table('segments')->where('workspace_id', $ws->id)->where('system_key', $key)->value('description');
    $new = $describe('rfm_champions');
    expect($new)->toStartWith('Grupo según sus compras (RFM).');
    $own = DB::table('segments')->where('workspace_id', $ws->id)->where('system_key', 'not like', 'rfm\_%')->value('system_key');
    DB::table('segments')->where('workspace_id', $ws->id)->where('system_key', $own)->update(['description' => 'Segmento RFM. Mío']);

    $migration = require database_path('migrations/2027_10_19_810402_rename_rfm_group_descriptions.php');
    $migration->down();
    expect($describe('rfm_champions'))->toStartWith('Segmento RFM.');
    $migration->up();
    expect($describe('rfm_champions'))->toBe($new)->and($describe((string) $own))->toBe('Segmento RFM. Mío');
});
