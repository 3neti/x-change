<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Campaigns;

use Illuminate\Validation\ValidationException;
use LBHurtado\Voucher\Data\VoucherInstructionsData;
use LBHurtado\XChange\Exceptions\PayCodeIssuanceFailed;
use LBHurtado\XChange\Services\Commercial\PayCodeCommercialQuoteService;
use LBHurtado\XChange\Services\Execution\CollectionPaymentCompletionExecutionDriver;

final class CollectionShirtClaim
{
    public const array TARIFFS = [
        'inputs.fields.color' => 30,
        'inputs.fields.size' => 30,
        'inputs.fields.remarks' => 30,
    ];

    public static function choices(string $colors, string $sizes, ?string $defaultColor = null, ?string $defaultSize = null): array
    {
        $choices = [];
        foreach (['colors' => $colors, 'sizes' => $sizes] as $group => $value) {
            $options = array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn (string $item): bool => $item !== '')));
            if ($options === [] || count($options) > 20 || collect($options)->contains(fn (string $item): bool => mb_strlen($item) > 40)) {
                throw ValidationException::withMessages([
                    'shirt_'.$group => 'Enter up to 20 comma-separated choices, each 40 characters or fewer.',
                ]);
            }
            $choices[$group] = $options;
        }

        foreach (['color' => $defaultColor, 'size' => $defaultSize] as $field => $default) {
            if ($default === null) {
                continue;
            }

            $default = trim($default);
            $group = $field === 'size' ? 'sizes' : 'colors';
            if (! in_array($default, $choices[$group], true)) {
                throw ValidationException::withMessages([
                    'shirt_default_'.$field => 'Choose a default from the allowed '.$group.'.',
                ]);
            }
            $choices['default_'.$field] = $default;
        }

        return $choices;
    }

    public static function instructions(string $currency, ?string $mobile, array $collection): array
    {
        return [
            'cash' => ['amount' => 0, 'currency' => $currency, 'validation' => array_filter([
                'country' => 'PH',
                'mobile' => $mobile,
            ])],
            'inputs' => ['fields' => $mobile === null ? ['name', 'otp'] : ['name']],
            'feedback' => ['mobile' => null],
            'rider' => ['message' => null],
            'count' => 1,
            'prefix' => 'COLL',
            'mask' => '********',
            'voucher_type' => 'redeemable',
            'execution' => [
                'schema' => 'voucher.execution.v1',
                'driver' => CollectionPaymentCompletionExecutionDriver::Key,
                'metadata' => ['post_redemption' => ['mode' => 'execution_only']],
            ],
            'metadata' => ['flow_type' => 'disbursable', 'custom' => ['collection_payment' => $collection]],
        ];
    }

    public static function quote(array $instructions, PayCodeCommercialQuoteService $quotes): array
    {
        try {
            $quote = $quotes->estimate(VoucherInstructionsData::from($instructions));
        } catch (PayCodeIssuanceFailed|\DomainException $failure) {
            throw ValidationException::withMessages(['shirt_colors' => $failure->getMessage()]);
        }
        $lines = array_column($quote['charges'], 'price_minor', 'catalog_item_reference');

        foreach (self::TARIFFS as $key => $requiredPrice) {
            if ($quote['currency'] !== 'PHP' || ($lines[$key] ?? null) !== $requiredPrice) {
                throw ValidationException::withMessages([
                    'shirt_colors' => 'Shirt details require approved ₱0.30 tariffs for Color, Size, and Remarks.',
                ]);
            }
        }

        return $quote;
    }
}
