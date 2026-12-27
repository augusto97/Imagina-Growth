<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conectar una dirección que recibe correos (0.96.0, docs/diseno/correo-que-entra.md §2):
 *
 * - `provider`: dónde está el buzón que se reenvía (`Email\Mailbox\MailHost`). De eso dependen los pasos y las causas cuando algo falla.
 * - `confirmation`: el enlace y el código con los que Gmail pide confirmar el reenvío. Se borra al usarlo o a los 7 días.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_mailboxes', function (Blueprint $table) {
            $table->string('provider', 12)->nullable()->after('public_address');    // gmail | workspace | outlook | m365 | other
            $table->text('confirmation')->nullable()->after('bank_notices');        // cifrado: {url, code, from}
            $table->timestamp('confirmation_at')->nullable()->after('confirmation');
        });
    }

    public function down(): void
    {
        Schema::table('inbound_mailboxes', function (Blueprint $table) {
            $table->dropColumn(['provider', 'confirmation', 'confirmation_at']);
        });
    }
};
