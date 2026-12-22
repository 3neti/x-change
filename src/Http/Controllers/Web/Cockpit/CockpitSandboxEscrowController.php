<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Throwable;

final class CockpitSandboxEscrowController
{
    public static function available(Request $request): bool
    {
        $owner = config('x-change.reserve_transfer.sandbox_client.owner_id');

        return is_string($owner) && $owner !== ''
            && (string) $request->user()?->getAuthIdentifier() === $owner;
    }

    public function __invoke(Request $request, ?string $reference = null): JsonResponse
    {
        abort_unless(self::available($request), 404);
        $client = config('x-change.reserve_transfer.sandbox_client');
        $upstream = $client['endpoint'] ?? '';
        $checking = $reference !== null;
        abort_if($checking && $reference !== ($client['reference'] ?? null), 404);
        $reference = $client['reference'] ?? '';
        $credential = $client['credential'] ?? '';
        $capability = $client['capability'] ?? '';
        abort_unless(is_string($upstream) && filter_var($upstream, FILTER_VALIDATE_URL)
            && parse_url($upstream, PHP_URL_SCHEME) === 'https'
            && parse_url($upstream, PHP_URL_USER) === null
            && parse_url($upstream, PHP_URL_QUERY) === null
            && parse_url($upstream, PHP_URL_FRAGMENT) === null
            && preg_match('/\Arsv-[a-f0-9]{32}\z/', $reference)
            && preg_match('/\A[a-f0-9]{64}\z/', $credential)
            && preg_match('/\A[a-f0-9]{64}\z/', $capability), 503);

        $http = Http::acceptJson()->withToken($credential)->withHeaders(['X-Escrow-Allocation' => $capability])
            ->withoutRedirecting()->connectTimeout(3)->timeout(10);
        $url = rtrim($upstream, '/').'/'.$reference;
        try {
            if (! $checking && $request->isMethod('POST')) {
                $claim = $http->post($url.'/claim');
                if (! $claim->successful() || $claim->json('reference') !== $reference) {
                    return response()->json(['message' => 'The escrow allocation could not be claimed.'], 409)->header('Cache-Control', 'no-store');
                }
            }

            $operation = $checking ? '/check-escrow' : ($request->isMethod('POST') ? '/submit' : '/status');
            $response = $http->post($url.$operation);
            $result = $response->json();
        } catch (Throwable) {
            return response()->json(['message' => 'Escrow status is temporarily unavailable.'], 503)->header('Cache-Control', 'no-store');
        }
        abort_unless($response->successful() && is_array($result) && ($result['reference'] ?? null) === $reference, 409);

        $result['status_url'] = route('x-change.cockpit.quick-generate.sandbox-escrow', [], false);
        $result['check_url'] = ($result['can_check_escrow'] ?? false) === true
            ? route('x-change.cockpit.quick-generate.sandbox-escrow.check', ['reference' => $reference], false) : null;
        unset($result['can_check_escrow']);
        $result['detail_url'] = null;
        if (is_array($result['voucher'] ?? null)) {
            // The voucher remains in Payout. The sandbox only displays its issued stamp.
            $result['voucher']['detail_url'] = null;
        }

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
