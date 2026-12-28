<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Treasury;

use DomainException;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

final readonly class TreasuryBaselineManifest
{
    /** @param array<string, mixed> $data */
    private function __construct(public array $data) {}

    public static function fromFile(string $path): self
    {
        if (str_contains($path, '://') || ! is_file($path) || ! is_readable($path)) {
            throw new DomainException('Provide a readable local YAML file with --manifest.');
        }

        try {
            return self::from(Yaml::parseFile($path));
        } catch (ParseException) {
            throw new DomainException('The baseline manifest is not valid YAML.');
        }
    }

    public static function from(mixed $data): self
    {
        $validator = Validator::make(['manifest' => $data], [
            'manifest' => 'required|array:schema,scope,historical_checkpoint,authority_note,spending_rule',
            'manifest.schema' => 'required|in:x-change.treasury-baseline-manifest.v1',
            'manifest.scope' => 'required|array:connection,account,resource,currency',
            'manifest.scope.connection' => 'required|string|max:191',
            'manifest.scope.account' => ['required', 'string', 'regex:/^[0-9]{3}-?[0-9]{3}-?[0-9]{5}-?[0-9]$/'],
            'manifest.scope.resource' => 'required|string|max:191',
            'manifest.scope.currency' => 'required|string|regex:/^[A-Z]{3}$/',
            'manifest.historical_checkpoint' => 'required|array:cutoff,bank_available_minor,treasury_minor,open_shortfall_minor,recovery_exceptions',
            'manifest.historical_checkpoint.cutoff' => 'required|string|date_format:Y-m-d\TH:i:sP',
            'manifest.historical_checkpoint.bank_available_minor' => 'required|integer:strict|min:0',
            'manifest.historical_checkpoint.treasury_minor' => 'required|integer:strict|min:0',
            'manifest.historical_checkpoint.open_shortfall_minor' => 'required|integer:strict|min:0',
            'manifest.historical_checkpoint.recovery_exceptions' => 'present|array|list',
            'manifest.historical_checkpoint.recovery_exceptions.*' => 'required|array:reference,request_id,sale_id,voucher_id,last_known_status,recovery_paused,amount_minor,opening_cash_minor,separate_principal_transaction',
            'manifest.historical_checkpoint.recovery_exceptions.*.reference' => 'required|string|max:191|distinct:strict',
            'manifest.historical_checkpoint.recovery_exceptions.*.request_id' => 'required|integer:strict|min:1|distinct:strict',
            'manifest.historical_checkpoint.recovery_exceptions.*.sale_id' => 'sometimes|required|integer:strict|min:1',
            'manifest.historical_checkpoint.recovery_exceptions.*.voucher_id' => 'sometimes|required|integer:strict|min:1',
            'manifest.historical_checkpoint.recovery_exceptions.*.last_known_status' => 'required|string|max:50',
            'manifest.historical_checkpoint.recovery_exceptions.*.recovery_paused' => 'required|boolean:strict',
            'manifest.historical_checkpoint.recovery_exceptions.*.amount_minor' => 'required|integer:strict|min:1',
            'manifest.historical_checkpoint.recovery_exceptions.*.opening_cash_minor' => 'required|integer:strict|in:0',
            'manifest.historical_checkpoint.recovery_exceptions.*.separate_principal_transaction' => 'sometimes|required|string|max:191',
            'manifest.authority_note' => 'required|string|max:1000',
            'manifest.spending_rule' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            throw new DomainException('Invalid baseline manifest fields: '.implode(', ', array_keys($validator->errors()->toArray())).'.');
        }

        $historical = $data['historical_checkpoint'];
        if (max(0, $historical['treasury_minor'] - $historical['bank_available_minor']) !== $historical['open_shortfall_minor']) {
            throw new DomainException('The historical shortfall does not match the manifest checkpoint amounts.');
        }

        foreach ($historical['recovery_exceptions'] as $exception) {
            if ($exception['recovery_paused'] !== true) {
                throw new DomainException('A baseline recovery exception must remain paused.');
            }
        }

        return new self($data);
    }
}
