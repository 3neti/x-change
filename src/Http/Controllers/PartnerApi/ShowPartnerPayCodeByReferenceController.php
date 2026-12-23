<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\PartnerApi;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Models\PartnerApiPayCodeReference;
use LBHurtado\XChange\Models\ReserveTransfer;
use LBHurtado\XChange\Services\ApiResponseFactory;
use LBHurtado\XChange\Services\PartnerApi\PartnerApiRequestContext;
use LBHurtado\XChange\Services\PartnerApi\PartnerEscrowStatus;
use LBHurtado\XChange\Services\PartnerApi\PartnerPayCodeReadModel;

class ShowPartnerPayCodeByReferenceController extends Controller
{
    public function __invoke(
        string $externalReference,
        PartnerApiRequestContext $context,
        PartnerPayCodeReadModel $payCodes,
        ApiResponseFactory $responses,
    ): JsonResponse {
        $transferId = DB::table('x_change_partner_issuance_reservations')
            ->where('partner_api_client_id', $context->client()->getKey())
            ->where('external_reference', $externalReference)->whereNull('voucher_id')->value('reserve_transfer_id');
        if ($transferId !== null) {
            $transfer = ReserveTransfer::query()->whereMorphedTo('owner', $context->issuer())->findOrFail($transferId);

            return $responses->success(app(PartnerEscrowStatus::class)->present($transfer, $externalReference));
        }
        $reference = PartnerApiPayCodeReference::query()
            ->whereBelongsTo($context->client(), 'client')
            ->where('external_reference', $externalReference)
            ->with('voucher:id,code')
            ->firstOrFail();

        return $responses->success(
            $payCodes->find((string) $reference->voucher->code, $context->issuer()),
        );
    }
}
