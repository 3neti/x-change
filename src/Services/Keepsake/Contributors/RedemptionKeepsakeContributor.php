<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Keepsake\Contributors;

use LBHurtado\XChange\Contracts\Keepsake\InstanceKeepsakeContributor;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContext;
use LBHurtado\XChange\Data\Keepsake\InstanceKeepsakeContribution;
use LBHurtado\XChange\Exceptions\InstanceKeepsakeException;
use LBHurtado\XChange\Models\VoucherClaim;
use LBHurtado\XChange\Services\Keepsake\CanonicalKeepsakeJson;
use LBHurtado\XChange\Support\Auth\MobileNumber;

final readonly class RedemptionKeepsakeContributor implements InstanceKeepsakeContributor
{
    public function key(): string
    {
        return 'redemptions';
    }

    public function snapshotSchemaVersion(): int
    {
        return 1;
    }

    public function blueprintSchemaVersion(): ?int
    {
        return null;
    }

    public function __construct(private CanonicalKeepsakeJson $json) {}

    public function contribute(InstanceKeepsakeContext $context): InstanceKeepsakeContribution
    {
        $claimReferences = $context->claimReferences();
        $voucherReferences = [];
        foreach ($context->vouchers as $voucher) {
            $voucherReferences[$voucher['model']->getKey()] = $voucher['reference'];
        }
        $rows = $numbers = $contacts = [];
        $summary = ['claims' => count($claimReferences), 'with_contact' => 0, 'contacts_included' => $context->includeRedeemerContacts];
        foreach (VoucherClaim::query()->whereIn('id', array_keys($claimReferences))->lazyById() as $claim) {
            $row = $claimReferences[$claim->id];
            if ($row['voucher'] !== ($voucherReferences[$claim->voucher_id] ?? null)) {
                throw new InstanceKeepsakeException('plan_stale', 'Claim ownership changed.');
            }
            foreach (['status', 'claim_type', 'settlement_mode', 'claim_number', 'currency', 'requested_amount_minor', 'disbursed_amount_minor', 'remaining_balance_minor'] as $field) {
                $row[$field] = $claim->getAttribute($field);
            }
            $row['attempted_at'] = $claim->attempted_at?->toIso8601String();
            $row['completed_at'] = $claim->completed_at?->toIso8601String();
            $row['redeemer'] = null;
            $mobile = MobileNumber::normalize($claim->claimer_mobile);
            if ($mobile && preg_match('/^639[0-9]{9}$/D', $mobile) && preg_match('/^\\+?[0-9 ()-]+$/D', trim($claim->claimer_mobile))) {
                $summary['with_contact']++;
                if ($context->includeRedeemerContacts) {
                    if (! isset($numbers[$mobile])) {
                        $numbers[$mobile] = sprintf('redeemer-%06d', count($numbers) + 1);
                        $contacts[] = ['reference' => $numbers[$mobile], 'mobile' => $mobile];
                    }
                    $row['redeemer'] = $numbers[$mobile];
                }
            }
            $rows[] = $row;
            $key = 'status_'.$claim->status;
            $summary[$key] = ($summary[$key] ?? 0) + 1;
            if ($claim->status === 'succeeded' && $claim->disbursed_amount_minor !== null) {
                foreach (['succeeded_minor_'.$claim->currency, 'succeeded_minor_'.$claim->currency.'_'.$claim->settlement_mode] as $key) {
                    $summary[$key] = ($summary[$key] ?? 0) + (int) $claim->disbursed_amount_minor;
                }
            }
        }
        if (count($rows) !== count($claimReferences)) {
            throw new InstanceKeepsakeException('plan_stale', 'Claims changed during export.');
        }
        $files = ['snapshot/redemptions.json' => $this->json->encode(['schema' => 'x-change.instance-keepsake.redemptions.v1', 'records' => $rows])];
        if ($context->includeRedeemerContacts) {
            $summary['redeemers'] = count($contacts);
            $files['snapshot/redeemer-contacts.json'] = $this->json->encode(['schema' => 'x-change.instance-keepsake.redeemer-contacts.v1', 'records' => $contacts]);
        }

        return new InstanceKeepsakeContribution($this->key(), 1, null, snapshotFiles: $files, summary: $summary);
    }
}
