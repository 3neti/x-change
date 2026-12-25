<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Data\Keepsake;

use Illuminate\Database\Eloquent\Model;
use LBHurtado\XChange\Models\VoucherClaim;
use RuntimeException;

final readonly class InstanceKeepsakeContext
{
    /** @var array<int,array{voucher:string,reference:string}> */
    private array $claims;

    /**
     * @param  list<array{reference:string,model:Model}>  $users
     * @param  list<array{reference:string,model:Model}>  $vouchers
     * @param  list<string>  $includes
     */
    public function __construct(
        public array $users,
        public array $vouchers,
        public array $includes,
        public string $currency,
        public bool $includePersonalData,
        public bool $includeLocationData,
        public bool $allowIncomplete,
        public bool $materializeArtifacts,
        public string $observedAt,
        public bool $includeRedeemerContacts = false,
    ) {
        $this->claims = $this->includes('redemptions') ? $this->loadReferences() : [];
    }

    /** @return array<int,array{voucher:string,reference:string}> */
    public function claimReferences(): array
    {
        return $this->claims;
    }

    private function loadReferences(): array
    {
        $codes = [];
        foreach ($this->vouchers as $voucher) {
            $codes[$voucher['model']->getKey()] = $voucher['reference'];
        }
        $references = [];
        foreach (VoucherClaim::query()->whereIn('voucher_id', array_keys($codes))->orderBy('id')->select(['id', 'voucher_id'])->cursor() as $claim) {
            $references[$claim->id] = ['voucher' => $codes[$claim->voucher_id], 'reference' => sprintf('claim-%06d', count($references) + 1)];
        }

        return $references;
    }

    public function includes(string $key): bool
    {
        return in_array($key, $this->includes, true);
    }

    public function userReference(Model $model): string
    {
        foreach ($this->users as $user) {
            if ($this->sameModel($user['model'], $model)) {
                return $user['reference'];
            }
        }

        throw new RuntimeException('The keepsake user reference could not be resolved.');
    }

    public function voucherReference(Model $model): string
    {
        foreach ($this->vouchers as $voucher) {
            if ($this->sameModel($voucher['model'], $model)) {
                return $voucher['reference'];
            }
        }

        throw new RuntimeException('The keepsake Pay Code reference could not be resolved.');
    }

    public function voucherReferenceByKey(string $modelType, string|int $modelKey): ?string
    {
        foreach ($this->vouchers as $voucher) {
            if ($voucher['model']->getMorphClass() === $modelType
                && (string) $voucher['model']->getKey() === (string) $modelKey) {
                return $voucher['reference'];
            }
        }

        return null;
    }

    private function sameModel(Model $left, Model $right): bool
    {
        return $left->getMorphClass() === $right->getMorphClass()
            && (string) $left->getKey() === (string) $right->getKey();
    }
}
