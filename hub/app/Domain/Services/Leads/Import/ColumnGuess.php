<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

/**
 * Qué es cada columna de un archivo de otro programa (0.92.0): por su título en español, inglés o portugués y, antes de creerle, por lo
 * que trae escrito. «Estado» puede ser la etapa, si se ganó o el departamento; «Nombre» suele ser la persona, salvo que ya haya una
 * columna del contacto: entonces es el nombre del negocio.
 *
 * Lo que no se reconoce y trae algo va a la nota de la venta, para que nada se pierda sin decirlo; lo que solo le sirve a ese programa
 * (sus identificadores, sus conteos, sus probabilidades) no se trae. Todo se puede cambiar en la pantalla.
 */
final class ColumnGuess
{
    /** Columnas sin reconocer que se dejan en la nota: con más, la nota no se lee. */
    private const NOTES = 25;

    private const DEAL = '(?:deal|lead|leads|negocio|negociacion|trato|oportunidad|opportunity|venta|sale|registro|record)';

    private const PERSON = '(?:contacts?|contactos?|persona?|people|clientes?|customer|client|pessoa|contato|prospecto|interesad[oa]|comprador|paciente|alumno|estudiante|titular)';

    private const COMPANY = '(?:compan(?:y|ies|ia|ias)|empresas?|organi[sz]ations?|organizacion|organizacao|cuenta|account|razon social|negocio del cliente)';

    /**
     * Campo, cuánto pesa, cómo se llama y qué debe traer. Se lee sobre el título sin tildes ni signos («Deal - Contact person» es
     * «deal contact person»).
     */
    private const RULES = [
        ['contact_id', 95, '/^(associated )?'.self::PERSON.' ids?$|^ids? (de |del |de los |do )?'.self::PERSON.'( asociad[oa]s?| associad[oa]s?)?$/', null],
        ['deal_id', 95, '/^(id|record id|id de registro)$|^'.self::DEAL.' (id|no|nro|numero|codigo)$|^(id|identificador|codigo|numero|nro) (de |del |de la |do |da )?'.self::DEAL.'$/', null],
        ['lost_reason', 95, '/(motiv|razon|causa|reason|por que).*(perd|lost|loss|descart|rechaz|cancel|no compr|cierre perdido)|(perd|lost|loss).*(motiv|razon|causa|reason)/', 'text'],
        ['currency', 93, '/(?<!company )currency|\b(?:moneda|moeda)\b(?! (?:de|da) (?:la |a )?(?:empresa|cuenta|conta))|divisa/', 'text'],
        ['value', 92, '/^('.self::DEAL.' )?(amount|value|valor|importe|monto|sale|venta|revenue|ingresos?|facturacion)( total| estimado| cotizado| [a-z]{3})?$|^(amount|value|valor|importe|monto|precio|price|preco) (of |de |del |de la |do |da |total )(the )?'.self::DEAL.'$/', 'amount'],
        ['value', 70, '/^(total|precio|price|preco|presupuesto|budget|orcamento|cotizacion|cotizado)( (en |in |em )?([a-z]{3}|bs|dolares|dollars|pesos|bolivares|soles|euros|reais))?$|^(valor|monto|importe) .*$/', 'amount'],
        ['won_at', 96, '/^('.self::DEAL.' )?(won (time|date|at|on)|fecha (de |en que se )?(ganad[oa]|gano|ganancia|venta|compra)|(ganad[oa]|gano) (el|en)|data (de|do) (ganho|venda)|(hora|tiempo) (de )?ganad[oa]|date won)$/', 'date'],
        ['lost_at', 96, '/^('.self::DEAL.' )?(lost (time|date|at|on)|fecha (de |en que se )?(perdid[oa]|perdida|perdio)|(perdid[oa]|perdio) (el|en)|data (de|da) perda|(hora|tiempo) (de )?perdid[oa]|date lost)$/', 'date'],
        ['next_step_at', 94, '/\b(next|proxim[oa]|siguiente|closest)\b.*(activit|actividad|atividade|tarea|task|contact|seguimiento|llamad|paso|step|reunion|visita|fecha|date|follow)|(tarea|actividad) mas proxima|seguimiento|follow ?up|volver a (llamar|contactar|escribir)|recordatorio|reminder/', 'date'],
        ['next_step', 88, '/\b(next|proxim[oa]|siguiente|closest)\b.*(activit|actividad|atividade|tarea|task|seguimiento|paso|step|accion|action)|(tarea|actividad) mas proxima|que sigue/', 'text'],
        ['created', 95, '/^('.self::DEAL.' ){0,2}(created|creado|creada|criado|criada|opened)( at| on| date| time| el| em| en)?$|^('.self::DEAL.' )?(create|creation|add|added) (date|time|on)$|^(fecha|hora|dia|data|date)( y hora)? (de |del |de la |da |of )?(creacion|creado|creada|created|added|opened|registro|ingreso|entrada|alta|criacao|creation|inicio)( .{0,20})?$/', 'date'],
        ['created', 60, '/^(fecha|date|data|dia|timestamp|marca temporal|fecha y hora|primer contacto|fecha (de |del )?(contacto|primer contacto|solicitud))$/', 'date'],
        ['updated', 90, '/^('.self::DEAL.' )?(last )?(modified|updated|update|modification)( at| on| date| time)?$|^('.self::DEAL.' )?(ultima|fecha de|fecha de ultima|fecha de la ultima|hora de|hora de la ultima)( la)? (modificacion|actualizacion|edicion)|^(modificad[oa]|actualizad[oa])( el| en)?$|^date (last )?(modified|updated)$|atualizad[oa]/', 'date'],
        ['updated', 70, '/^('.self::DEAL.' )?last activity( date| time)?$|ultima (actividad|interaccion|atividade)|last contact(ed)?( date)?$|ultimo contacto/', 'date'],
        ['closed', 92, '/^('.self::DEAL.' ){0,2}(close|closed|closing|end)( date| time| at| on)?$|^fecha (de |del |real de )?(cierre|cerrado|finalizacion)( .{0,20})?$|^date closed$|^('.self::DEAL.' ){0,2}(cerrad[oa]|fechad[oa]|cierre)( el| en| em)?$|^data (de |do )?(fechamento|encerramento)$/', 'date'],
        ['pipeline', 95, '/^('.self::DEAL.' )?(pipeline|embudo|funil|funnel|proceso( de ventas?)?|tunel)( de ventas?| de vendas| name| nombre| '.self::DEAL.')?$|^(nombre|name|nome) (del |de |do )?(embudo|pipeline|funil|proceso)$/', 'few'],
        ['stage', 95, '/^('.self::DEAL.' |pipeline |sales )?(stage|etapa|fase|phase)( name| nombre)?$|^(etapa|fase|estatus|stage) (de |del |de la |do |da |of )(the )?('.self::DEAL.'|embudo|pipeline|cliente|proceso)( .{0,20})?$/', 'few'],
        ['status', 86, '/^('.self::DEAL.' )?(status|estado|estatus|situacion|situacao|resultado)$|^(status|estado|estatus|situacion|situacao) (de |del |de la |do |da )'.self::DEAL.'$/', 'few'],
        ['owner', 93, '/^('.self::DEAL.' )?(owner|propietari[oa]|proprietari[oa]|responsable|responsavel|responsible|asesor[a]?|vendedor[a]?|agente|encargad[oa]|ejecutiv[oa]|comercial|gestor[a]?|dueno)( name| nombre| user| person| comercial| de ventas| asignad[oa])?$|^(propietari[oa]|proprietari[oa]|responsable|responsavel|asesor|vendedor|dueno|usuario responsable|persona responsable|asignad[oa]|assigned|assignee|atendid[oa]|usuario asignado|sales ?rep|representante)( (a|to|por|by|user|de |del |de la |do |da )?(el |la )?('.self::DEAL.')?)?$|^(responsible|assigned) (user|person|to)$/', 'text'],
        ['title', 95, '/^'.self::DEAL.' (name|title|titulo|nombre|nome|asunto)$|^(name|title|titulo|nombre|nome|asunto) (de |del |de la |do |da |of )(el |la |the )?'.self::DEAL.'$/', 'text'],
        ['title', 80, '/^(titulo|title|asunto|subject|concepto)$/', 'text'],
        ['title', 60, '/^(negocio|trato|oportunidad|deal|opportunity|negociacion|oportunidad de venta|proyecto|project|projeto)$/', 'text'],
        ['last_name', 92, '/^('.self::PERSON.' )?(last name|surname|family name|sobrenome|apellidos?)( '.self::PERSON.')?$|^apellidos? (de |del )?'.self::PERSON.'$|^(primer|segundo) apellido$/', 'name'],
        ['first_name', 91, '/^('.self::PERSON.' )?(first name|given name|primer nombre|nombre de pila|primeiro nome|nombres)( '.self::PERSON.')?$/', 'name'],
        ['contact_name', 93, '/^('.self::DEAL.' )?'.self::PERSON.'( (full )?name| nombre( completo)?| nome( completo)?| person| principal| asociad[oa]| associad[oa])?$|^('.self::DEAL.' )?(associated|primary|main) contacts?$|^(full name|nombre completo|nome completo|nombres? y apellidos?|nome e sobrenome)( '.self::PERSON.')?$|^(nombre|name|nome)( completo)? (de |del |de la |do |da )?'.self::PERSON.'$|persona de contacto|contact person|pessoa de contato/', 'name'],
        ['contact_name', 60, '/^(nombre|name|nome)$/', 'name'],
        ['email', 90, '/\be ?mail\b|\bemails\b|\bcorreos?\b|^mail$/', 'email'],
        ['phone', 90, '/phone|telefono|telefone|celular|\bmovil\b|mobile|whatsapp|\bwsp\b|\bfono\b|^(tel|cel)\b|numero de (contacto|celular|telefono|whatsapp)|contact number/', 'phone'],
        ['company', 88, '/^('.self::DEAL.' |'.self::PERSON.' |associated |primary )?'.self::COMPANY.'( name| nombre| asociada| principal)?$|^(nombre|name|nome) (de |del |de la |da |do )?'.self::COMPANY.'$|^(marca|razon social)$/', 'text'],
        ['city', 88, '/^(.{0,20} )?(city|ciudad|municipio|cidade|localidad|poblacion)( '.self::PERSON.')?$|^(ciudad|city|cidade) (de |del |do ).{0,20}$/', 'text'],
        ['country', 88, '/^(.{0,20} )?(country|pais)( '.self::PERSON.')?$/', 'text'],
        ['tags', 85, '/\btags?\b|etiquetas?|\blabels?\b|marcadores/', 'text'],
        ['service', 82, '/^('.self::DEAL.' )?(products?|productos?|servicios?|services?|produtos?|servicos?|tratamiento|curso|programa|linea de (negocio|producto|servicio)|interes|interesad[oa] en|que (le |les )?(interesa|quiere|busca|necesita|pide|pidio)|necesidad(es)?|necesita|busca|solicitud|requerimiento|plan)( de interes| name| nombre| solicitado| cotizado)?$/', 'text'],
        ['source', 80, '/^('.self::DEAL.' )?(source|fuente|origen|origem|procedencia|canal|medio|campana)( name| nombre)?$|^(source|fuente|origen|origem|canal|medio) (de |del |de la |do |da )?('.self::DEAL.'|'.self::PERSON.'|llegada|contacto|captacion)( .{0,20})?$|^como (nos |se )?(conocio|conociste|llego|entero).*$|^lead source$/', 'text'],
        ['notes', 75, '/^('.self::DEAL.' |'.self::PERSON.' )?(notas?|notes?|comentarios?|comments?|observacion(es)?|observacao|observacoes|descripcion|description|descricao|detalles?|mensaje|message|anotaciones|resumen|historial)( .{0,20})?$/', null],
    ];

    /** Lo que solo le sirve al otro programa: conteos, identificadores, probabilidades, enlaces y marcas de sus procesos. */
    private const TECHNICAL = '/\bids?\b|probab|ponderad|weighted|forecast|pronostic|expected revenue|ingresos? esperad|receita esperada|(created|modified|updated|added|closed) by|(cread|modificad|actualizad|agregad|criad)[oa] por|number of|numero de (veces|actividades|contactos|correos|e ?mails?|notas|sesiones|paginas|formularios|asociad|negocios)|\bcount\b|\btimes\b|veces|(time|days?) (in|spent|since|to|between)|(tiempo|dias) (en|desde|para|hasta|entre)|cumulative|acumulad|latest|date (entered|exited)|fecha de (entrada|salida) (en|de|a)|\bobjet[oe]?|\bobject\b|^hs\b|hubspot|\burl\b|\blink\b|enlace|token|gclid|fbclid|\butm\b|\bip\b|exchange rate|tasa de cambio|tipo de cambio|in company currency|en la moneda de|\b(acv|arr|mrr|tcv)\b|followers|seguidores|participants?|visible (to|para)|archiv|\bis\b|^es \b|stage change|cambio de etapa|stage moved|deleted|eliminad|merged|combinad|source detail|detalle de|drill ?down|original source|fuente original|opt ?(in|out)|consent|activities|actividades|e ?mail (messages|domain)|dominio|\bdone\b|\bundone\b|legal basis|locked|^(closed|cerrad[oa]|fechad[oa])$|\bscore\b|puntuacion/';

    /**
     * @param  list<string>  $headers
     * @param  list<ColumnFacts>  $facts
     * @param  string  $kind  `deals` o `people`
     * @return list<string> qué es cada columna
     */
    public static function for(array $headers, array $facts, string $kind): array
    {
        $keys = array_map(fn (string $header) => Words::key((string) preg_replace('/ \(\d+\)$/', '', $header)), $headers);
        $fullest = max([1, ...array_map(fn (ColumnFacts $f) => $f->filled, $facts)]);
        $offers = [];
        foreach ($keys as $i => $key) {
            foreach ($facts[$i]->filled === 0 ? [] : self::offers($key, $facts[$i], $kind) as $field => $weight) {
                $offers[] = [$weight + 4 * $facts[$i]->filled / $fullest, $i, $field];
            }
        }
        // Primero lo más seguro; con el mismo peso, la columna más llena y, si no, la que va antes.
        usort($offers, fn (array $a, array $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
        $columns = [];
        $taken = [];
        foreach ($offers as [, $i, $field]) {
            if (isset($columns[$i]) || (isset($taken[$field]) && ! in_array($field, Fields::MANY, true))) {
                continue;
            }
            $columns[$i] = $field;
            $taken[$field] = $i;
        }
        $columns = $kind === 'deals' ? self::names($columns, $keys, $facts) : $columns;
        $columns = self::reach($columns, $keys, $facts);
        // «Nombre» y «Apellidos» van juntos; un «Nombres» suelto es el nombre completo.
        if (isset($taken['last_name']) && ($name = array_search('contact_name', $columns, true)) !== false && preg_match('/^(nombre|name|nome)$/', $keys[$name]) === 1 && ! in_array('first_name', $columns, true)) {
            $columns[$name] = 'first_name';
        } elseif (! isset($taken['last_name']) && ($name = array_search('first_name', $columns, true)) !== false && ! in_array('contact_name', $columns, true)) {
            $columns[$name] = 'contact_name';
        }

        $notes = 0;
        $review = in_array(IssueFile::REASON, $headers, true) ? [IssueFile::ROW, IssueFile::ENTERED, IssueFile::REASON] : [];

        return array_map(function (int $i) use ($columns, $headers, $review, $keys, $facts, &$notes): string {
            if (in_array($headers[$i], $review, true)) {
                return Fields::IGNORE; // las que agregó el archivo «para revisar»
            }
            if (isset($columns[$i])) {
                return $columns[$i];
            }

            // «Cerrado el: sin cerrar» en todas las filas no dice nada.
            $silent = $facts[$i]->numbers === 0 && self::namesDate($keys[$i]);

            return $facts[$i]->filled > 0 && ! $silent && preg_match(self::TECHNICAL, $keys[$i]) !== 1 && ++$notes <= self::NOTES ? Fields::NOTE : Fields::IGNORE;
        }, array_keys($headers));
    }

    /**
     * ¿Esa hoja es de ventas? Cuanto más, más se parece.
     *
     * @param  list<string>  $columns
     */
    public static function dealScore(array $columns): int
    {
        return array_sum(array_map(fn (string $field) => match ($field) {
            'stage' => 3, 'pipeline', 'value', 'status', 'title' => 2, 'lost_reason', 'won_at', 'lost_at', 'closed', 'owner', 'deal_id' => 1, default => 0,
        }, array_unique($columns)));
    }

    /** @return array<string, int> lo que puede ser una columna, con su peso */
    private static function offers(string $key, ColumnFacts $facts, string $kind): array
    {
        // El correo, el teléfono o la ciudad de la empresa no son los de la persona: dos clientes de la misma empresa se confundirían.
        $company = preg_match('/^'.self::COMPANY.'\b|\b'.self::COMPANY.'$/', $key) === 1;
        // Los datos del asesor tampoco.
        $owner = preg_match('/\b(owner|propietari[oa]|responsable|asesor|vendedor|usuario|user)\b/', $key) === 1;
        $offers = [];
        foreach (self::RULES as [$field, $weight, $pattern, $content]) {
            if (! in_array($field, Fields::for($kind), true) || preg_match($pattern, $key) !== 1 || ! self::holds($facts, $content)) {
                continue;
            }
            if (($company && in_array($field, ['email', 'phone', 'city', 'country', 'tags', 'notes'], true)) || ($owner && in_array($field, ['email', 'phone', 'contact_name', 'contact_id'], true))) {
                continue;
            }
            $offers[$field] = max($offers[$field] ?? 0, $weight);
        }
        if ($kind === 'people') {
            if (preg_match('/^(id|record id|id de registro|codigo)$/', $key) === 1) {
                $offers['contact_id'] = 95;
            }

            return $offers;
        }
        // «Estado»: si solo dice abierta, ganada o perdida es el estado; si dice otra cosa, son las etapas; si son departamentos, nada.
        if (isset($offers['status']) && ! Outcomes::onlyStates($facts->values())) {
            unset($offers['status']);
            if ($facts->few() && ! self::places($facts->values())) {
                $offers['stage'] = max($offers['stage'] ?? 0, 70);
            }
        }

        return $offers;
    }

    /** ¿Su título dice que es una fecha? */
    private static function namesDate(string $key): bool
    {
        foreach (self::RULES as [, , $pattern, $content]) {
            if ($content === 'date' && preg_match($pattern, $key) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function holds(ColumnFacts $facts, ?string $content): bool
    {
        return match ($content) {
            null => true,
            'few' => $facts->few() && ! $facts->is('email') && ! $facts->is('phone') && ! $facts->is('date'),
            'text' => ! $facts->is('date', 0.8) && ! ($facts->is('email', 0.9) && $facts->is('phone', 0.9)),
            'name' => ! $facts->is('date') && $facts->is('words', 0.5),
            'phone' => $facts->is('phone', 0.4),
            'email' => $facts->is('email', 0.4),
            'date' => $facts->dated(),
            default => $facts->is($content),
        };
    }

    /**
     * ¿Son nombres de departamentos o estados del país?
     *
     * @param  list<string>  $values
     */
    private static function places(array $values): bool
    {
        $places = '/^(amazonas|antioquia|arauca|atlantico|bogota.*|bolivar|boyaca|caldas|caqueta|casanare|cauca|cesar|choco|cordoba|cundinamarca|guainia|guaviare|huila|la guajira|magdalena|meta|narino|norte de santander|putumayo|quindio|risaralda|san andres.*|santander|sucre|tolima|valle.*|vaupes|vichada|aguascalientes|baja california.*|campeche|chiapas|chihuahua|ciudad de mexico|cdmx|coahuila.*|colima|durango|guanajuato|guerrero|hidalgo|jalisco|mexico|estado de mexico|michoacan.*|morelos|nayarit|nuevo leon|oaxaca|puebla|queretaro|quintana roo|san luis potosi|sinaloa|sonora|tabasco|tamaulipas|tlaxcala|veracruz.*|yucatan|zacatecas|anzoategui|apure|aragua|barinas|carabobo|cojedes|delta amacuro|distrito capital|falcon|guarico|lara|merida|miranda|monagas|nueva esparta|portuguesa|tachira|trujillo|yaracuy|zulia)$/';

        return $values !== [] && count(array_filter($values, fn (string $value) => preg_match($places, Words::key($value)) === 1)) >= count($values) / 2;
    }

    /**
     * Sin un título que los nombre, el teléfono y el correo se reconocen por lo que traen («Contacto: 300 123 4567»): sin ellos no
     * entra nadie. Los del asesor y los de la empresa no son los de la persona, y una cédula o una factura no son un teléfono.
     *
     * @param  array<int, string>  $columns
     * @param  list<string>  $keys
     * @param  list<ColumnFacts>  $facts
     * @return array<int, string>
     */
    private static function reach(array $columns, array $keys, array $facts): array
    {
        $other = '/\b(owner|propietari[oa]|responsable|asesor[a]?|vendedor[a]?|usuario|user|cedula|documento|nit|dni|rfc|curp|rif|identificacion|factura|pedido|orden|guia|codigo|cuenta|referencia|empresa|company)\b|\bids?\b/';
        foreach (['phone', 'email'] as $field) {
            foreach (in_array($field, $columns, true) ? [] : $keys as $i => $key) {
                if (! isset($columns[$i]) && $facts[$i]->is($field, 0.8) && preg_match($other, $key) !== 1) {
                    $columns[$i] = $field;
                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * Un «Nombre» suelto junto a una columna del contacto es el nombre del negocio.
     *
     * @param  array<int, string>  $columns
     * @param  list<string>  $keys
     * @param  list<ColumnFacts>  $facts
     * @return array<int, string>
     */
    private static function names(array $columns, array $keys, array $facts): array
    {
        if (in_array('title', $columns, true)) {
            return $columns;
        }
        foreach ($keys as $i => $key) {
            if (! isset($columns[$i]) && $facts[$i]->filled > 0 && preg_match('/^(nombre|name|nome)$/', $key) === 1 && in_array('contact_name', $columns, true)) {
                $columns[$i] = 'title';
                break;
            }
        }

        return $columns;
    }
}
