<?php

declare(strict_types=1);

namespace App\Domain\Payroll;

use RuntimeException;

final class PayrollAccessDenied extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Für diesen Schritt fehlt die Berechtigung. Wenden Sie sich an die zuständige Lohnstelle.');
    }
}
