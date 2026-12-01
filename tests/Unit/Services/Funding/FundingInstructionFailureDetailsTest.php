<?php

declare(strict_types=1);

use LBHurtado\PaymentGateway\Exceptions\NetbankFundingRequestFailed;
use LBHurtado\XChange\Services\Funding\FundingInstructionFailureDetails;

it('normalizes provider authentication and invalid-response failures', function () {
    $authentication = FundingInstructionFailureDetails::from(
        NetbankFundingRequestFailed::forOperation('oauth-token', 401),
    );
    $invalid = FundingInstructionFailureDetails::from(
        NetbankFundingRequestFailed::invalidResponse('generate-qrph'),
    );

    expect($authentication->safeDiagnostics())
        ->toMatchArray([
            'operation' => 'oauth-token',
            'http_status' => 401,
            'classification' => 'authentication_failed',
            'retryable' => true,
        ])
        ->and($invalid->safeDiagnostics()['classification'])->toBe('invalid_response');
});
