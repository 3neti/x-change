<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web\Claim;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use LBHurtado\Voucher\Models\Voucher;
use LBHurtado\XChange\Contracts\RiderStampArtworkArtifactStoreContract;
use LBHurtado\XChange\Contracts\VoucherLifecycleServiceContract;

final class ClaimStampArtworkController extends Controller
{
    public function __invoke(
        Request $request,
        string $code,
        string $sha256,
        RiderStampArtworkArtifactStoreContract $artifacts,
        VoucherLifecycleServiceContract $vouchers,
    ): Response {
        $voucher = Voucher::query()->where('code', strtoupper(trim($code)))->first();
        abort_unless($voucher instanceof Voucher, 404);

        $summary = $vouchers->showByCode((string) $voucher->code);
        $state = (string) data_get(
            $summary,
            'operational_status.key',
            data_get($summary, 'status'),
        );
        abort_unless($state === 'paid', 404);

        $artifact = $artifacts->descriptor($voucher);
        $card = $artifacts->read($voucher);
        abort_unless(
            $artifact !== null
                && $card !== null
                && hash_equals($artifact->sha256, strtolower($sha256)),
            404,
        );

        $headers = [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, s-maxage=31536000, immutable',
            'ETag' => $card->etag,
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($request->header('If-None-Match') === $card->etag) {
            return response('', 304, $headers);
        }

        return response($card->contents, 200, $headers);
    }
}
