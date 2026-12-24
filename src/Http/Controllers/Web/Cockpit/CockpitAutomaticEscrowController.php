<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Cockpit;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class CockpitAutomaticEscrowController
{
    public function __invoke(Request $request, string $operation): JsonResponse
    {
        abort_unless(CockpitSandboxEscrowController::available($request) && config('x-change.reserve_transfer.sandbox_client.automatic'), 404);
        abort_unless($request->isMethod($operation === 'status' ? 'GET' : 'POST'), 405);
        $client = config('x-change.reserve_transfer.sandbox_client');
        $endpoint = rtrim((string) $client['endpoint'], '/');
        abort_unless(filter_var($endpoint, FILTER_VALIDATE_URL) && parse_url($endpoint, PHP_URL_SCHEME) === 'https'
            && parse_url($endpoint, PHP_URL_USER) === null && parse_url($endpoint, PHP_URL_QUERY) === null
            && parse_url($endpoint, PHP_URL_FRAGMENT) === null && filled($client['credential']), 503);
        $input = $request->validate([
            'order' => [$operation === 'quote' ? 'nullable' : 'required', 'uuid'],
            'principal_minor' => [in_array($operation, ['quote', 'issue'], true) ? 'required' : 'prohibited', 'integer', 'min:1'],
            'fee_minor' => [$operation === 'issue' ? 'required' : 'prohibited', 'integer', 'min:0'],
            'reference' => [in_array($operation, ['status', 'check'], true) ? 'required' : 'prohibited', 'regex:/^rsv-[a-f0-9]{32}$/D'],
        ]);
        $owner = (string) $request->user()->getAuthIdentifier();
        $order = $input['order'] ?? '';
        $http = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(10)
            ->withToken($client['credential'])->withHeaders([
                'X-Sandbox-Owner' => $owner,
                'X-Escrow-Allocation' => hash_hmac('sha256', "automatic-escrow:{$owner}:{$order}", app('encrypter')->getKey()),
            ]);
        if ($operation === 'quote' || $operation === 'issue') {
            $reply = $http->post($endpoint.'/automatic/'.$operation, $request->only(['order', 'principal_minor', 'fee_minor']));
            if ($operation === 'issue' && $reply->status() === 409) {
                return response()->json([
                    'code' => 'order_terms_conflict',
                    'message' => 'This order already has different terms. Contact support with the order reference before issuing again.',
                ], 409);
            }
            if ($reply->status() === 422) {
                $message = $reply->json('message');

                return response()->json(['message' => in_array($message, ['Available Client Funds cannot cover the principal and fee.', 'The issuance fee changed. Check the quote again.'], true) ? $message : 'Check the amount and quote again.'], 422);
            }
            abort_unless($reply->successful(), 503);
            if ($operation === 'quote') {
                abort_unless($reply->json('principal_minor') === (int) $input['principal_minor'] && is_int($reply->json('fee_minor')) && $reply->json('fee_minor') >= 0, 503);

                return response()->json(['principal_minor' => (int) $input['principal_minor'], 'fee_minor' => $reply->json('fee_minor')])->header('Cache-Control', 'no-store');
            }
            $reference = $reply->json('reference');
        } else {
            $reference = $input['reference'];
        }
        abort_unless(is_string($reference) && preg_match('/^rsv-[a-f0-9]{32}$/D', $reference), 503);
        $result = $http->post($endpoint.'/'.$reference.'/'.($operation === 'check' ? 'check-escrow' : 'status'));
        abort_unless($result->successful() && $result->json('reference') === $reference, 409);
        $data = $result->json();
        $args = ['order' => $order, 'reference' => $reference];
        $route = 'x-change.cockpit.quick-generate.automatic-escrow';
        $data['status_url'] = route($route, ['operation' => 'status'] + $args, false);
        $data['check_url'] = ($data['can_check_escrow'] ?? false) ? route($route, ['operation' => 'check'] + $args, false) : null;
        unset($data['can_check_escrow']);
        $data['detail_url'] = null;
        if (isset($data['voucher'])) {
            $data['voucher']['detail_url'] = null;
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }
}
