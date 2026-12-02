@extends('layout.admin')

@section('judul', 'Riwayat Aktivitas User')

@section('konten')

    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="fw-bold mb-1">Riwayat Aktivitas</h4>
            <p class="text-secondary mb-0">
                {{ $user->name }} — {{ $user->email }}
            </p>
        </div>

        <a href="{{ route('admin.user') }}" class="btn btn-outline-secondary">
            Kembali
        </a>
    </div>

    <div class="wc-card p-3">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr class="text-secondary small text-uppercase">
                        <th>Aktivitas</th>
                        <th>Dilakukan Oleh</th>
                        <th>Waktu</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse ($riwayat as $item)
                        <tr>
                            <td>
                                @if ($item->aktivitas == 'login')
                                    <span class="badge text-bg-success">Login</span>
                                @elseif ($item->aktivitas == 'logout')
                                    <span class="badge text-bg-secondary">Logout</span>
                                @elseif ($item->aktivitas == 'suspend')
                                    <span class="badge text-bg-danger">Suspend</span>
                                @elseif ($item->aktivitas == 'restore')
                                    <span class="badge text-bg-primary">Aktifkan Kembali</span>
                                @else
                                    {{ ucfirst($item->aktivitas) }}
                                @endif
                            </td>

                            <td>
                                @if ($item->actor_id == $item->user_id)
                                    User sendiri
                                @else
                                    Admin (ID: {{ $item->actor_id }})
                                @endif
                            </td>

                            <td class="small text-secondary">
                                {{ \Carbon\Carbon::parse($item->created_at)->timezone('Asia/Jakarta')->format('d M Y H:i') }}
                                WIB
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="3" class="text-center text-secondary py-4">
                                Belum ada aktivitas yang tercatat.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">
            {{ $riwayat->links() }}
        </div>
    </div>

@endsection
