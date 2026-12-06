<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\BroadcastMail;
use App\Models\BroadcastNotification;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

class BroadcastController extends Controller
{
    public function index()
    {
        $riwayatBroadcast = BroadcastNotification::with('Admin')->latest()->get();

        return view('admin.broadcast', compact('riwayatBroadcast'));
    }

    // Kirim broadcast
    public function store(Request $request)
    {
        $validated = $request->validate([
            'judul' => 'required|string|max:255',
            'isi' => 'required|string',
            'target_role' => 'required|in:semua,donatur,penerima',
        ]);

        // Simpan riwayat
        $broadcast = BroadcastNotification::create([
            'admin_id' => getAuthUser()->id,
            'judul' => $validated['judul'],
            'isi' => $validated['isi'],
            'target_role' => $validated['target_role'],
        ]);

        // Ambil penerima
        $users = User::whereNotNull('email')->where('email', '!=', '');

        if ($validated['target_role'] != 'semua') {
            $users->where('role', $validated['target_role']);
        }

        $berhasil = 0;
        $gagal = 0;

        // Masukkan email ke Queue
        try {
            $users->chunkById(100, function ($daftarUser) use ($broadcast, &$berhasil, &$gagal) {
                foreach ($daftarUser as $user) {
                    try {
                        Mail::to($user->email)->queue(new BroadcastMail($broadcast->judul, $broadcast->isi));

                        $berhasil++;
                    } catch (\Throwable $e) {
                        $gagal++;
                        report($e);
                    }
                }
            });
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('admin.broadcast')->with('pesan', 'Broadcast tersimpan, tetapi proses antrean email belum selesai.');
        }

        return redirect()->route('admin.broadcast')->with('pesan', "Broadcast tersimpan. {$berhasil} email berhasil diantrekan, {$gagal} gagal diantrekan.");
    }
}
