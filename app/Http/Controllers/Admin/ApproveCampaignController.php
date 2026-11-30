<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Services\ApprovalNotificationService;
use Illuminate\Http\Request;

class ApproveCampaignController extends Controller
{
    public function index()
    {
        $campaignPending = Campaign::with('Penerima', 'Category')->where('status', 'pending_approval')->get();
        return view('admin.approve-campaign', compact('campaignPending'));
    }

    public function approve(Campaign $campaign)
    {
        $this->authorize('approve', $campaign);

        if ($campaign->status !== 'pending_approval') {
            return back()->with('error', 'Campaign is not awaiting approval.');
        }

        $campaign->update([
            'status' => 'aktif',
            'alasan_ditolak' => null,
        ]);

        $emailDiantrekan = app(ApprovalNotificationService::class)
            ->sendCampaign($campaign, true);

        return back()->with('success', $emailDiantrekan
            ? 'Campaign disetujui. Email notifikasi telah diantrekan.'
            : 'Campaign disetujui, tetapi email gagal diantrekan. Periksa log Laravel.');
    }

    public function reject(Request $request, Campaign $campaign)
    {
        $this->authorize('reject', $campaign);

        if ($campaign->status !== 'pending_approval') {
            return back()->with('error', 'Campaign is not awaiting approval.');
        }

        $validated = $request->validate([
            'alasan_ditolak' => 'required|string|max:1000',
        ]);

        $campaign->update([
            'status' => 'ditolak',
            'alasan_ditolak' => $validated['alasan_ditolak'],
        ]);

        $emailDiantrekan = app(ApprovalNotificationService::class)
            ->sendCampaign($campaign, false, $validated['alasan_ditolak']);

        return back()->with('success', $emailDiantrekan
            ? 'Campaign ditolak. Email notifikasi telah diantrekan.'
            : 'Campaign ditolak, tetapi email gagal diantrekan. Periksa log Laravel.');
    }
}
