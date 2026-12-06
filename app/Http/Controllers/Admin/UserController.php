<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    public function index()
    {
        $users = User::withTrashed()->whereIn('role', ['donatur', 'penerima'])->latest()->paginate(15);

        return view('admin.user-index', compact('users'));
    }

    // Suspend user
    public function suspend(User $user)
    {
        abort_unless(in_array($user->role, ['donatur', 'penerima']),404);

        DB::transaction(function () use ($user) {
            $user->delete();

            DB::table('user_activities')->insert([
                'user_id' => $user->id,
                'actor_id' => getAuthUser()->id,
                'aktivitas' => 'suspend',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return redirect()->route('admin.user')->with('pesan', 'User berhasil disuspend.');
    }

    // Aktifkan kembali user
    public function restore($id)
    {
        $user = User::withTrashed()->whereIn('role', ['donatur', 'penerima'])->findOrFail($id);

        if (!$user->trashed()) {
            return redirect()->route('admin.user')->with('pesan', 'User sudah aktif.');
        }

        DB::transaction(function () use ($user) {
            $user->restore();

            DB::table('user_activities')->insert([
                'user_id' => $user->id,
                'actor_id' => getAuthUser()->id,
                'aktivitas' => 'restore',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return redirect()->route('admin.user')->with('pesan', 'User berhasil diaktifkan kembali.');
    }

    // Riwayat aktivitas
    public function aktivitas($id)
    {
        $user = User::withTrashed()->whereIn('role', ['donatur', 'penerima'])->findOrFail($id);

        $riwayat = DB::table('user_activities')->where('user_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->paginate(15);

        return view('admin.user-aktivitas', compact('user', 'riwayat'));
    }
}
