<?php

use Illuminate\Http\UploadedFile;

/*
 * Archivos como los que exportan otros programas, para las pruebas de «Traer mi embudo» (0.92.0). Los cargan los archivos de esta
 * carpeta con require_once.
 */

/** @param  list<list<string|int|float|null>>  $rows */
function importCsv(array $rows, string $sep = ',', string $eol = "\r\n"): string
{
    return implode('', array_map(fn (array $row) => implode($sep, array_map(function ($cell) use ($sep) {
        $cell = (string) $cell;

        return strpbrk($cell, "\"\n\r".$sep) !== false ? '"'.str_replace('"', '""', $cell).'"' : $cell;
    }, $row)).$eol, $rows));
}

/**
 * Un Excel con una o varias hojas. Una celda de texto va como texto; un número, como número; y `['date' => 46380.5]`, como fecha.
 *
 * @param  array<string, list<list<mixed>>>  $sheets
 */
function importXlsx(array $sheets): string
{
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $path = (string) tempnam(sys_get_temp_dir(), 'embudo');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
    $names = '';
    $links = '';
    $n = 0;
    foreach ($sheets as $name => $rows) {
        $n++;
        $names .= '<sheet name="'.htmlspecialchars((string) $name).'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
        $links .= '<Relationship Id="rId'.$n.'" Type="worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
        $data = '';
        foreach ($rows as $r => $cells) {
            $data .= '<row r="'.($r + 1).'">';
            foreach ($cells as $c => $cell) {
                $ref = ($c < 26 ? chr(65 + $c) : chr(64 + intdiv($c, 26)).chr(65 + $c % 26)).($r + 1);
                $data .= match (true) {
                    $cell === null, $cell === '' => '',
                    is_array($cell) => '<c r="'.$ref.'" s="1"><v>'.$cell['date'].'</v></c>',
                    is_string($cell) => '<c r="'.$ref.'" t="inlineStr"><is><t>'.htmlspecialchars($cell).'</t></is></c>',
                    default => '<c r="'.$ref.'"><v>'.$cell.'</v></c>',
                };
            }
            $data .= '</row>';
        }
        $zip->addFromString('xl/worksheets/sheet'.$n.'.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="'.$main.'"><sheetData>'.$data.'</sheetData></worksheet>');
    }
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="'.$main.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$names.'</sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$links.'</Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8"?><styleSheet xmlns="'.$main.'"><cellXfs><xf numFmtId="0"/><xf numFmtId="22"/></cellXfs></styleSheet>');
    $zip->close();
    $content = (string) file_get_contents($path);
    unlink($path);

    return $content;
}

/** @param  array<string, string>  $files */
function importZip(array $files, ?string $password = null): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'embudo');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($files as $name => $content) {
        $zip->addFromString($name, $content);
        if ($password !== null) {
            $zip->setEncryptionName($name, ZipArchive::EM_AES_256, $password);
        }
    }
    $zip->close();
    $content = (string) file_get_contents($path);
    unlink($path);

    return $content;
}

function importUpload(string $content, string $name = 'negocios.csv'): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'embudo');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

/** @param  array<string, int|float>  $rates  día → pesos por dólar */
function importRates(array $rates): void
{
    foreach ($rates as $date => $rate) {
        DB::table('fx_rates')->insert(['date' => $date, 'base' => 'USD', 'quote' => 'COP', 'rate' => $rate, 'source' => 'prueba', 'fetched_at' => now()]);
    }
}

/**
 * Los títulos y unas filas como las trae cada programa. Las personas son de mentira.
 *
 * @return array{0: list<string>, 1: list<list<string>>, 2: array<string, string>} títulos, filas y qué debe reconocer
 */
function importSample(string $from): array
{
    return match ($from) {
        'kommo' => [
            ['ID', 'Nombre del lead', 'Venta, $', 'Usuario responsable', 'Fecha de Creación', 'Creado por', 'Fecha de modificación', 'Modificado por', 'Etiquetas del lead', 'Tarea más próxima', 'Estatus del lead', 'Embudo', 'Cerrado en', 'Nombre completo (contacto)', 'Teléfono trabajo (contacto)', 'Correo trabajo (contacto)', 'Compañía', 'Marca del carro'],
            [
                ['18332001', 'Pintura fachada', '3200000', 'Paola Mejía', '02.11.2026 09:15:00', 'Robot', '20.11.2026 10:00:00', 'Paola Mejía', 'feria, vip', '30.11.2026 09:00:00', 'Cotizado', 'Ventas', '', 'Ana Ruiz', '+573001234567', 'ana@ejemplo.co', 'Casa Ruiz', 'Mazda'],
                ['18332002', 'Pintura oficina', '1500000', 'Carlos Peña', '15.10.2026 11:00:00', 'Robot', '25.10.2026 10:00:00', 'Carlos Peña', '', '', 'Logrado con éxito', 'Ventas', '25.10.2026 10:00:00', 'Luis Díaz', '+573109876543', '', '', ''],
                ['18332003', 'Fachada norte', '0', 'Paola Mejía', '01.09.2026 08:00:00', 'Robot', '05.09.2026 10:00:00', 'Paola Mejía', '', '', 'Venta Perdido', 'Ventas', '05.09.2026 10:00:00', 'Marta León', '+573201112233', 'marta@ejemplo.co', '', 'Kia'],
            ],
            ['ID' => 'deal_id', 'Nombre del lead' => 'title', 'Venta, $' => 'value', 'Usuario responsable' => 'owner', 'Fecha de Creación' => 'created', 'Creado por' => 'ignore', 'Fecha de modificación' => 'updated', 'Modificado por' => 'ignore',
                'Etiquetas del lead' => 'tags', 'Tarea más próxima' => 'next_step_at', 'Estatus del lead' => 'stage', 'Embudo' => 'pipeline', 'Cerrado en' => 'closed', 'Nombre completo (contacto)' => 'contact_name', 'Teléfono trabajo (contacto)' => 'phone',
                'Correo trabajo (contacto)' => 'email', 'Compañía' => 'company', 'Marca del carro' => 'note'],
        ],
        'hubspot' => [
            ['Record ID', 'Deal Name', 'Deal Stage', 'Close Date', 'Deal owner', 'Amount', 'Pipeline', 'Create Date', 'Last Modified Date', 'Closed Lost Reason', 'Closed Won Reason', 'Deal probability', 'Weighted amount', 'Amount in company currency', 'Currency', 'Next step', 'Number of Associated Contacts', 'Associated Contact IDs', 'Associated Contact', 'Associated Company', 'Original Source Type', 'Deal Description'],
            [
                ['9001', 'Curso de inglés', 'Contract sent', '2026-12-30 17:00', 'Paola Mejía', '1200000', 'Sales Pipeline', '2026-11-02 09:15', '2026-11-20 10:00', '', '', '0.9', '1080000', '1200000', 'COP', 'Llamar', '1', '501', 'Ana Ruiz (ana@ejemplo.co)', 'Casa Ruiz', 'Paid Social', 'Quiere empezar en enero'],
                ['9002', 'Curso de francés', 'Closed Lost', '2026-09-30 17:00', 'Paola Mejía', '900000', 'Sales Pipeline', '2026-08-02 09:15', '2026-09-30 17:00', 'Muy caro', '', '0', '0', '900000', 'COP', '', '1', '502', 'Luis Díaz (luis@ejemplo.co)', '', 'Direct Traffic', ''],
            ],
            ['Record ID' => 'deal_id', 'Deal Name' => 'title', 'Deal Stage' => 'stage', 'Close Date' => 'closed', 'Deal owner' => 'owner', 'Amount' => 'value', 'Pipeline' => 'pipeline', 'Create Date' => 'created', 'Last Modified Date' => 'updated',
                'Closed Lost Reason' => 'lost_reason', 'Closed Won Reason' => 'ignore', 'Deal probability' => 'ignore', 'Weighted amount' => 'ignore', 'Amount in company currency' => 'ignore', 'Currency' => 'currency', 'Next step' => 'next_step',
                'Number of Associated Contacts' => 'ignore', 'Associated Contact IDs' => 'contact_id', 'Associated Contact' => 'contact_name', 'Associated Company' => 'company', 'Original Source Type' => 'ignore', 'Deal Description' => 'notes'],
        ],
        'pipedrive' => [
            ['Trato - Título', 'Trato - Valor', 'Trato - Moneda de Valor', 'Trato - Valor ponderado', 'Trato - Organización', 'Trato - Persona de contacto', 'Trato - Embudo', 'Trato - Etapa', 'Trato - Estado', 'Trato - Propietario', 'Trato - Trato creado', 'Trato - Hora de actualización', 'Trato - Último cambio de etapa',
                'Trato - Fecha de la próxima actividad', 'Trato - Ganado en', 'Trato - Perdido en', 'Trato - Trato cerrado el', 'Trato - Motivo de pérdida', 'Trato - Fecha prevista de cierre', 'Trato - ID', 'Persona - Teléfono - Trabajo', 'Persona - Teléfono - Móvil', 'Persona - Correo electrónico - Trabajo', 'Organización - Teléfono'],
            [
                ['Remodelación cocina', '8500000', 'COP', '4250000', 'Casa Ruiz', 'Ana Ruiz', 'Obras', 'Propuesta', 'Abierto', 'Paola Mejía', '2026-11-02 09:15:00', '2026-11-20 10:00:00', '2026-11-10 10:00:00', '2026-12-01', '', '', '', '', '2026-12-30', '77', '', '+57 300 123 4567', 'ana@ejemplo.co', '6011112233'],
                ['Baño social', '2500000', 'COP', '0', '', 'Luis Díaz', 'Obras', 'Propuesta', 'Perdido', 'Carlos Peña', '2026-08-02 09:15:00', '2026-09-20 10:00:00', '2026-08-10 10:00:00', '', '', '2026-09-20 10:00:00', '2026-09-20 10:00:00', 'Se fue con otro', '', '78', '3109876543', '', '', ''],
                ['Fachada', '4500000', 'COP', '4500000', '', 'Marta León', 'Obras', 'Contrato', 'Ganado', 'Carlos Peña', '2026-07-02 09:15:00', '2026-08-20 10:00:00', '2026-08-10 10:00:00', '', '2026-08-20 10:00:00', '', '2026-08-20 10:00:00', '', '', '79', '3201112233', '', '', ''],
            ],
            ['Trato - Título' => 'title', 'Trato - Valor' => 'value', 'Trato - Moneda de Valor' => 'currency', 'Trato - Valor ponderado' => 'ignore', 'Trato - Organización' => 'company', 'Trato - Persona de contacto' => 'contact_name', 'Trato - Embudo' => 'pipeline', 'Trato - Etapa' => 'stage',
                'Trato - Estado' => 'status', 'Trato - Propietario' => 'owner', 'Trato - Trato creado' => 'created', 'Trato - Hora de actualización' => 'updated', 'Trato - Último cambio de etapa' => 'ignore', 'Trato - Fecha de la próxima actividad' => 'next_step_at', 'Trato - Ganado en' => 'won_at',
                'Trato - Perdido en' => 'lost_at', 'Trato - Trato cerrado el' => 'closed', 'Trato - Motivo de pérdida' => 'lost_reason', 'Trato - Fecha prevista de cierre' => 'note', 'Trato - ID' => 'deal_id', 'Persona - Teléfono - Trabajo' => 'phone', 'Persona - Teléfono - Móvil' => 'phone',
                'Persona - Correo electrónico - Trabajo' => 'email', 'Organización - Teléfono' => 'note'],
        ],
        'pipedrive-pt' => [
            ['Negócio - Título', 'Negócio - Valor', 'Negócio - Moeda de Valor', 'Negócio - Pessoa de contato', 'Negócio - Funil', 'Negócio - Etapa', 'Negócio - Status', 'Negócio - Proprietário', 'Negócio - Negócio criado em', 'Negócio - Data de ganho', 'Negócio - Data de perda', 'Negócio - Motivo da perda', 'Pessoa - Telefone', 'Pessoa - E-mail'],
            [
                ['Reforma', '8500.50', 'BRL', 'Ana Souza', 'Obras', 'Proposta', 'aberto', 'Paola', '2026-11-02 09:15:00', '', '', '', '+55 11 91234-5678', 'ana@ejemplo.br'],
                ['Pintura', '2500.00', 'BRL', 'Luis Lima', 'Obras', 'Contato', 'ganho', 'Paola', '2026-08-02 09:15:00', '2026-08-20 10:00:00', '', '', '+55 11 92234-5678', ''],
            ],
            ['Negócio - Título' => 'title', 'Negócio - Valor' => 'value', 'Negócio - Moeda de Valor' => 'currency', 'Negócio - Pessoa de contato' => 'contact_name', 'Negócio - Funil' => 'pipeline', 'Negócio - Etapa' => 'stage', 'Negócio - Status' => 'status', 'Negócio - Proprietário' => 'owner',
                'Negócio - Negócio criado em' => 'created', 'Negócio - Data de ganho' => 'won_at', 'Negócio - Data de perda' => 'ignore', 'Negócio - Motivo da perda' => 'ignore', 'Pessoa - Telefone' => 'phone', 'Pessoa - E-mail' => 'email'],
        ],
        'zoho' => [
            ['Record Id', 'Deal Name', 'Deal Owner', 'Amount', 'Stage', 'Closing Date', 'Account Name', 'Contact Name', 'Type', 'Lead Source', 'Probability (%)', 'Expected Revenue', 'Created By', 'Created Time', 'Modified Time', 'Reason For Loss', 'Tag', 'Description'],
            [
                ['zcrm_1', 'Seguro de vida', 'Paola Mejía', '1200000', 'Needs Analysis', '2026-12-30', 'Casa Ruiz', 'Ana Ruiz', 'New Business', 'Referral', '20', '240000', 'Paola Mejía', '2026-11-02 09:15:00', '2026-11-20 10:00:00', '', 'vip', 'Llamar en la tarde'],
                ['zcrm_2', 'Seguro de carro', 'Paola Mejía', '800000', 'Closed Lost', '2026-09-30', '', 'Luis Díaz', 'New Business', 'Web', '0', '0', 'Paola Mejía', '2026-08-02 09:15:00', '2026-09-30 10:00:00', 'Precio', '', ''],
            ],
            ['Record Id' => 'deal_id', 'Deal Name' => 'title', 'Deal Owner' => 'owner', 'Amount' => 'value', 'Stage' => 'stage', 'Closing Date' => 'closed', 'Account Name' => 'company', 'Contact Name' => 'contact_name', 'Type' => 'note', 'Lead Source' => 'source', 'Probability (%)' => 'ignore',
                'Expected Revenue' => 'ignore', 'Created By' => 'ignore', 'Created Time' => 'created', 'Modified Time' => 'updated', 'Reason For Loss' => 'lost_reason', 'Tag' => 'tags', 'Description' => 'notes'],
        ],
        'bitrix24' => [
            ['ID', 'Pipeline', 'Stage', 'Deal Name', 'Type', 'Source', 'Amount', 'Currency', 'Company', 'Contact', 'Responsible person', 'Created on', 'Modified on', 'Start date', 'End date', 'Closed', 'Comment', 'Contact: Work Phone', 'Contact: Work E-mail'],
            [
                ['41', 'General', 'Proposal', 'Muebles', 'Sale', 'Web', '3500000.00', 'Colombian peso', '', 'Ana Ruiz', 'Paola Mejía', '11/02/2026 09:15:00 am', '11/20/2026 10:00:00 am', '11/02/2026', '12/30/2026', 'No', '', '+573001234567', 'ana@ejemplo.co'],
                ['42', 'General', 'Deal won', 'Sala', 'Sale', 'Web', '2500000.00', 'Colombian peso', '', 'Luis Díaz', 'Paola Mejía', '08/13/2026 09:15:00 am', '09/20/2026 10:00:00 am', '08/13/2026', '09/20/2026', 'Yes', 'Pagó de contado', '+573109876543', ''],
            ],
            ['ID' => 'deal_id', 'Pipeline' => 'pipeline', 'Stage' => 'stage', 'Deal Name' => 'title', 'Type' => 'note', 'Source' => 'source', 'Amount' => 'value', 'Currency' => 'currency', 'Company' => 'ignore', 'Contact' => 'contact_name', 'Responsible person' => 'owner', 'Created on' => 'created',
                'Modified on' => 'updated', 'Start date' => 'note', 'End date' => 'closed', 'Closed' => 'ignore', 'Comment' => 'notes', 'Contact: Work Phone' => 'phone', 'Contact: Work E-mail' => 'email'],
        ],
        'clientify' => [
            ['Nombre', 'Contacto', 'Empresa', 'Importe', 'Etapa', 'Proceso de venta', 'Propietario', 'Fecha de creación', 'Fecha de cierre', 'Estado', 'Probabilidad'],
            [
                ['Plan anual', 'Ana Ruiz', 'Casa Ruiz', '1.200.000,00', 'Demo', 'Ventas', 'paola@negocio.co', '02/11/2026', '', 'Abierta', '40'],
                ['Plan mensual', 'Luis Díaz', '', '120.000,00', 'Demo', 'Ventas', 'paola@negocio.co', '15/08/2026', '20/09/2026', 'Ganada', '100'],
            ],
            ['Nombre' => 'title', 'Contacto' => 'contact_name', 'Empresa' => 'company', 'Importe' => 'value', 'Etapa' => 'stage', 'Proceso de venta' => 'pipeline', 'Propietario' => 'owner', 'Fecha de creación' => 'created', 'Fecha de cierre' => 'closed', 'Estado' => 'status', 'Probabilidad' => 'ignore'],
        ],
        'excel' => [
            ['Nombre', 'Celular', 'Correo', 'Producto', 'Valor', 'Estado', 'Fecha', 'Asesor', 'Ciudad', 'Observaciones', 'Próximo contacto', 'Motivo de pérdida'],
            [
                ['Ana Ruiz', '300 123 4567', 'ana@ejemplo.co', 'Portón', '$ 3.200.000', 'Cotizado', '2/11/2026', 'Paola', 'Manizales', 'Quiere color gris', '30/12/2026', ''],
                ['Luis Díaz', '3109876543 / 6068801234', '', 'Reja', '$ 1.500.000', 'Vendido', '15/10/2026', 'Carlos', 'Pereira', '', '', ''],
                ['Marta León', '3201112233', '', 'Reja', '$ 900.000', 'Perdido', '1/9/2026', 'Carlos', 'Pereira', '', '', 'Muy caro'],
            ],
            ['Nombre' => 'contact_name', 'Celular' => 'phone', 'Correo' => 'email', 'Producto' => 'service', 'Valor' => 'value', 'Estado' => 'stage', 'Fecha' => 'created', 'Asesor' => 'owner', 'Ciudad' => 'city', 'Observaciones' => 'notes', 'Próximo contacto' => 'next_step_at', 'Motivo de pérdida' => 'lost_reason'],
        ],
        default => throw new InvalidArgumentException($from),
    };
}
