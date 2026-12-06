@extends('layout.admin')

@section('judul', 'Kelola User')

@section('konten')

    <h4 class="fw-bold mb-4">Kelola User</h4>

    @if (session('pesan'))
        <div class="alert alert-info">
            {{ session('pesan') }}
        </div>
    @endif

    <div class="wc-card p-3">
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr class="text-secondary small text-uppercase">
                        <th>Nama</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Bergabung</th>
                        <th>Aksi</th>
                    </tr>
                </thead>

                <tbody>
                    @forelse ($users as $item)
                        <tr>
                            <td>{{ $item->name }}</td>
                            <td>{{ $item->email }}</td>

                            <td>
                                <span class="wc-badge wc-badge-biasa">
                                    {{ ucfirst($item->role) }}
                                </span>
                            </td>

                            <td>
                                @if ($item->trashed())
                                    <span class="badge text-bg-danger">
                                        Suspended
                                    </span>
                                @elseif ($item->role == 'penerima')
                                    <span
                                        class="badge text-bg-{{ $item->status_verifikasi == 'approved' ? 'success' : ($item->status_verifikasi == 'rejected' ? 'danger' : 'warning') }}">
                                        {{ ucfirst($item->status_verifikasi ?? 'pending') }}
                                    </span>
                                @else
                                    <span class="badge text-bg-success">
                                        Aktif
                                    </span>
                                @endif
                            </td>

                            <td class="small text-secondary">
                                {{ $item->created_at->format('d M Y') }}
                            </td>

                            <td>
                                <div class="d-flex gap-2 justify-content-end">
                                    <a href="{{ route('admin.user.aktivitas', $item->id) }}"
                                        class="btn btn-sm btn-outline-secondary">
                                        Riwayat
                                    </a>

                                    @if ($item->trashed())
                                        <form method="POST" action="{{ route('admin.user.restore', $item->id) }}">
                                            @csrf
                                            @method('PATCH')

                                            <button type="submit" class="btn btn-sm btn-outline-success">
                                                Aktifkan
                                            </button>
                                        </form>
                                    @else
                                        <form method="POST" action="{{ route('admin.user.suspend', $item->id) }}"
                                            onsubmit="return confirm('Yakin ingin suspend user ini?')">
                                            @csrf
                                            @method('DELETE')

                                            <button type="submit" class="btn btn-sm btn-outline-danger">
                                                Suspend
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="text-center text-secondary py-4">
                                Belum ada user.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-3">
            {{ $users->links() }}
        </div>
    </div>

@endsection
