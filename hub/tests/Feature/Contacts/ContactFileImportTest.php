<?php

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactFile;
use App\Domain\Contacts\Support\UnreadableContactFile;
use App\Domain\Contacts\Support\XlsxReader;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/* Importar desde Excel (.xlsx) y desde los contactos del celular (.vcf) (0.33.0, revisión de módulos K15). */

beforeEach(function () {
    $this->useIngestInfrastructure();
    $this->owner = $this->userWith2fa();
    $this->ws = $this->workspaceFor($this->owner);
    $this->url = "/api/w/{$this->ws->publicId()}/contacts/imports";
});

/** Un libro mínimo como lo guarda Excel: hoja por relación, textos compartidos, estilos con una fecha propia. */
function xlsxUpload(string $sheetData, string $strings = '', string $cellXfs = '<xf numFmtId="0"/>', bool $date1904 = false, ?string $brokenSheet = null): UploadedFile
{
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="'.$main.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        .'<workbookPr'.($date1904 ? ' date1904="1"' : '').'/><sheets><sheet name="Clientes" sheetId="1" r:id="rId3"/><sheet name="Otra" sheetId="2" r:id="rId4"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId4" Type="worksheet" Target="worksheets/sheet2.xml"/><Relationship Id="rId3" Type="worksheet" Target="/xl/worksheets/hoja.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/hoja.xml', $brokenSheet ?? '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.$main.'"><sheetData>'.$sheetData.'</sheetData></worksheet>');
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.$main.'"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>No es esta</t></is></c></row></sheetData></worksheet>');
    if ($strings !== '') {
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="'.$main.'">'.$strings.'</sst>');
    }
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="'.$main.'"><numFmts count="1"><numFmt numFmtId="164" formatCode="[$-240A]dd/mm/yyyy;@"/></numFmts>'
        .'<cellStyleXfs count="2"><xf numFmtId="0"/><xf numFmtId="164"/></cellStyleXfs><cellXfs>'.$cellXfs.'</cellXfs></styleSheet>');
    $zip->close();

    return new UploadedFile($path, 'Clientes feria.xlsx', null, null, true);
}

function vcfUpload(string $content): UploadedFile
{
    return UploadedFile::fake()->createWithContent('contactos.vcf', str_replace("\n", "\r\n", $content));
}

function clientsSheet(): UploadedFile
{
    $strings = '<si><t>Nombre</t></si><si><t>Celular</t></si><si><t>Cumpleaños</t></si><si><t>Ana Ruiz</t></si>'
        .'<si><r><t>Lu</t></r><r><t>is</t></r><rPh sb="0" eb="1"><t>ルイス</t></rPh></si>';
    $rows = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="inlineStr"><is><t>Correo</t></is></c><c r="E1" t="s"><v>2</v></c></row>'
        .'<row r="2"><c r="A2" t="s"><v>3</v></c><c r="B2"><v>3001234567</v></c><c r="C2" t="inlineStr"><is><t>ana@ejemplo.com</t></is></c><c r="D2" t="str"><f>"VIP"</f><v>VIP</v></c><c r="E2" s="1"><v>32874</v></c></row>'
        .'<row r="3"/>'
        .'<row r="4"><c r="A4" t="s"><v>4</v></c><c r="B4"><v>5.73109876543E+11</v></c><c r="E4" t="e"><v>#N/A</v></c></row>';

    return xlsxUpload($rows, $strings, '<xf numFmtId="0"/><xf numFmtId="164" applyNumberFormat="1"/>');
}

it('lee la primera hoja de un Excel: textos compartidos, fechas, teléfonos como número y columnas sin nombre', function () {
    $res = $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => clientsSheet()], ['Accept' => 'application/json'])->assertOk();

    expect($res->json('kind'))->toBe('xlsx')
        ->and($res->json('headers'))->toBe(['Nombre', 'Celular', 'Correo', 'Columna D', 'Cumpleaños'])
        ->and($res->json('suggested'))->toBe(['Nombre' => 'first_name', 'Celular' => 'phone', 'Correo' => 'email', 'Columna D' => 'ignore', 'Cumpleaños' => 'birthday'])
        ->and($res->json('rows'))->toBe([
            ['Ana Ruiz', '3001234567', 'ana@ejemplo.com', 'VIP', '1990-01-01'],
            ['Luis', '573109876543', '', '', ''],
        ])
        ->and($res->json('dropped'))->toBe(0)
        ->and($res->json('truncated'))->toBeFalse();
});

it('importa el Excel con el mismo job que el CSV y no deja el archivo en el disco', function () {
    Storage::fake('local');
    $mapping = json_encode(['Nombre' => 'first_name', 'Celular' => 'phone', 'Correo' => 'email', 'Columna D' => 'ignore', 'Cumpleaños' => 'birthday']);
    $res = $this->actingAs($this->owner)->post($this->url, ['file' => clientsSheet(), 'mapping' => $mapping], ['Accept' => 'application/json'])->assertStatus(202);

    $show = $this->actingAs($this->owner)->getJson("{$this->url}/{$res->json('id')}")->assertOk();
    expect($show->json('status'))->toBe('completed')
        ->and($show->json('filename'))->toBe('Clientes feria.xlsx')
        ->and($show->json('totals'))->toMatchArray(['rows' => 2, 'created' => 2, 'invalid' => 0])
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    app(CurrentWorkspace::class)->run($this->ws, function () {
        $people = Contact::query()->get()->keyBy(fn ($c) => $c->first_name);
        expect($people['Ana Ruiz']->phone)->toBe('+573001234567')
            ->and($people['Ana Ruiz']->getAttribute('birthday')?->toDateString())->toBe('1990-01-01')
            ->and($people['Luis']->phone)->toBe('+573109876543');
    });
});

it('entiende las fechas del sistema de 1904 y repite encabezados con un número', function () {
    $rows = '<row r="1"><c r="A1" t="inlineStr"><is><t>Teléfono</t></is></c><c r="B1" t="inlineStr"><is><t>teléfono</t></is></c><c r="C1" t="inlineStr"><is><t>Nacimiento</t></is></c></row>'
        .'<row r="2"><c r="A2"><v>3001112233</v></c><c r="B2"><v>3002223344</v></c><c r="C2" s="1"><v>31412</v></c></row>';
    $res = $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => xlsxUpload($rows, '', '<xf numFmtId="0"/><xf numFmtId="14"/>', true)], ['Accept' => 'application/json'])->assertOk();

    expect($res->json('headers'))->toBe(['Teléfono', 'teléfono (2)', 'Nacimiento'])
        ->and($res->json('rows.0'))->toBe(['3001112233', '3002223344', '1990-01-01']);
});

it('lee los contactos del celular de Android y del iPhone y dice cuántos no traen cómo escribirles', function () {
    $vcf = <<<'VCF'
        BEGIN:VCARD
        VERSION:2.1
        N;CHARSET=UTF-8;ENCODING=QUOTED-PRINTABLE:Ru=C3=ADz;Mar=
        =C3=ADa;;;
        FN;CHARSET=UTF-8;ENCODING=QUOTED-PRINTABLE:Mar=C3=ADa Ru=C3=ADz
        TEL;HOME:6068801234
        TEL;CELL;PREF:+57 310 555 1234
        EMAIL;HOME:maria@ejemplo.com
        PHOTO;ENCODING=BASE64;JPEG:/9j/4AAQSkZJRgABAQ
        END:VCARD
        BEGIN:VCARD
        VERSION:3.0
        N:Gómez;Pedro;;;
        FN:Pedro Gómez
        item1.TEL;type=VOICE:6068800000
        item2.TEL;type=CELL;type=VOICE:(300) 765-4321
        item3.ADR;type=HOME:;;Calle 10 # 5-20;Manizales;Caldas;170001;Colombia
        BDAY:1985-07-20
        ORG:Ferretería El Tornillo\, S.A.S.;Ventas
        NOTE:Cliente desde 2019 y muy cumplido\, siempre pide
          factura
        END:VCARD
        BEGIN:VCARD
        VERSION:3.0
        FN:Sin datos
        NOTE:no tiene teléfono ni correo
        END:VCARD
        BEGIN:VCARD
        VERSION:4.0
        FN:Laura
        TEL;VALUE=uri;TYPE=cell:tel:+57-301-222-3333
        BDAY;X-APPLE-OMIT-YEAR=1604:1604-03-15
        END:VCARD
        VCF;

    $res = $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => vcfUpload($vcf)], ['Accept' => 'application/json'])->assertOk();

    expect($res->json('kind'))->toBe('vcf')
        ->and($res->json('dropped'))->toBe(1)
        ->and($res->json('headers'))->toBe(['Nombre', 'Apellido', 'Teléfono', 'Correo', 'Ciudad', 'Cumpleaños', 'Empresa'])
        ->and($res->json('suggested'))->toBe(['Nombre' => 'first_name', 'Apellido' => 'last_name', 'Teléfono' => 'phone', 'Correo' => 'email', 'Ciudad' => 'city', 'Cumpleaños' => 'birthday', 'Empresa' => 'ignore'])
        ->and($res->json('rows'))->toBe([
            ['María', 'Ruíz', '+57 310 555 1234', 'maria@ejemplo.com', '', '', ''],
            ['Pedro', 'Gómez', '(300) 765-4321', '', 'Manizales', '1985-07-20', 'Ferretería El Tornillo, S.A.S.'],
            ['Laura', '', '+57-301-222-3333', '', '', '', ''],
        ]);
});

it('importa los contactos del celular sin darles permiso para promociones', function () {
    $vcf = "BEGIN:VCARD\nVERSION:3.0\nN:Gómez;Pedro;;;\nTEL;TYPE=CELL:300 765 4321\nADR:;;;Manizales;;;\nEND:VCARD\nBEGIN:VCARD\nVERSION:3.0\nFN:Sin datos\nEND:VCARD\n";
    $mapping = json_encode(['Nombre' => 'first_name', 'Apellido' => 'last_name', 'Teléfono' => 'phone', 'Correo' => 'email', 'Ciudad' => 'city', 'Cumpleaños' => 'birthday', 'Empresa' => 'ignore']);
    $res = $this->actingAs($this->owner)->post($this->url, ['file' => vcfUpload($vcf), 'mapping' => $mapping], ['Accept' => 'application/json'])->assertStatus(202);

    $show = $this->actingAs($this->owner)->getJson("{$this->url}/{$res->json('id')}")->assertOk();
    expect($show->json('totals'))->toMatchArray(['rows' => 1, 'created' => 1, 'consents' => 0]);
    app(CurrentWorkspace::class)->run($this->ws, function () {
        $pedro = Contact::query()->sole();
        expect($pedro->phone)->toBe('+573007654321')->and($pedro->first_name)->toBe('Pedro')->and($pedro->last_name)->toBe('Gómez');
    });
});

it('rechaza con palabras lo que no es un CSV, un Excel ni un .vcf', function () {
    $pdf = UploadedFile::fake()->createWithContent('lista.pdf', "%PDF-1.4\n%âãÏÓ\n1 0 obj\n<<>>\nendobj\n");
    $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => $pdf], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'Sube un archivo CSV, de Excel (.xlsx) o los contactos de tu celular (.vcf).');

    // Un zip que no es un libro de Excel (un documento de Word, por ejemplo).
    $path = (string) tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', '<w:document/>');
    $zip->close();
    $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => new UploadedFile($path, 'lista.docx', null, null, true)], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'Sube un archivo CSV, de Excel (.xlsx) o los contactos de tu celular (.vcf).');

    // Un Excel dañado.
    $broken = xlsxUpload('', '', '<xf numFmtId="0"/>', false, '<?xml version="1.0"?><worksheet><sheetData><row><c><v>1</v></row>');
    $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => $broken], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'No pudimos leer el archivo. Ábrelo y guárdalo otra vez como .xlsx, o expórtalo como CSV.');
});

it('traduce referencias, números y fechas de Excel', function () {
    expect(XlsxReader::column('A1'))->toBe(0)
        ->and(XlsxReader::column('AB12'))->toBe(27)
        ->and(XlsxReader::letters(27))->toBe('AB')
        ->and(XlsxReader::letters(0))->toBe('A')
        ->and(XlsxReader::number('5.73001234567E+11'))->toBe('573001234567')
        ->and(XlsxReader::number('12.5'))->toBe('12.5')
        ->and(XlsxReader::date(32874.75))->toBe('1990-01-01')
        ->and(XlsxReader::date(31412, true))->toBe('1990-01-01');
});

it('rechaza con palabras un Excel pequeño que se infla en memoria y no lo lee entero (0.42.0)', function () {
    // Un texto compartido de 1.000 letras repetido en 66.000 celdas: el zip pesa pocos KB y la hoja, más de 64 MB.
    $long = str_repeat('a', 1000);
    $cells = '';
    for ($c = 0; $c < XlsxReader::MAX_COLUMNS; $c++) {
        $cells .= '<c r="'.XlsxReader::letters($c).'1" t="s"><v>0</v></c>';
    }
    $sheet = str_repeat('<row>'.$cells.'</row>', 330);
    $bomb = xlsxUpload($sheet, '<si><t>'.$long.'</t></si>');
    expect(filesize($bomb->getRealPath()))->toBeLessThan(200 * 1024);

    $this->actingAs($this->owner)->post("{$this->url}/preview", ['file' => $bomb], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonPath('errors.file.0', 'El archivo de Excel es demasiado grande. Divídelo en partes o guárdalo como CSV.');

    // El tope cuenta lo que se guarda (texto y celdas): con uno bajo, una hoja normal también se corta.
    $small = clientsSheet()->getRealPath();
    expect(XlsxReader::rows($small))->toHaveCount(3);
    expect(fn () => XlsxReader::rows($small, 300))->toThrow(UnreadableContactFile::class, 'too_large');

    // Muchos textos compartidos cortos también cuentan: no solo sus letras.
    $strings = str_repeat('<si><t>a</t></si>', 20);
    $file = xlsxUpload('<row><c r="A1" t="s"><v>0</v></c></row>', $strings)->getRealPath();
    expect(XlsxReader::rows($file, 10_000))->toBe([[0 => 'a']]);
    expect(fn () => XlsxReader::rows($file, 500))->toThrow(UnreadableContactFile::class, 'too_large');

    // Una celda en la última columna haría de cada fila una de 200: el CSV relleno tiene tope.
    $rows = [[XlsxReader::MAX_COLUMNS - 1 => 'x'], ...array_fill(0, intdiv(XlsxReader::MAX_CELLS, XlsxReader::MAX_COLUMNS), [0 => 'a'])];
    expect(fn () => ContactFile::fromSheet($rows))->toThrow(UnreadableContactFile::class, 'too_large');
    expect(ContactFile::fromSheet(array_slice($rows, 0, 100))['csv'])->toStartWith('"Columna A",');
});
