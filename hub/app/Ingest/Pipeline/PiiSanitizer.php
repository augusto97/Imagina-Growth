<?php

declare(strict_types=1);

namespace App\Ingest\Pipeline;

/**
 * Quita los datos personales directos antes de escribir en ClickHouse
 * (CLAUDE.md §3.9: PII solo cifrada en MariaDB). Conserva ciudad,
 * departamento y país para la analítica geográfica.
 */
final class PiiSanitizer
{
    private const DROP = [
        'email', 'phone', 'first_name', 'last_name', 'company', 'address_1', 'address_2',
        'postcode', 'message', 'ip', 'user_agent', 'password', 'card_number', 'name_on_card',
        'pay_instructions',
        'answers', // las respuestas de un formulario (v17): solo cifradas en form_submissions
    ];

    private const REVIEWS = ['review.submitted', 'review.updated'];

    /** De los campos de un formulario, los que no dicen quién es. */
    private const FORM_FIELDS = ['city', 'service', 'budget'];

    /** El texto de una reseña y quién la firmó (v19): solo en `reviews`. */
    private const REVIEW_TEXT = ['body', 'author_name'];

    /**
     * ¿Ese dato queda guardado con el evento? (0.89.0) Lo que no queda no se puede volver a comprobar: la revisión de las
     * automatizaciones (`Flows\Health\FlowSilence`) no puede decir que nadie cumple una condición sobre él.
     *
     * @param  string  $path  ruta con puntos dentro de `properties`
     */
    public function keeps(string $event, string $path): bool
    {
        $parts = explode('.', $path);

        return array_intersect($parts, self::DROP) === []
            && ! ($event === 'form.submitted' && $parts[0] === 'fields' && isset($parts[1]) && ! in_array($parts[1], self::FORM_FIELDS, true))
            && ! (in_array($event, self::REVIEWS, true) && in_array($parts[0], self::REVIEW_TEXT, true));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    public function clean(string $event, array $properties): array
    {
        $clean = $this->walk($properties);
        if ($event === 'form.submitted' && isset($clean['fields']) && is_array($clean['fields'])) {
            // Campos libres de formularios: solo se conservan los mapeados no personales.
            $clean['fields'] = array_intersect_key($clean['fields'], array_flip(self::FORM_FIELDS));
        }

        if (in_array($event, self::REVIEWS, true)) {
            $clean = array_diff_key($clean, array_flip(self::REVIEW_TEXT));
        }

        if ($event === 'catalog.product_upserted') {
            // v22: textos largos que la analítica no usa; viven en `products` para el agente con IA.
            unset($clean['short_description'], $clean['description'], $clean['attributes'], $clean['tags']);
        }

        return $clean;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function walk(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array($key, self::DROP, true)) {
                unset($data[$key]);

                continue;
            }
            if (is_array($value)) {
                $data[$key] = $this->walk($value);
            }
        }

        return $data;
    }
}
