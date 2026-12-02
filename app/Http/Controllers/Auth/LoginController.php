<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class LoginController extends Controller
{
    public function index()
    {
        return view('auth.login');
    }

    public function doLogin(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $credential = [
            'email' => $request->email,
            'password' => $request->password,
        ];

        $remember = $request->has('remember');

        if (Auth::attempt($credential, $remember)) {
            $request->session()->regenerate();
            // Catat login
            DB::table('user_activities')->insert([
                'user_id' => getAuthUser()->id,
                'actor_id' => getAuthUser()->id,
                'aktivitas' => 'login',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (getAuthUser()->role == 'admin') {
                return redirect()->route('admin.dashboard');
            } elseif (getAuthUser()->role == 'penerima') {
                return redirect()->route('mitra.dashboard');
            } else {
                return redirect()->route('donatur.beranda');
            }
        }

        return redirect()->back()
            ->with('pesan', 'Email atau password salah');
    }

    public function logout(Request $request)
    {
        $user = getAuthUser();

        if ($user) {
            // Catat logout
            DB::table('user_activities')->insert([
                'user_id' => $user->id,
                'actor_id' => $user->id,
                'aktivitas' => 'logout',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
