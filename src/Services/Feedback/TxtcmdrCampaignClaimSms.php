<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Services\Feedback;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class TxtcmdrCampaignClaimSms
{
    public function __construct(private Factory $http) {}

    public function send(string $deliveryId, string $mobile, string $message, string $sender): string
    {
        $settings = config('x-change.payment_feedback.campaign_claim_txtcmdr');
        if (blank($settings['base_url'] ?? null) || blank($settings['client_id'] ?? null) || blank($settings['client_secret'] ?? null)) {
            throw new RuntimeException('The txtcmdr campaign SMS client is not configured.');
        }

        $client = $this->http->baseUrl($settings['base_url'])->acceptJson()->connectTimeout(3)->timeout(8);
        $token = $client->asForm()->post('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'scope' => 'sms:send',
        ])->throw()->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('txtcmdr did not return an access token.');
        }

        $response = $client->asJson()->withToken($token)
            ->withHeader('Idempotency-Key', 'campaign-claim:'.$deliveryId)
            ->post('/api/partner/v1/messages', [
                'sender_id' => $sender,
                'message' => $message,
                'recipients' => [$mobile],
                'external_ref' => $deliveryId,
            ])->throw();
        $reference = $response->json('reference');

        if ($response->status() !== 202 || ! Str::isUuid($reference)
            || in_array($response->json('status'), ['rejected', 'failed', 'cancelled'], true)) {
            throw new RuntimeException('txtcmdr did not accept the campaign claim SMS.');
        }

        return $reference;
    }
}
