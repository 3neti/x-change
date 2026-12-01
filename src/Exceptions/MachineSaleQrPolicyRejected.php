<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Exceptions;

use Exception;
use Illuminate\Contracts\Debug\ShouldntReport;

final class MachineSaleQrPolicyRejected extends Exception implements ShouldntReport
{
    /**
     * @param  array<string, mixed>  $evidence
     */
    public function __construct(
        public readonly string $saleReference,
        public readonly string $classification,
        public readonly array $evidence = [],
    ) {
        parent::__construct('The provider QR content is incompatible with the commissioned machine policy.');
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return [
            'machine_sale_reference' => $this->saleReference,
            'classification' => $this->classification,
        ];
    }
}
