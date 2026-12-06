<?php

namespace App\Services;

use App\Models\Campaign;
use Illuminate\Support\Facades\Storage;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class CampaignQrService
{
    public function generate(Campaign $campaign): void
    {
        $path = 'campaigns/qrcodes/' . $campaign->slug . '.svg';
        $svg = QrCode::format('svg')
            ->size(300)
            ->margin(2)
            ->generate(route('donatur.campaign.show', $campaign->slug));

        Storage::disk('public')->put($path, $svg);

        $campaign->update(['qr_code_path' => $path]);
    }

    public function delete(Campaign $campaign): void
    {
        if ($campaign->qr_code_path) {
            Storage::disk('public')->delete($campaign->qr_code_path);
            $campaign->update(['qr_code_path' => null]);
        }
    }
}