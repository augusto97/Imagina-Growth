<?php

declare(strict_types=1);

namespace App\Domain\Billing\Invoices;

use RuntimeException;

/** Otro lote del mismo mes está corriendo (`IssueMonthInvoices`). */
final class MonthInvoicesBusy extends RuntimeException {}
