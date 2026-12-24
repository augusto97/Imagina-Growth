<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Models;

use App\Domain\SalesQuotes\Totals\QuoteLine;
use App\Support\Ids\HasPrefixedUlid;
use App\Support\Tenancy\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Model;

/**
 * Un renglón de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.1), con su copia del nombre y del precio.
 *
 * @property string $id se conserva al editar: con él se dice qué cambió entre una versión y otra
 * @property string $workspace_id
 * @property string $quote_id
 * @property int $position
 * @property string $name
 * @property string|null $detail
 * @property string|null $unit
 * @property string $quantity
 * @property string|null $price null: todavía no tiene precio; 0: sin costo
 * @property string $discount_type percent | amount
 * @property string|null $discount
 * @property string|null $tax_rate null: el de la cotización; 0: no lleva
 * @property bool $optional
 * @property bool $chosen
 * @property string $source catalog | service | hand | ai
 * @property string|null $product_id
 * @property string|null $booking_service_id
 * @property string|null $source_price cuánto valía en el catálogo o en la agenda cuando se le puso el precio
 */
class SalesQuoteItem extends Model
{
    use BelongsToWorkspace, HasPrefixedUlid;

    public const ID_PREFIX = 'sqi';

    /** De dónde salió: del catálogo, de la agenda, escrito a mano o propuesto por la IA sin estar en ninguno de los dos. */
    public const SOURCES = ['catalog', 'service', 'hand', 'ai'];

    protected $attributes = ['quantity' => '1.000', 'discount_type' => 'percent', 'optional' => false, 'chosen' => false, 'source' => 'hand'];

    protected $fillable = ['workspace_id', 'quote_id', 'position', 'name', 'detail', 'unit', 'quantity', 'price', 'discount_type', 'discount', 'tax_rate', 'optional', 'chosen',
        'source', 'product_id', 'booking_service_id', 'source_price'];

    protected function casts(): array
    {
        return ['position' => 'integer', 'quantity' => 'decimal:3', 'price' => 'decimal:2', 'discount' => 'decimal:2', 'tax_rate' => 'decimal:2', 'optional' => 'boolean',
            'chosen' => 'boolean', 'source_price' => 'decimal:2'];
    }

    /** El renglón como lo suma `QuoteTotals`. */
    public function line(): QuoteLine
    {
        return new QuoteLine($this->quantity, $this->price, $this->discount_type, $this->discount, $this->tax_rate, $this->optional, $this->chosen);
    }
}
