<?php

use App\Domain\Flows\Support\TemplatePreview;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Support\FlowFixtures;

uses(FlowFixtures::class);

/* El mensaje en cada paso de la automatización (M3 de la revisión de diciembre): GET flows/options trae el texto. */

beforeEach(function () {
    $this->flowWorld();
});

function stepTemplate($test, array $row): string
{
    $id = strtoupper((string) Str::ulid());
    DB::table('templates')->insert($row + [
        'id' => $id, 'workspace_id' => $test->ws->id, 'category' => 'marketing', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return 'tpl_'.$id;
}

it('trae el texto de cada plantilla para el paso: WhatsApp con su estado de Meta, SMS y la primera línea del correo', function () {
    $own = stepTemplate($this, ['channel' => 'whatsapp', 'name' => 'Carrito', 'body_text' => "Hola {{ contacto.nombre }}, tu carrito:\n{{ carrito.url_restaurar }}",
        'wa_template_id' => $this->approvedWaTemplate('carrito', 'REJECTED')]);
    DB::table('wa_templates')->where('id', DB::table('templates')->where('id', substr($own, 4))->value('wa_template_id'))->update(['rejected_reason' => 'INCORRECT_CATEGORY']);

    // Una enlazada sin texto propio toma el cuerpo de la aprobada, con cada {{n}} cambiado por lo que lo llena.
    $waId = $this->approvedWaTemplate('pago');
    DB::table('wa_templates')->where('id', $waId)->update(['components' => json_encode([
        ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Tu pedido'],
        ['type' => 'BODY', 'text' => 'Hola {{1}}, tu pedido {{2}} espera el pago. {{3}}'],
    ])]);
    $linked = stepTemplate($this, ['channel' => 'whatsapp', 'name' => 'Pago pendiente', 'wa_template_id' => $waId,
        'variables' => json_encode(['body' => ['1' => '{{ contacto.nombre }}', '2' => '{{ pedido.numero }}']])]);

    $sms = stepTemplate($this, ['channel' => 'sms', 'name' => 'Aviso', 'body_text' => '{{ tienda.nombre }}: vuelve pronto']);
    $mail = stepTemplate($this, ['channel' => 'email', 'name' => 'Correo', 'subject' => 'Olvidaste algo', 'preheader' => null,
        'body_html' => '<html><head><title>x</title><style>.a{color:red}</style></head><body><!-- nada --><p>Tus productos</p><div>te esperan &amp; más</div></body></html>']);
    $withPre = stepTemplate($this, ['channel' => 'email', 'name' => 'Con preencabezado', 'subject' => 'Hola', 'preheader' => 'Solo hoy', 'body_html' => '<p>Otro</p>']);
    stepTemplate($this, ['channel' => 'email', 'name' => 'Vieja', 'status' => 'archived', 'subject' => 'Archivada']);

    $res = $this->actingAs($this->owner)->getJson($this->api('/options'))->assertOk();
    $by = collect($res->json('templates'))->keyBy('id');

    expect($by->has(substr($own, 0)))->toBeTrue()
        ->and($by->pluck('name'))->not->toContain('Vieja')
        ->and($by[$own])->toMatchArray(['channel' => 'whatsapp', 'preview' => "Hola {{ contacto.nombre }}, tu carrito:\n{{ carrito.url_restaurar }}", 'wa_status' => 'REJECTED', 'wa_rejected_reason' => 'la categoría no corresponde al contenido', 'subject' => null])
        ->and($by[$linked]['preview'])->toBe('Hola {{ contacto.nombre }}, tu pedido {{ pedido.numero }} espera el pago. {{3}}')
        ->and($by[$linked]['wa_status'])->toBe('APPROVED')
        ->and($by[$sms])->toMatchArray(['preview' => '{{ tienda.nombre }}: vuelve pronto', 'wa_status' => null])
        ->and($by[$mail])->toMatchArray(['subject' => 'Olvidaste algo', 'preview' => "Tus productos\nte esperan & más"])
        ->and($by[$withPre]['preview'])->toBe('Solo hoy');
});

it('recorta los textos largos y solo ve las plantillas de su espacio de trabajo', function () {
    stepTemplate($this, ['channel' => 'sms', 'name' => 'Largo', 'body_text' => str_repeat('a', 900)]);
    $preview = collect(TemplatePreview::options($this->ws->id))->firstWhere('name', 'Largo')['preview'];
    expect(mb_strlen((string) $preview))->toBe(TemplatePreview::MAX)->and($preview)->toEndWith('…');

    $other = $this->workspaceFor($this->userWith2fa());
    DB::table('templates')->insert(['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $other->id, 'channel' => 'sms', 'name' => 'Ajena',
        'category' => 'marketing', 'status' => 'ready', 'body_text' => 'secreto', 'created_at' => now(), 'updated_at' => now()]);
    $names = collect($this->actingAs($this->owner)->getJson($this->api('/options'))->json('templates'))->pluck('name')->all();
    expect($names)->toContain('Largo')->not->toContain('Ajena');
});
