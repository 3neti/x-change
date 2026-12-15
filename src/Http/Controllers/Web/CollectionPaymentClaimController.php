<?php

declare(strict_types=1);

namespace LBHurtado\XChange\Http\Controllers\Web;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use LBHurtado\XChange\Models\CampaignPaymentRecognition;

final class CollectionPaymentClaimController
{
    public function show(Request $request, string $payment): Response
    {
        $recognition = $this->recognition($payment);
        $assigned = DB::table('x_change_campaign_payment_assignments')
            ->where('recognition_id', $recognition->getKey())
            ->exists();

        return response()->view('x-change::collection-payment-claim', [
            'title' => $recognition->campaignRecord()->title,
            'amount' => number_format($recognition->gross_amount_minor / 100, 2),
            'action' => $request->fullUrl(),
            'assigned' => $assigned,
        ])->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, string $payment): RedirectResponse
    {
        $recognition = $this->recognition($payment);
        $data = $request->validate(['participant_name' => ['required', 'string', 'max:120']]);

        DB::table('x_change_campaign_payment_assignments')->insertOrIgnore([
            'recognition_id' => $recognition->getKey(),
            'participant_name' => encrypt($data['participant_name']),
            'updated_at' => now(),
        ]);

        return redirect()->to($request->fullUrl())->header('Referrer-Policy', 'no-referrer');
    }

    private function recognition(string $payment): CampaignPaymentRecognition
    {
        $recognition = CampaignPaymentRecognition::query()
            ->where('reference', $payment)
            ->whereNotNull('campaign_payment_qr_binding_id')
            ->with('binding.campaign')
            ->firstOrFail();

        abort_unless(data_get($recognition->campaignRecord()->settings, 'collection_amount_minor') !== null, 404);

        return $recognition;
    }
}
