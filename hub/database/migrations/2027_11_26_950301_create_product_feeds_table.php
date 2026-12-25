<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.95.0: los productos de una web que no es WooCommerce salen del archivo que la tienda ya le manda a Google
 * (docs/diseno/en-cualquier-web.md §4 y §7). Cada web tiene un archivo en uso y, mientras alguien conecta otro, un borrador con su muestra.
 *
 * De cuándo es el dato queda aquí (`data_at`) y no en cada producto: es la misma hora para todos los de una web, y si el archivo no cambió no hay
 * que volver a escribir 50.000 filas para decirlo. `products.product_feed_id` dice de cuál archivo salió cada uno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_feeds', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('site_id', 26);
            $table->char('user_id', 26)->nullable();              // quién lo conectó
            $table->string('status', 12)->default('draft');       // draft | active | removed
            $table->string('source', 8)->default('url');          // url | file (subido: no se actualiza solo)
            $table->text('url')->nullable();                      // cifrado: a veces trae una clave
            $table->string('filename', 255)->nullable();
            $table->string('format', 16)->nullable();             // google_xml | google_text | shopify
            $table->json('answers')->nullable();                  // la moneda y el signo de los centavos que dijo el dueño
            $table->longText('look')->nullable();                 // la muestra: cuántos son, seis de ellos y lo que no se entendió
            $table->string('task', 12)->nullable();               // reading | saving | refreshing: hay un trabajo en la cola
            $table->timestamp('task_at')->nullable();
            $table->unsignedSmallInteger('next_page')->nullable(); // por cuál página va, si viene en muchas (Shopify)
            $table->string('etag', 255)->nullable();              // para preguntarle al servidor si cambió
            $table->string('last_modified', 64)->nullable();
            $table->char('file_hash', 64)->nullable();            // la huella de lo que está en uso
            $table->unsignedInteger('products')->default(0);
            $table->timestamp('data_at')->nullable();             // la última vez que la tienda confirmó estos datos
            $table->timestamp('changed_at')->nullable();          // la última vez que cambió algo
            $table->timestamp('next_at')->nullable();
            $table->timestamp('offer_at')->nullable();            // cuándo empieza o termina la próxima oferta
            $table->unsignedSmallInteger('failures')->default(0); // seguidas
            $table->json('problem')->nullable();                  // por qué no se pudo la última vez
            $table->json('question')->nullable();                 // lo que espera una respuesta: vienen muchos menos, los precios cambiaron de golpe…
            $table->timestamp('alerted_at')->nullable();          // ya se le avisó al equipo de este problema
            $table->json('history')->nullable();                  // las últimas diez actualizaciones
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'status']);
            $table->index(['status', 'next_at']);
            $table->index('workspace_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->char('product_feed_id', 26)->nullable()->after('page_key'); // null: lo mandó el plugin
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('product_feed_id');
        });
        Schema::dropIfExists('product_feeds');
    }
};
