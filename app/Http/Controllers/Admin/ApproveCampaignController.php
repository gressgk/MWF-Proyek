<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\ApprovalNotificationService;
use App\Services\CampaignQrService;
use Illuminate\Http\Request;

class ApproveCampaignController extends Controller
{
    public function __construct(
        private CampaignQrService $qrService,
        private ApprovalNotificationService $notifier,
    ) {}


    public function index()
    {
        $campaignPending = Campaign::with('Penerima', 'Category')->where('status', 'pending_approval')->get();
        return view('admin.approve-campaign', compact('campaignPending'));
    }

    public function approve(Campaign $campaign)
    {
        $this->authorize('approve', $campaign);

        if ($campaign->status !== 'pending_approval') {
            return redirect()->route('admin.approve-campaign')
                ->with('error', 'Campaign is not awaiting approval.');
        }

        $campaign->update([
            'status' => 'aktif',
            'alasan_ditolak' => null,
        ]);
        $this->qrService->generate($campaign);

        $emailDiantrekan = $this->notifier->sendCampaign($campaign, true);

        return redirect()->route('admin.approve-campaign')
            ->with('success', $emailDiantrekan
                ? 'Campaign berhasil disetujui. Email notifikasi telah diantrekan.'
                : 'Campaign disetujui, tetapi email gagal diantrekan.');
    }

    public function reject(Request $request, Campaign $campaign)
    {
        $this->authorize('reject', $campaign);

        if ($campaign->status !== 'pending_approval') {
            return redirect()->route('admin.approve-campaign')
                ->with('error', 'Campaign is not awaiting approval.');
        }

        $validated = $request->validate([
            'alasan_ditolak' => 'required|string|max:1000',
        ]);

        $campaign->update([
            'status' => 'ditolak',
            'alasan_ditolak' => $validated['alasan_ditolak'],
        ]);

        $this->qrService->delete($campaign);

        $emailDiantrekan = $this->notifier->sendCampaign($campaign, false, $validated['alasan_ditolak']);

        return redirect()->route('admin.approve-campaign')
            ->with('success', $emailDiantrekan
                ? 'Campaign ditolak. Email notifikasi telah diantrekan.'
                : 'Campaign ditolak, tetapi email gagal diantrekan. Periksa log Laravel.');
    }

    public function show(Campaign $campaign)
   {
        $campaign->load(['Category', 'Penerima']);
        return view('admin.approve-campaign-show', compact('campaign'));
    }
}
