<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Actions\MachineSale;

use Illuminate\Support\Facades\DB;
use LogicException;
use LBHurtado\XChange\Enums\MachineSaleStatus;
use LBHurtado\XChange\Models\MachineSale;

final class RecordMachineSaleDispensingResult
{
    /** @param array<string, mixed> $payload */
    public function handle(MachineSale $sale, bool $successful, array $payload = []): MachineSale
    {
        return DB::transaction(function () use ($sale, $successful, $payload): MachineSale {
            $locked = MachineSale::query()->lockForUpdate()->findOrFail($sale->getKey());
            $target = $successful ? MachineSaleStatus::Dispensed : MachineSaleStatus::DispenseFailed;

            if (in_array($locked->status, [MachineSaleStatus::Dispensed, MachineSaleStatus::DispenseFailed], true)) {
                if ($locked->status !== $target) {
                    throw new LogicException('The machine sale already has a conflicting dispensing result.');
                }

                return $locked;
            }

            if ($locked->status !== MachineSaleStatus::AuthorizationDelivered) {
                throw new LogicException('A machine sale can record dispensing only after authorization delivery.');
            }

            $locked->forceFill([
                'status' => $target,
                'metadata' => [...($locked->metadata ?? []), 'dispensing' => $payload],
            ])->save();

            return $locked->refresh();
        }, 3);
    }
}
