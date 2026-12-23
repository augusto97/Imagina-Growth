<?php

use App\Domain\Bookings\Actions\AppointmentNotifier;
use App\Domain\Bookings\Actions\ChangeAppointment;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Templates\Liquid\LiquidSandbox;
use App\Domain\Templates\Rendering\SampleData;
use App\Domain\Templates\Rendering\TemplateVariables;
use App\Domain\Templates\Support\SmsEstimate;
use App\Domain\Templates\Support\VariableCatalog;
use Illuminate\Support\Facades\File;

require_once __DIR__.'/PackageFixtures.php';

/*
 * Lo que se le escribe a quien agenda con un paquete (0.83.0, docs/diseno/paquetes-sesiones.md §4): la confirmación y los recordatorios
 * dicen qué sesión es, y al cancelar, si la recuperó. Una cita sin paquete recibe exactamente los textos de siempre.
 */

beforeEach(fn () => packageSetup($this));

/** @return list<array<string, mixed>> */
function pmSent($test, string $channel): array
{
    return array_values(array_map(fn ($m) => $m->context, array_filter($test->mailer->dispatched, fn ($m) => $m->channel->value === $channel)));
}

it('la confirmación y los recordatorios dicen qué sesión es, y la cancelación si la recuperó', function () {
    packageManual($this, ['alreadyUsed' => 2]);
    packageBook($this, at: $this->at->subDay());
    $a = packageAppointment($this, packageBook($this));
    expect(collect(pmSent($this, 'email'))->last()['text'])->toContain("\n\nEs la 4 de 10 de tu paquete.\n\nVer, reprogramar o cancelar: ")->not->toContain('por pagar')->not->toContain('Recibimos');

    bookingIn($this->ws, fn () => ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'whatsapp', 'provider' => 'imagina_whats', 'display_name' => 'Ventas', 'status' => 'active', 'is_default' => true]));
    $this->travelTo($this->at->subHours(23));
    $this->artisan('igr:bookings:tick')->assertSuccessful();
    expect(collect(pmSent($this, 'whatsapp'))->first(fn ($c) => $c['cita']['paquete'] === 'Es la 4 de 10 de tu paquete.')['text'])
        ->toMatch('/^Te recordamos tu cita con .+: Clase de yoga, el .+\)\. Es la 4 de 10 de tu paquete\. Responde «Confirmo»/u')->not->toContain('pagar');

    // Cancelar con menos de 24 horas: no la recupera. La de otra semana, sí.
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $a, 'contact'));
    expect(collect(pmSent($this, 'whatsapp'))->last()['text'])->toContain('Cancelamos tu cita')->toContain('No recuperas la sesión de tu paquete. Si quieres agendar otra: ');
    $b = packageAppointment($this, packageBook($this, at: $this->at->addDays(7)));
    expect(collect(pmSent($this, 'whatsapp'))->last()['text'])->toContain('quedó agendada: Clase de yoga, el ')->toContain('). Es la 5 de 10 de tu paquete. Para verla, cambiarla o cancelarla: ');
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, $b, 'contact'));
    expect(collect(pmSent($this, 'whatsapp'))->last()['text'])->toContain('Recuperaste la sesión. Te quedan 6 de 10. Si quieres agendar otra: ');
});

it('una cita sin paquete recibe los textos de siempre, aunque el negocio venda paquetes', function () {
    $a = packageAppointment($this, packageBook($this));
    $vars = bookingIn($this->ws, fn () => AppointmentNotifier::vars($this->ws, $a, $this->service));
    $business = (string) ($this->ws->legal_name ?: $this->ws->name);
    expect($vars['paquete'])->toBe('')
        ->and(pmSent($this, 'email')[0]['text'])->toBe("Te esperamos.\n\nClase de yoga\nmiércoles 6 de enero a las 3:00 pm (presencial)\n\nVer, reprogramar o cancelar: {$vars['enlace']}\n\n{$business}")
        ->and(AppointmentNotifier::whatsAppText($this->ws, 'reminder_24h', $vars, $this->service))
        ->toBe("Te recordamos tu cita con {$business}: Clase de yoga, el miércoles 6 de enero a las 3:00 pm (presencial). Responde «Confirmo» para confirmarla o «Reprogramar» si necesitas otra hora.");
    bookingIn($this->ws, fn () => app(ChangeAppointment::class)->cancel($this->ws, Appointment::query()->findOrFail($a->id), 'contact'));
    expect(collect(pmSent($this, 'email'))->last()['text'])->not->toContain('sesión')->not->toContain('paquete');
});

it('la variable está en el selector con su ejemplo, y sin paquete usa el respaldo', function () {
    $items = collect(bookingIn($this->ws, fn () => VariableCatalog::groups($this->ws)))->firstWhere('key', 'cita')['items'];
    $item = collect($items)->first(fn (array $i) => str_contains($i['expr'], 'cita.paquete'));
    expect($item['expr'])->toBe("{{ cita.paquete | default: 'Te esperamos.' }}")->and($item['example'])->toBe('Es la 4 de 10 de tu paquete.')
        ->and(SmsEstimate::LENGTHS['cita.paquete'])->toBe(32)->and(SampleData::forWorkspace($this->ws)['cita']['paquete'])->toBe('Es la 4 de 10 de tu paquete.');
    $render = fn (Appointment $a): string => bookingIn($this->ws, fn () => app(LiquidSandbox::class)->render('Hola. '.$item['expr'], ['cita' => AppointmentNotifier::vars($this->ws, $a, $this->service)], app(TemplateVariables::class)->register($this->ws)));
    expect($render(packageAppointment($this, packageBook($this))))->toBe('Hola. Te esperamos.');
    packageManual($this);
    expect($render(packageAppointment($this, packageBook($this, at: $this->at->addDay()))))->toBe('Hola. Es la 1 de 10 de tu paquete.');
    $ts = File::get(resource_path('js/features/templates/editor/liquid.ts')).File::get(resource_path('js/features/templates/sms.ts'));
    expect($ts)->toContain("'cita.paquete': 'apptPackage'")->toContain("'cita.paquete': 32");
});

it('los datos del paquete se eligen en el selector de variables, con su ejemplo y su nombre en el editor', function () {
    $items = collect(bookingIn($this->ws, fn () => VariableCatalog::groups($this->ws)))->firstWhere('key', 'paquete')['items'];
    $sample = SampleData::forWorkspace($this->ws);
    $render = fn (string $expr, array $vars): string => bookingIn($this->ws, fn () => app(LiquidSandbox::class)->render($expr, $vars, app(TemplateVariables::class)->register($this->ws)));
    $ts = File::get(resource_path('js/features/templates/editor/liquid.ts'));
    expect(array_column($items, 'example'))->toBe(array_values($sample['paquete']));
    foreach ($items as $item) {
        expect($render($item['expr'], $sample))->toBe($item['example']);
        preg_match('/paquete\.\w+/', $item['expr'], $path);
        expect($ts)->toContain("'{$path[0]}': '");
    }
    // Sin fecha de vencimiento, el mensaje sigue teniendo sentido.
    expect($render('Tu paquete vence: '.$items[3]['expr'], ['paquete' => ['vence' => '']]))->toBe('Tu paquete vence: sin fecha límite');
});
