<?php

use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Cases\Http\Public\PublicCases;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Support\Net\FormStamp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/CaseFixtures.php';

/*
 * Ayudas de las pruebas de lo que ve el cliente de un caso (0.91.0, parte B): el formulario, la página del caso y «perdí mi enlace». Llevan el
 * prefijo `cfo`. Empiezan con `casSetup` y `cfoOn`.
 */

/** Prende el formulario. */
function cfoOn($test, array $more = []): void
{
    Storage::fake('local');
    CaseForm::save($test->ws, $more + ['on' => true]);
}

/** La dirección de las páginas de ese negocio, con la clave de su sitio. */
function cfoBase($test): string
{
    return '/p/'.BookingSettings::publicKey($test->ws->refresh());
}

/** Un sello de hace un minuto: nadie llena esto en menos. */
function cfoStamp($test, int $ago = 60): string
{
    return FormStamp::issue(PublicCases::stampScope($test->ws), now()->getTimestamp() - $ago);
}

/** Lo que alguien escribe: Luz, que no es cliente todavía. */
function cfoData($test, array $more = []): array
{
    return $more + ['kind' => 'claim', 'what' => 'La crema llegó destapada.', 'order' => '', 'name' => 'Luz Marina Pérez', 'email' => 'luz@ejemplo.com', 'phone' => '', 'website' => '', 't' => cfoStamp($test)];
}

function cfoSend($test, array $more = []): TestResponse
{
    return $test->post(cfoBase($test).'/pqr', cfoData($test, $more));
}

/** Los casos del negocio, del más viejo al más nuevo. */
function cfoCases($test): array
{
    return SupportCase::withoutWorkspaceScope()->where('workspace_id', $test->ws->id)->orderBy('number')->get()->all();
}

/** La página de ese caso. */
function cfoPage($test, SupportCase $case): string
{
    return cfoBase($test).'/caso/'.casIn($test, fn () => CaseLink::token($case));
}

/** Un caso que llegó por el formulario. */
function cfoCase($test, array $more = []): SupportCase
{
    return casOpen($test, $more + ['via' => 'form', 'by' => null, 'known' => false]);
}

function cfoPhoto(string $name = 'foto.jpg'): UploadedFile
{
    return UploadedFile::fake()->image($name, 40, 30);
}

/** Un archivo con lo que se le ponga adentro: el de pruebas dice el tipo que tiene el nombre, y aquí importa el contenido. */
function cfoFile(string $name, string $content, string $says = 'image/jpeg'): UploadedFile
{
    file_put_contents($path = (string) tempnam(sys_get_temp_dir(), 'cfo'), $content);

    return new UploadedFile($path, $name, $says, test: true);
}

/** Un PDF de verdad; con `$locked`, de los que dicen que llevan clave. */
function cfoPdf(string $name = 'factura.pdf', bool $locked = false): UploadedFile
{
    return cfoFile($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<".($locked ? '/Encrypt 5 0 R' : '').">>\n%%EOF", 'application/pdf');
}

/** Las identidades de Ana, como las de cualquiera que ya compró o escribió: por ellas se reconoce a quien llena el formulario. */
function cfoKnown($test): void
{
    casIn($test, function () use ($test): void {
        foreach (['email_hash' => $test->contact->email_bidx, 'phone_hash' => $test->contact->phone_bidx] as $type => $value) {
            ContactIdentity::query()->create(['workspace_id' => $test->ws->id, 'contact_id' => $test->contact->id, 'type' => $type, 'value' => $value]);
        }
    });
}

/** Sube uno solo, como lo hace la página. */
function cfoUpload($test, UploadedFile $file, ?string $to = null, array $more = []): TestResponse
{
    return $test->post($to ?? cfoBase($test).'/pqr/archivo', $more + ['file' => $file, 't' => cfoStamp($test)], ['Accept' => 'application/json']);
}
