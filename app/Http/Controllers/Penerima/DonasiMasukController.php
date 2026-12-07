<?php

namespace App\Http\Controllers\Penerima;

use App\Http\Controllers\Controller;
use App\Models\Donation;
use App\Models\User;
use App\Services\GoodsReceiptService;

class DonasiMasukController extends Controller
{
    public function __construct(private GoodsReceiptService $goodsReceiptService) {}

    public function index()
    {
        $user = getAuthUser();
        $this->authorize('viewAny', Donation::class);
        $donasiMasuk = Donation::with([
            'Campaign',
            'Donatur',
            'Shipment'
        ])
            ->whereHas('Campaign', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->latest()
            ->paginate(10);

        return view('penerima.donasi-masuk', compact('donasiMasuk'));
    }

    public function konfirmasiDiterima(Donation $donation)
    {
        $this->authorize('konfirmasiDiterima', $donation);

        $actor = getAuthUser();
        abort_unless($actor instanceof User, 403);

        $result = $this->goodsReceiptService->confirmPhysicalReceipt((int) $donation->getKey(), $actor);

        if ($result['outcome'] === 'already_confirmed') {
            return redirect()
                ->back()
                ->with('info', 'Donasi barang ini sudah dikonfirmasi sebelumnya.');
        }

        return redirect()
            ->back()
            ->with('success', 'Donasi barang berhasil dikonfirmasi!');
    }
}