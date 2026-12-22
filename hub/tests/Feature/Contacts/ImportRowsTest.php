<?php

use App\Domain\Consent\Models\ContactConsent;
use App\Domain\Contacts\Jobs\ImportContacts;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Models\ContactImport;
use App\Domain\Contacts\Support\ImportCountry;
use App\Domain\Contacts\Support\ImportDate;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Importar contactos sin dañar los datos (0.78.0, modulos.md M03): países y fechas como se escriben aquí, campos propios con
 * la misma revisión del perfil, filas que no entraron o entraron incompletas en un archivo para corregir, y por tramos.
 */

beforeEach(function () {
    $this->useIngestInfrastructure();
    Storage::fake('local');
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/contacts/imports";
    $this->in = fn (Closure $fn) => app(CurrentWorkspace::class)->run($this->ws, $fn);
    $this->upload = function (string $csv, array $mapping, array $extra = [], $user = null) {
        $id = $this->actingAs($user ?? $this->owner)->post($this->url, ['file' => UploadedFile::fake()->createWithContent('clientes.csv', $csv), 'mapping' => json_encode($mapping)] + $extra, ['Accept' => 'application/json'])
            ->assertStatus(202)->json('id');

        return $this->actingAs($this->owner)->getJson("{$this->url}/{$id}")->assertOk()->json();
    };
    $this->people = fn () => ($this->in)(fn () => Contact::query()->get()->keyBy(fn (Contact $c) => (string) $c->first_name));
});

it('entiende el país por nombre o código y con uno que no conoce usa el del negocio y avisa', function () {
    $csv = "Nombre,Celular,País\nLupe,55 1234 5678,México\nJuan,55 1234 5679,MEX\nPaz,9 6123 4567,Chile\nAna,300 123 4567,Kolombia\nLuis,300 123 4568,\n";
    $res = ($this->upload)($csv, ['Nombre' => 'first_name', 'Celular' => 'phone', 'País' => 'country']);

    $people = ($this->people)();
    expect($people['Lupe']->phone)->toBe('+525512345678')->and($people['Lupe']->country)->toBe('MX')
        ->and($people['Juan']->phone)->toBe('+525512345679')
        ->and($people['Paz']->phone)->toBe('+56961234567')->and($people['Paz']->country)->toBe('CL')
        ->and($people['Ana']->phone)->toBe('+573001234567')->and($people['Ana']->country)->toBeNull()
        ->and($people['Luis']->phone)->toBe('+573001234568')
        ->and($res['totals'])->toMatchArray(['rows' => 5, 'created' => 5, 'invalid' => 0, 'incomplete' => 1])
        ->and($res['errors'])->toHaveCount(1)
        ->and($res['errors'][0])->toMatchArray(['row' => 5, 'kind' => 'incomplete', 'message' => 'No reconocimos el país: el teléfono se leyó como de Colombia.'])
        ->and(ImportCountry::code('EE.UU.'))->toBe('US')->and(ImportCountry::code('república dominicana'))->toBe('DO')->and(ImportCountry::code('ve'))->toBe('VE')->and(ImportCountry::code('Narnia'))->toBeNull();
});

it('lee las fechas como día/mes/año, muestra cómo quedó la primera y avisa de las que no entiende', function () {
    $csv = "Nombre;Correo;Cumpleaños;Vence\nAna;ana@ejemplo.com;05/03/1990;25/12/2026\nLuis;luis@ejemplo.com;25/03/85;1/2/2027\nEva;eva@ejemplo.com;5 de marzo de 1990;\nLeo;leo@ejemplo.com;marzo;\n";
    $preview = $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
    expect($preview->json('dates.Cumpleaños'))->toBe(['raw' => '05/03/1990', 'value' => '1990-03-05', 'order' => 'dmy', 'unread' => 1])
        ->and($preview->json('dates'))->not->toHaveKeys(['Nombre', 'Correo']);

    $res = ($this->upload)($csv, ['Nombre' => 'first_name', 'Correo' => 'email', 'Cumpleaños' => 'birthday', 'Vence' => 'renewal_at']);
    $people = ($this->people)();
    $date = fn (string $name, string $field) => $people[$name]->getAttribute($field)?->toDateString();
    expect($date('Ana', 'birthday'))->toBe('1990-03-05')->and($date('Ana', 'renewal_at'))->toBe('2026-12-25')
        ->and($date('Luis', 'birthday'))->toBe('1985-03-25')->and($date('Luis', 'renewal_at'))->toBe('2027-02-01')
        ->and($date('Eva', 'birthday'))->toBe('1990-03-05')->and($date('Leo', 'birthday'))->toBeNull()
        ->and($res['errors'])->toHaveCount(1)->and($res['errors'][0]['row'])->toBe(5)->and($res['errors'][0]['message'])->toContain('día/mes/año');
});

it('decide el orden de las fechas con toda la columna', function () {
    expect(ImportDate::order(['05/03/1990', '25/03/1990']))->toBe('dmy')
        ->and(ImportDate::order(['05/03/1990', '03/25/1990']))->toBe('mdy')
        ->and(ImportDate::order(['05/03/1990']))->toBe('dmy')
        ->and(ImportDate::parse('05/03/1990', 'mdy'))->toBe('1990-05-03')
        ->and(ImportDate::parse('1990-03-05T00:00:00'))->toBe('1990-03-05')
        ->and(ImportDate::parse('5-mar-90', past: true))->toBe('1990-03-05')
        ->and(ImportDate::parse('March 5, 1990'))->toBe('1990-03-05')
        ->and(ImportDate::parse('31/02/1990'))->toBeNull()
        ->and(ImportDate::parse('01/01/2090', past: true))->toBeNull();
});

it('los campos propios se sugieren por su nombre y pasan por la misma revisión que en el perfil', function () {
    ($this->in)(function () {
        foreach ([['talla', 'Talla de zapato', 'number', null], ['tipo_de_piel', 'Tipo de piel', 'enum', ['Grasa', 'Seca']], ['ultima_visita', 'Última visita', 'date', null]] as [$key, $label, $type, $options]) {
            ContactField::query()->create(['workspace_id' => $this->ws->id, 'key' => $key, 'label' => $label, 'type' => $type, 'options' => $options]);
        }
    });
    $csv = "Nombre,Correo,talla de zapato,Tipo de piel,Última visita,Barrio\nAna,ana@ejemplo.com,37,grasa,05/03/2026,Chipre\nLuis,luis@ejemplo.com,mediana,Mixta,,Centro\n";
    $preview = $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)], ['Accept' => 'application/json'])->assertOk();
    expect($preview->json('suggested'))->toMatchArray(['talla de zapato' => 'custom:talla', 'Tipo de piel' => 'custom:tipo_de_piel', 'Última visita' => 'custom:ultima_visita', 'Barrio' => 'ignore']);

    $res = ($this->upload)($csv, ['Barrio' => 'custom:barrio'] + $preview->json('suggested'));
    $people = ($this->people)();
    expect($people['Ana']->custom_attributes)->toBe(['talla' => 37, 'tipo_de_piel' => 'Grasa', 'ultima_visita' => '2026-03-05', 'barrio' => 'Chipre'])
        ->and($people['Luis']->custom_attributes)->toBe(['barrio' => 'Centro'])
        ->and($res['totals'])->toMatchArray(['created' => 2, 'incomplete' => 1])
        ->and($res['errors'][0]['message'])->toContain('«Talla de zapato» no se guardó')->toContain('«Tipo de piel» no se guardó. Elige una de las opciones.');
});

it('separa las que no entraron de las incompletas, dice el total y da un archivo para corregir que no duplica a nadie', function () {
    $csv = "Nombre,Correo,Celular\n";
    for ($i = 1; $i <= 60; $i++) {
        $csv .= "Nadie {$i},sin-correo,123\n";
    }
    $csv .= "Ana,ana@ejemplo.com,12\nLuis,luis@ejemplo.com,3001234567\n";
    $mapping = ['Nombre' => 'first_name', 'Correo' => 'email', 'Celular' => 'phone'];
    $res = ($this->upload)($csv, $mapping);
    expect($res['totals'])->toMatchArray(['rows' => 62, 'created' => 2, 'invalid' => 60, 'incomplete' => 1])
        ->and(array_count_values(array_column($res['errors'], 'kind')))->toBe(['rejected' => 50, 'incomplete' => 1])
        ->and($res['issues_file'])->toBeTrue();

    $file = $this->actingAs($this->owner)->get("{$this->url}/{$res['id']}/issues")->assertOk()->streamedContent();
    $lines = explode("\n", trim($file));
    expect($lines)->toHaveCount(62) // encabezados + 60 + 1
        ->and($lines[0])->toBe("\xEF\xBB\xBFNombre,Correo,Celular,Fila,\"Qué pasó\"")
        ->and($lines[61])->toContain('Ana,ana@ejemplo.com,12,62,')
        ->and($file)->not->toContain('luis@ejemplo.com');
    // En el disco van cifradas.
    foreach (Storage::disk('local')->allFiles() as $path) {
        expect(Storage::disk('local')->get($path))->not->toContain('ana@ejemplo.com');
    }

    // El mismo archivo para corregir, ya corregido: entra y nadie se repite; el nuevo archivo no suma columnas.
    $again = ($this->upload)(str_replace('ejemplo.com,12,', 'ejemplo.com,3001234599,', $file), $mapping);
    expect($again['totals'])->toMatchArray(['rows' => 61, 'created' => 0, 'updated' => 1, 'invalid' => 60])
        ->and(($this->in)(fn () => Contact::query()->count()))->toBe(2)
        ->and(($this->people)()['Ana']->phone)->toBe('+573001234599');
    expect(strtok($this->get("{$this->url}/{$again['id']}/issues")->streamedContent(), "\n"))->toBe("\xEF\xBB\xBFNombre,Correo,Celular,Fila,\"Qué pasó\"");

    // Lo baja quien subió el archivo o quien exporta contactos; a los 7 días ya no está.
    $this->actingAs($this->addMember($this->ws, WorkspaceRole::Marketing))->get("{$this->url}/{$res['id']}/issues")->assertForbidden();
    expect(DB::table('audit_logs')->where('action', 'contacts.import_issues_downloaded')->count())->toBe(2);
    $this->travel(8)->days();
    $this->actingAs($this->owner)->get("{$this->url}/{$res['id']}/issues")->assertNotFound();
    $this->artisan('igr:retention:purge')->assertSuccessful();
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

it('repetir el archivo no duplica ni cambia nada, y no le da el permiso declarado a un número que ya no es el del archivo', function () {
    $csv = "Nombre,Correo,Celular\nAna,ana@ejemplo.com,3001234567\n";
    $mapping = ['Nombre' => 'first_name', 'Correo' => 'email', 'Celular' => 'phone'];
    $consent = ['consent' => json_encode(['channels' => ['whatsapp'], 'source' => 'Formulario de la feria 2026', 'legal_basis' => 'written_form', 'date' => '2026-10-01'])];
    ($this->upload)($csv, $mapping, $consent);
    expect(($this->upload)($csv, $mapping)['totals'])->toMatchArray(['created' => 0, 'updated' => 0, 'skipped' => 1]);

    $ana = ($this->people)()['Ana'];
    $this->actingAs($this->owner)->patchJson("/api/w/{$this->ws->publicId()}/contacts/{$ana->publicId()}", ['phone' => '3001234599'])->assertOk();
    $res = ($this->upload)($csv, $mapping, $consent);
    expect($res['totals']['consents'])->toBe(0)->and($res['errors'][0]['message'])->toBe('Ya tenía otro teléfono: se dejó el que estaba.')
        ->and(($this->in)(fn () => ContactConsent::query()->count()))->toBe(0)
        ->and(($this->in)(fn () => Contact::query()->count()))->toBe(1);
});

it('sigue en otro job cuando se le acaba el tiempo y una fila mala no detiene a las demás', function () {
    $csv = "Nombre,Correo\n";
    for ($i = 1; $i <= 1100; $i++) {
        $csv .= "P{$i},p{$i}@ejemplo.com\n";
    }
    $import = ($this->in)(fn () => ContactImport::query()->create(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'filename' => 'c.csv', 'mapping' => ['Nombre' => 'first_name', 'Correo' => 'email'], 'status' => 'queued', 'path' => 'imports/x.enc']));
    Storage::disk('local')->put('imports/x.enc', Crypt::encryptString($csv));
    Contact::saving(function (Contact $c): void {
        if ($c->email === 'p700@ejemplo.com') {
            throw new RuntimeException('dato imposible');
        }
    });
    ImportContacts::dispatch($this->ws->id, $import->id, 0);

    $done = ($this->in)(fn () => $import->fresh());
    expect($done->status)->toBe('completed')->and($done->cursor)->toBe(1101)
        ->and($done->totals)->toMatchArray(['rows' => 1100, 'created' => 1099, 'invalid' => 1])
        ->and($done->errors)->toHaveCount(1)->and($done->errors[0]['row'])->toBe(701)
        ->and(Storage::disk('local')->exists('imports/x.enc'))->toBeFalse();
});

it('si el proceso muere, la importación queda como detenida y su archivo se borra', function () {
    $import = ($this->in)(fn () => ContactImport::query()->create(['workspace_id' => $this->ws->id, 'filename' => 'c.csv', 'mapping' => ['Correo' => 'email'], 'status' => 'running', 'path' => 'imports/y.enc']));
    Storage::disk('local')->put('imports/y.enc', 'x');
    (new ImportContacts($this->ws->id, $import->id))->failed(new RuntimeException('timeout'));
    $done = ($this->in)(fn () => $import->fresh());
    expect($done->status)->toBe('failed')->and($done->errors[0]['kind'])->toBe('stopped')->and(Storage::disk('local')->exists('imports/y.enc'))->toBeFalse();
});
