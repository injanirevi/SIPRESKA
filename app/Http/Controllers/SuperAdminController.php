<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Sivitas;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SuperAdminController extends Controller
{
    /**
     * Memastikan hanya Super Administrator yang dapat mengakses controller ini.
     */
    private function checkSuperAdmin(Request $request): void
    {
        $user = $request->user() ?: auth()->user();
        abort_unless(
            $user && $user->role === 'super_admin',
            403,
            'Halaman ini memiliki tingkat kewenangan khusus dan hanya dapat diakses oleh Super Administrator.'
        );
    }

    /**
     * Tampilkan daftar seluruh akun sistem (Admin, Dosen, Mahasiswa).
     */
    public function index(Request $request): View
    {
        $this->checkSuperAdmin($request);

        $query = User::with(['admin', 'sivitas'])->orderByDesc('id');

        // Pencarian
        $q = trim((string) $request->get('q', ''));
        if ($q !== '') {
            $query->where(function ($sub) use ($q) {
                $sub->where('nim_nip', 'like', "%{$q}%")
                    ->orWhereHas('admin', fn ($a) => $a->where('nama', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"))
                    ->orWhereHas('sivitas', fn ($s) => $s->where('nama', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%"));
            });
        }

        // Filter Role
        $roleFilter = trim((string) $request->get('role', ''));
        if ($roleFilter !== '' && in_array($roleFilter, ['super_admin', 'admin', 'dosen', 'mahasiswa'], true)) {
            $query->where('role', $roleFilter);
        }

        // Filter Status
        $statusFilter = trim((string) $request->get('status', ''));
        if ($statusFilter === 'aktif') {
            $query->where(function ($sub) {
                $sub->whereHas('sivitas', fn ($s) => $s->where('status', 'aktif'))
                    ->orWhereIn('role', ['admin', 'super_admin']);
            });
        } elseif ($statusFilter === 'nonaktif') {
            $query->whereHas('sivitas', fn ($s) => $s->where('status', 'nonaktif'));
        }

        $users = $query->paginate(25)->withQueryString();

        // Ringkasan Statistik Akun (1 query GROUP BY menggantikan 5 query COUNT terpisah)
        $roleCounts = User::query()
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        $totalSuperAdmin = (int) ($roleCounts['super_admin'] ?? 0);
        $totalAdmin = (int) ($roleCounts['admin'] ?? 0);
        $totalDosen = (int) ($roleCounts['dosen'] ?? 0);
        $totalMahasiswa = (int) ($roleCounts['mahasiswa'] ?? 0);
        $totalSemua = (int) $roleCounts->sum();

        return view('dashboard.superadmin.users', compact(
            'users',
            'totalSemua',
            'totalSuperAdmin',
            'totalAdmin',
            'totalDosen',
            'totalMahasiswa',
            'q',
            'roleFilter',
            'statusFilter'
        ));
    }

    /**
     * Buat akun baru (Admin, Mahasiswa, atau Dosen).
     */
    public function store(Request $request): RedirectResponse
    {
        $this->checkSuperAdmin($request);

        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'nim_nip' => ['required', 'string', 'max:50', 'unique:users,nim_nip'],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:super_admin,admin,dosen,mahasiswa'],
            'password' => ['required', 'string', 'min:6'],
            'jabatan' => ['nullable', 'string', 'max:100'],
            'program_studi' => ['nullable', 'string', 'max:150'],
            'fakultas' => ['nullable', 'string', 'max:150'],
            'no_hp' => ['nullable', 'string', 'max:30'],
        ], [
            'nim_nip.unique' => 'NIM/NIP atau Username tersebut sudah terdaftar di sistem.',
            'password.min' => 'Kata sandi minimal terdiri dari 6 karakter.',
        ]);

        DB::transaction(function () use ($validated) {
            $user = User::create([
                'nim_nip' => $validated['nim_nip'],
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
            ]);

            if (in_array($validated['role'], ['admin', 'super_admin'], true)) {
                Admin::create([
                    'user_id' => $user->id,
                    'nama' => $validated['nama'],
                    'jabatan' => $validated['jabatan'] ?: ($validated['role'] === 'super_admin' ? 'Super Administrator' : 'Administrator'),
                    'email' => $validated['email'],
                    'no_hp' => $validated['no_hp'] ?? null,
                ]);
            } else {
                $existingSivitas = Sivitas::where('nim', $user->nim_nip)
                    ->orWhere('user_id', $user->id)
                    ->first();

                $sivitasData = [
                    'user_id' => $user->id,
                    'nim' => $user->nim_nip,
                    'nama' => $validated['nama'],
                    'email' => $validated['email'],
                    'jenis_sivitas' => $validated['role'],
                    'program_studi' => $validated['program_studi'] ?: 'Belum diisi',
                    'fakultas' => $validated['fakultas'] ?: 'Belum diisi',
                    'no_hp' => $validated['no_hp'] ?? null,
                    'status' => 'aktif',
                ];

                if ($existingSivitas) {
                    $existingSivitas->update($sivitasData);
                } else {
                    Sivitas::create($sivitasData);
                }
            }
        });

        return redirect()->route('superadmin.users.index')
            ->with('success', "Akun baru {$validated['nama']} ({$validated['role']}) berhasil ditambahkan.");
    }

    /**
     * Perbarui data akun pengguna atau admin.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        $this->checkSuperAdmin($request);

        $validated = $request->validate([
            'nama' => ['required', 'string', 'max:255'],
            'nim_nip' => ['required', 'string', 'max:50', Rule::unique('users', 'nim_nip')->ignore($user->id)],
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:super_admin,admin,dosen,mahasiswa'],
            'status' => ['nullable', 'in:aktif,nonaktif'],
            'jabatan' => ['nullable', 'string', 'max:100'],
            'program_studi' => ['nullable', 'string', 'max:150'],
            'fakultas' => ['nullable', 'string', 'max:150'],
            'no_hp' => ['nullable', 'string', 'max:30'],
        ]);

        DB::transaction(function () use ($user, $validated) {
            $user->update([
                'nim_nip' => $validated['nim_nip'],
                'role' => $validated['role'],
            ]);

            if (in_array($validated['role'], ['admin', 'super_admin'], true)) {
                if ($user->admin) {
                    $user->admin->update([
                        'nama' => $validated['nama'],
                        'jabatan' => $validated['jabatan'] ?: ($validated['role'] === 'super_admin' ? 'Super Administrator' : 'Administrator'),
                        'email' => $validated['email'],
                        'no_hp' => $validated['no_hp'] ?? null,
                    ]);
                } else {
                    Admin::create([
                        'user_id' => $user->id,
                        'nama' => $validated['nama'],
                        'jabatan' => $validated['jabatan'] ?: 'Administrator',
                        'email' => $validated['email'],
                        'no_hp' => $validated['no_hp'] ?? null,
                    ]);
                }
            } else {
                if ($user->sivitas) {
                    $user->sivitas->update([
                        'nim' => $user->nim_nip,
                        'nama' => $validated['nama'],
                        'email' => $validated['email'],
                        'jenis_sivitas' => $validated['role'],
                        'program_studi' => $validated['program_studi'] ?: $user->sivitas->program_studi,
                        'fakultas' => $validated['fakultas'] ?: $user->sivitas->fakultas,
                        'no_hp' => $validated['no_hp'] ?? $user->sivitas->no_hp,
                        'status' => $validated['status'] ?? 'aktif',
                    ]);
                } else {
                    $existingSivitas = Sivitas::where('nim', $user->nim_nip)->first();
                    $sivitasData = [
                        'user_id' => $user->id,
                        'nim' => $user->nim_nip,
                        'nama' => $validated['nama'],
                        'email' => $validated['email'],
                        'jenis_sivitas' => $validated['role'],
                        'program_studi' => $validated['program_studi'] ?: 'Belum diisi',
                        'fakultas' => $validated['fakultas'] ?: 'Belum diisi',
                        'no_hp' => $validated['no_hp'] ?? null,
                        'status' => $validated['status'] ?? 'aktif',
                    ];

                    if ($existingSivitas) {
                        $existingSivitas->update($sivitasData);
                    } else {
                        Sivitas::create($sivitasData);
                    }
                }
            }
        });

        return redirect()->route('superadmin.users.index')
            ->with('success', "Data akun {$validated['nama']} berhasil diperbarui.");
    }

    /**
     * Super Admin mengubah kata sandi akun pengguna manapun.
     */
    public function updatePassword(Request $request, User $user): RedirectResponse
    {
        $this->checkSuperAdmin($request);

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi baru minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
        ]);

        $nama = $user->admin?->nama ?? $user->sivitas?->nama ?? $user->nim_nip;

        return redirect()->route('superadmin.users.index')
            ->with('success', "Kata sandi untuk akun {$nama} ({$user->nim_nip}) berhasil diperbarui.");
    }

    /**
     * Hapus akun pengguna / admin.
     */
    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->checkSuperAdmin($request);

        $currentUser = $request->user() ?: auth()->user();
        if ($user->id === $currentUser?->id) {
            return back()->with('error', 'Anda tidak dapat menghapus akun Super Admin yang sedang digunakan untuk masuk.');
        }

        if ($user->role === 'super_admin' && User::where('role', 'super_admin')->count() <= 1) {
            return back()->with('error', 'Tidak dapat menghapus satu-satunya akun Super Administrator di sistem.');
        }

        if ($user->admin && $user->admin->verifikasis()->exists()) {
            return back()->with('error', 'Akun admin ini memiliki riwayat verifikasi prestasi sehingga tidak dapat dihapus demi menjaga jejak audit. Anda dapat mengubah kata sandinya sebagai gantinya.');
        }

        $nama = $user->admin?->nama ?? $user->sivitas?->nama ?? $user->nim_nip;

        DB::transaction(function () use ($user) {
            // Hapus profil admin atau sivitas terkait
            $user->admin()?->delete();
            $user->sivitas()?->delete();
            $user->delete();
        });

        Log::info('Super Admin menghapus akun pengguna', [
            'actor_id' => $currentUser?->id,
            'deleted_user_id' => $user->id,
            'deleted_role' => $user->role,
        ]);

        return redirect()->route('superadmin.users.index')
            ->with('success', "Akun {$nama} berhasil dihapus dari sistem.");
    }

    /**
     * Masuk (Impersonate) langsung ke akun pengguna/dosen/admin lain.
     */
    public function impersonate(Request $request, User $user): RedirectResponse
    {
        $this->checkSuperAdmin($request);

        $currentUser = $request->user() ?: auth()->user();
        if ($user->id === $currentUser?->id) {
            return back()->with('error', 'Anda sudah berada di akun ini.');
        }

        if ($user->role === 'super_admin') {
            return back()->with('error', 'Anda tidak dapat menggunakan mode impersonate pada akun sesama Super Administrator.');
        }

        \Illuminate\Support\Facades\Auth::login($user);
        $request->session()->regenerate();
        // Simpan id super admin di session baru agar bisa kembali kapan saja
        $request->session()->put('impersonator_id', $currentUser->id);

        Log::info('Super Admin memulai sesi impersonate', [
            'super_admin_id' => $currentUser->id,
            'target_user_id' => $user->id,
            'target_role' => $user->role,
            'ip' => $request->ip(),
        ]);

        $targetName = $user->admin?->nama ?? $user->sivitas?->nama ?? $user->nim_nip;
        $roleName = ucfirst(str_replace('_', ' ', $user->role));

        return redirect()->route('dashboard')
            ->with('success', "Mode Akses Aktif: Anda sekarang masuk sebagai {$targetName} ({$roleName}).");
    }

    /**
     * Kembali ke akun Super Administrator dari mode impersonate.
     */
    public function leaveImpersonate(Request $request): RedirectResponse
    {
        $impersonatedUserId = $request->user()?->id;
        $impersonatorId = $request->session()->pull('impersonator_id');

        if (! $impersonatorId) {
            return redirect()->route('dashboard');
        }

        $superAdmin = User::find($impersonatorId);

        if ($superAdmin && $superAdmin->role === 'super_admin') {
            \Illuminate\Support\Facades\Auth::login($superAdmin);
            $request->session()->regenerate();

            Log::info('Super Admin keluar dari sesi impersonate', [
                'super_admin_id' => $superAdmin->id,
                'from_user_id' => $impersonatedUserId,
                'ip' => $request->ip(),
            ]);

            return redirect()->route('superadmin.users.index')
                ->with('success', 'Telah kembali ke akun Super Administrator.');
        }

        \Illuminate\Support\Facades\Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
