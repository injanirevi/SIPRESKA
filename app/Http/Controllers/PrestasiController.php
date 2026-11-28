<?php

namespace App\Http\Controllers;

use App\Models\Prestasi;
use App\Models\KategoriPrestasi;
use App\Models\TingkatPrestasi;
use App\Models\Sivitas;
use App\Models\AnggotaPrestasi;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PrestasiController extends Controller
{
    private function buildPesertaDirectory($prestasis, ?string $role = null)
    {
        $peserta = [];
        foreach ($prestasis as $prestasi) {
            $anggotaList = $prestasi->anggota;
            if ($role === 'dosen') {
                $anggotaList = $anggotaList->filter(fn ($anggota) => data_get($anggota, 'sivitas.user.role') === 'dosen');
            } elseif ($role === 'mahasiswa') {
                $anggotaList = $anggotaList->filter(fn ($anggota) => data_get($anggota, 'sivitas.user.role') === 'mahasiswa' || $anggota->peran === 'anggota');
            }

            foreach ($anggotaList as $anggota) {
                $nomor = mb_strtolower(trim((string) ($anggota->nim_nip ?: $anggota->sivitas?->user?->nim_nip)));
                $key = $anggota->sivitas_id
                    ? 'sivitas:' . $anggota->sivitas_id
                    : ($nomor !== '' ? 'nomor:' . $nomor : 'nama:' . mb_strtolower(trim((string) ($anggota->nama ?: $anggota->sivitas?->nama))));

                if (!isset($peserta[$key])) {
                    $peserta[$key] = [
                        'anggota' => $anggota,
                        'nama' => $anggota->nama ?: $anggota->sivitas?->nama ?: 'Nama belum tersedia',
                        'nim' => $anggota->nim_nip ?: $anggota->sivitas?->nim ?: $anggota->sivitas?->user?->nim_nip,
                        'jenis_sivitas' => $anggota->sivitas?->jenis_sivitas ?: $role,
                        'program_studi' => $anggota->sivitas?->program_studi,
                        'fakultas' => $anggota->sivitas?->fakultas,
                        'prestasis' => collect(),
                    ];
                }
                if (!$peserta[$key]['prestasis']->contains('id', $prestasi->id)) {
                    $peserta[$key]['prestasis']->push($prestasi);
                }
            }
        }

        return collect($peserta)->sort(function ($a, $b) {
            $totalA = $a['prestasis']->count();
            $totalB = $b['prestasis']->count();
            if ($totalA !== $totalB) {
                return $totalB <=> $totalA; // Urutkan dari jumlah prestasi terbesar
            }
            return strcasecmp($a['nama'], $b['nama']);
        })->values();
    }

    private function tampilkanDirektoriPeserta(string $judul, string $deskripsi, ?string $role = null)
    {
        $prestasis = Prestasi::with([
            'kategori', 'tingkat', 'anggota.sivitas.user', 'bukti',
        ])
            ->where('status', 'disetujui')
            ->when($role, fn ($query) => $query->whereHas('anggota.sivitas.user', fn ($sivitas) => $sivitas->where('role', $role)))
            ->orderByDesc('tahun')
            ->orderByDesc('created_at')
            ->get();

        return view('prestasi.peserta-tingkat', [
            'judul' => $judul,
            'deskripsi' => $deskripsi,
            'peserta' => $this->buildPesertaDirectory($prestasis, $role),
            'label' => $role === 'mahasiswa' ? 'MAHASISWA BERPRESTASI' : ($role === 'dosen' ? 'DOSEN BERPRESTASI' : 'SIVITAS AKADEMIKA'),
            'backRoute' => route('home'),
        ]);
    }

    public function katalogPublik()
    {
        return $this->tampilkanDirektoriPeserta(
            'Semua Sivitas Berprestasi',
            'Jelajahi profil sivitas dan riwayat pencapaian yang telah disetujui di SIPRESKA.'
        );
    }
    public function detailPublik(Prestasi $prestasi)
    {
        $user = auth()->user();
        $isOwnerOrMember = $user && (
            $prestasi->anggota()->whereHas('sivitas', fn ($q) => $q->where('user_id', $user->id))->exists()
            || ($user->nim_nip && $prestasi->anggota()->where('nim_nip', $user->nim_nip)->exists())
        );
        $isAdmin = $user && in_array($user->role, ['admin', 'super_admin'], true);

        abort_unless($prestasi->status === 'disetujui' || $isAdmin || $isOwnerOrMember, 404);

        $prestasi->load([
            'kategori',
            'tingkat',
            'anggota.sivitas.user',
            'bukti',
            'verifikasi',
        ]);

        // The public detail page is presented as a participant profile. Keep
        // the clicked achievement visible even when it has no linked profile.
        $anggotaProfil = $prestasi->anggota->first(fn ($anggota) => $anggota->sivitas !== null)
            ?? $prestasi->anggota->first();
        $profil = $anggotaProfil?->sivitas;
        $nimNip = $anggotaProfil?->nim_nip ?: $profil?->user?->nim_nip;
        $backUrl = route('prestasi.publik');

        $riwayatPrestasi = Prestasi::with([
            'kategori',
            'tingkat',
            'anggota.sivitas.user',
            'bukti',
        ])
            ->where('status', 'disetujui')
            ->whereHas('anggota', function ($query) use ($profil, $nimNip) {
                if ($profil) {
                    $query->where('sivitas_id', $profil->id);
                } elseif ($nimNip) {
                    $query->where('nim_nip', $nimNip);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->orderByDesc('tahun')
            ->orderByDesc('created_at')
            ->get();

        if (!$riwayatPrestasi->contains('id', $prestasi->id)) {
            $riwayatPrestasi->prepend($prestasi);
        }

        return view('prestasi.detail-publik', compact(
            'prestasi', 'anggotaProfil', 'profil', 'riwayatPrestasi', 'nimNip', 'backUrl'
        ));
    }

    public function profilPesertaPublik(AnggotaPrestasi $anggota)
    {
        $anggota->load('sivitas.user', 'prestasi');
        $profil = $anggota->sivitas;
        $nimNip = trim((string) ($anggota->nim_nip ?: $profil?->user?->nim_nip));
        $nama = mb_strtolower(trim((string) ($anggota->nama ?: $profil?->nama)));

        $riwayatPrestasi = Prestasi::with([
            'kategori', 'tingkat', 'anggota.sivitas.user', 'bukti',
        ])
            ->where('status', 'disetujui')
            ->whereHas('anggota', function ($query) use ($profil, $nimNip, $nama) {
                if ($profil) {
                    $query->where('sivitas_id', $profil->id);
                } elseif ($nimNip !== '') {
                    $query->whereRaw('LOWER(TRIM(nim_nip)) = ?', [mb_strtolower($nimNip)]);
                } else {
                    $query->whereRaw('LOWER(TRIM(nama)) = ?', [$nama]);
                }
            })
            ->orderByDesc('tahun')
            ->orderByDesc('created_at')
            ->get();

        $prestasi = $riwayatPrestasi->first();

        if (! $prestasi) {
            $user = auth()->user();
            $fallbackPrestasi = $anggota->prestasi;
            $isAdmin = $user && in_array($user->role, ['admin', 'super_admin'], true);
            $isOwnerOrMember = $user && $fallbackPrestasi && (
                $fallbackPrestasi->anggota()->whereHas('sivitas', fn ($q) => $q->where('user_id', $user->id))->exists()
                || ($user->nim_nip && $fallbackPrestasi->anggota()->where('nim_nip', $user->nim_nip)->exists())
            );

            abort_unless($fallbackPrestasi && ($isAdmin || $isOwnerOrMember), 404);
            $prestasi = $fallbackPrestasi;
        }
        $anggotaProfil = $anggota;
        $nimNip = $anggota->nim_nip ?: $profil?->user?->nim_nip;
        $kembali = request()->query('kembali');
        $backUrl = is_string($kembali) && str_starts_with($kembali, '/') && !str_starts_with($kembali, '//') && !str_contains($kembali, '\\')
            ? url($kembali)
            : route('prestasi.publik');

        return view('prestasi.detail-publik', compact(
            'prestasi', 'anggotaProfil', 'profil', 'riwayatPrestasi', 'nimNip', 'backUrl'
        ));
    }
    public function detailSatuPrestasiPublik(Request $request, Prestasi $prestasi)
    {
        $user = $request->user();
        $isOwnerOrMember = $user && (
            $prestasi->anggota()->whereHas('sivitas', fn ($q) => $q->where('user_id', $user->id))->exists()
            || ($user->nim_nip && $prestasi->anggota()->where('nim_nip', $user->nim_nip)->exists())
        );
        $isAdmin = $user && in_array($user->role, ['admin', 'super_admin'], true);

        abort_unless($prestasi->status === 'disetujui' || $isAdmin || $isOwnerOrMember, 404);

        $prestasi->load([
            'kategori',
            'tingkat',
            'anggota.sivitas.user',
            'bukti',
            'verifikasi',
        ]);

        $kembali = $request->query('kembali');
        $backUrl = is_string($kembali)
            && str_starts_with($kembali, '/')
            && ! str_starts_with($kembali, '//')
            && ! str_contains($kembali, '\\')
                ? url($kembali)
                : route('prestasi.publik');

        return view('prestasi.detail-satu', compact('prestasi', 'backUrl'));
    }

    /*
    |--------------------------------------------------------------------------
    | DAFTAR PRESTASI
    |--------------------------------------------------------------------------
    */

    public function index()
    {
        $user = auth()->user();

        $query = Prestasi::with([
            'kategori',
            'tingkat',
            'anggota.sivitas.user',
            'bukti',
            'verifikasi',
        ])
            ->orderByDesc('created_at')
            ->orderByDesc('tahun');

        if ($user && in_array($user->role, ['admin', 'super_admin'], true)) {
            // Admin & Super Admin melihat semua prestasi, termasuk yang belum disetujui.
        } elseif ($user && $user->role === 'dosen') {
            // Dosen melihat seluruh status pengajuan yang diajukan oleh akunnya.
            $query->whereHas('anggota', function ($anggota) use ($user) {
                    $anggota->where('peran', 'pengaju')
                        ->whereHas('sivitas', function ($sivitasQuery) use ($user) {
                            $sivitasQuery->where('user_id', $user->id);
                        });
                });
        } elseif ($user && $user->role === 'mahasiswa') {
            // Mahasiswa melihat semua status pengajuan yang melibatkan profil atau nomor identitasnya.
            $query->whereHas('anggota', function ($anggotaQuery) use ($user) {
                $anggotaQuery->where(function ($sub) use ($user) {
                    $sub->whereHas('sivitas', function ($sivitasQuery) use ($user) {
                        $sivitasQuery->where('user_id', $user->id);
                    });
                    if ($user->nim_nip) {
                        $sub->orWhere('nim_nip', $user->nim_nip);
                    }
                });
            });
        } else {
            // Pengunjung umum dapat menjelajahi prestasi semua sivitas yang disetujui.
            $query->where('status', 'disetujui');
        }

        $prestasis = $query->get();

        // Filter anggota hanya pada daftar khusus mahasiswa atau dosen.
        if ($user && in_array($user->role, ['mahasiswa', 'dosen'], true)) {
            $roleSivitas = $user->role;

            $prestasis->each(function ($prestasi) use ($roleSivitas) {
                $anggotaSesuaiRole = $prestasi->anggota
                    ->filter(function ($anggota) use ($roleSivitas) {
                        if ($roleSivitas === 'mahasiswa' && $anggota->peran === 'anggota') {
                            return true;
                        }

                        return data_get($anggota, 'sivitas.user.role') === $roleSivitas;
                    })
                    ->values();

                $prestasi->setRelation('anggota', $anggotaSesuaiRole);
            });
        }

        $kategoriFilter = KategoriPrestasi::orderBy('nama_kategori')
            ->pluck('nama_kategori');

        $tingkatFilter = TingkatPrestasi::orderBy('nama_tingkat')
            ->pluck('nama_tingkat');

        $tahunFilter = Prestasi::query()
            ->whereNotNull('tahun')
            ->distinct()
            ->orderByDesc('tahun')
            ->pluck('tahun');

        return view('prestasi.index', compact(
            'prestasis',
            'kategoriFilter',
            'tingkatFilter',
            'tahunFilter'
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | TINGKAT KOMPETISI
    |--------------------------------------------------------------------------
    */

    public function tingkatKompetisi()
    {
        $tingkats = TingkatPrestasi::withCount([
            'prestasis as total_prestasi' => function ($query) {
                $query->where('status', 'disetujui');
            },
        ])
            ->orderBy('nama_tingkat')
            ->get();

        return view('prestasi.tingkat-index', compact('tingkats'));
    }

    public function detailTingkat(TingkatPrestasi $tingkat)
    {
        $prestasis = $tingkat->prestasis()
            ->with([
                'kategori',
                'tingkat',
                'anggota.sivitas.user',
                'bukti',
            ])
            ->where('status', 'disetujui')
            ->orderByDesc('tahun')
            ->orderByDesc('created_at')
            ->get();

        return view('prestasi.kelompok-katalog', [
            'prestasis' => $prestasis,
            'judul' => $tingkat->nama_tingkat,
            'deskripsi' => $tingkat->deskripsi
                ?: 'Daftar prestasi yang telah disetujui pada tingkat kompetisi ini.',
            'label' => 'TINGKAT KOMPETISI',
            'backRoute' => route('home'),
            'emptyMessage' => 'Belum ada prestasi yang disetujui pada tingkat ini.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | KELOMPOK KOMPETISI
    |--------------------------------------------------------------------------
    */

    public function kelompokKompetisi()
    {
        $kategoris = KategoriPrestasi::whereIn(
            'nama_kategori',
            ['Akademik', 'Non Akademik']
        )
            ->withCount([
                'prestasis as total_prestasi' => function ($query) {
                    $query->where('status', 'disetujui');
                },
            ])
            ->orderBy('nama_kategori')
            ->get();

        return view('prestasi.kelompok.index', compact('kategoris'));
    }

    public function detailKelompok(KategoriPrestasi $kategori)
    {
        $namaKategori = mb_strtolower(trim($kategori->nama_kategori));

        abort_unless(
            in_array(
                $namaKategori,
                ['akademik', 'non akademik'],
                true
            ),
            404
        );

        $prestasis = $kategori->prestasis()
            ->with([
                'kategori',
                'tingkat',
                'anggota.sivitas.user',
                'bukti',
            ])
            ->where('status', 'disetujui')
            ->orderByDesc('tahun')
            ->orderByDesc('created_at')
            ->get();

        return view('prestasi.kelompok-katalog', [
            'kategori' => $kategori,
            'prestasis' => $prestasis,
            'judul' => $kategori->nama_kategori,
            'deskripsi' => $kategori->deskripsi ?: 'Jelajahi pencapaian sivitas berdasarkan kelompok kompetisinya.',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DOSEN BERPRESTASI
    |--------------------------------------------------------------------------
    */

    public function dosenBerprestasi()
    {
        return $this->tampilkanDirektoriPeserta(
            'Dosen Berprestasi',
            'Jelajahi profil dosen dan riwayat pencapaian yang telah disetujui.',
            'dosen'
        );
    }

    public function mahasiswaBerprestasi()
    {
        return $this->tampilkanDirektoriPeserta(
            'Mahasiswa Berprestasi',
            'Jelajahi profil mahasiswa dan riwayat pencapaian yang telah disetujui.',
            'mahasiswa'
        );
    }
    /*
    |--------------------------------------------------------------------------
    | FORM PENGAJUAN PRESTASI
    |--------------------------------------------------------------------------
    */

    public function create()
    {
        $user = auth()->user();

        abort_unless(
            $user && in_array($user->role, ['mahasiswa', 'dosen'], true),
            403,
            'Hanya mahasiswa dan dosen yang dapat mengakses formulir pengajuan prestasi.'
        );

        $kategoris = KategoriPrestasi::orderBy('nama_kategori')
            ->get();

        $tingkats = TingkatPrestasi::orderBy('nama_tingkat')
            ->get();

        $submissionToken = (string) Str::uuid();

        return view('prestasi.create', compact(
            'kategoris',
            'tingkats',
            'submissionToken'
        ));
    }

    public function edit(Request $request, Prestasi $prestasi)
    {
        $user = $request->user();

        if (! $user || ! in_array($user->role, ['mahasiswa', 'dosen'], true)) {
            return redirect()->route('login')->with('error', 'Silakan masuk terlebih dahulu.');
        }

        if (! in_array($prestasi->status, ['ditolak', 'perlu_perbaikan'], true)) {
            return redirect()
                ->route('prestasi.publik.rincian', $prestasi->id)
                ->with('error', 'Pengajuan ini tidak sedang menunggu perbaikan.');
        }

        $isPengaju = $prestasi->anggota()
            ->where('peran', 'pengaju')
            ->where(function ($q) use ($user) {
                $q->whereHas('sivitas', fn ($sq) => $sq->where('user_id', $user->id));
                if ($user->nim_nip) {
                    $q->orWhere('nim_nip', $user->nim_nip);
                }
            })
            ->exists();

        if (! $isPengaju) {
            return redirect()
                ->route('prestasi.publik.rincian', $prestasi->id)
                ->with('error', 'Hanya ketua tim / pengaju utama yang berhak memperbaiki dan mengajukan kembali prestasi ini.');
        }

        $prestasi->load([
            'anggota.sivitas.user',
            'bukti',
            'verifikasi',
        ]);

        $kategoris = KategoriPrestasi::orderBy('nama_kategori')->get();
        $tingkats = TingkatPrestasi::orderBy('nama_tingkat')->get();
        $submissionToken = (string) Str::uuid();
        $catatanPerbaikan = $prestasi->verifikasi()
            ->orderByDesc('tanggal_verifikasi')
            ->value('catatan');

        return view('prestasi.create', compact(
            'kategoris',
            'tingkats',
            'submissionToken',
            'prestasi',
            'catatanPerbaikan'
        ));
    }

    public function update(Request $request, Prestasi $prestasi)
    {
        $user = $request->user();

        if (! $user || ! in_array($user->role, ['mahasiswa', 'dosen'], true)) {
            return redirect()->route('login')->with('error', 'Silakan masuk terlebih dahulu.');
        }

        if (! in_array($prestasi->status, ['ditolak', 'perlu_perbaikan'], true)) {
            return redirect()
                ->route('prestasi.publik.rincian', $prestasi->id)
                ->with('error', 'Pengajuan ini tidak sedang menunggu perbaikan.');
        }

        $isPengaju = $prestasi->anggota()
            ->where('peran', 'pengaju')
            ->where(function ($q) use ($user) {
                $q->whereHas('sivitas', fn ($sq) => $sq->where('user_id', $user->id));
                if ($user->nim_nip) {
                    $q->orWhere('nim_nip', $user->nim_nip);
                }
            })
            ->exists();

        if (! $isPengaju) {
            return redirect()
                ->route('prestasi.publik.rincian', $prestasi->id)
                ->with('error', 'Hanya ketua tim / pengaju utama yang berhak memperbaiki dan mengajukan kembali prestasi ini.');
        }

        $request->merge(['editing_prestasi_id' => $prestasi->id]);

        return $this->store($request);
    }

    private function authorizeResubmission($user, Prestasi $prestasi): void
    {
        abort_unless(
            $user && in_array($user->role, ['mahasiswa', 'dosen'], true),
            403,
            'Hanya pengaju yang dapat memperbaiki prestasi.'
        );

        abort_unless(
            in_array($prestasi->status, ['ditolak', 'perlu_perbaikan'], true),
            403,
            'Pengajuan ini tidak sedang menunggu perbaikan.'
        );

        $ownerQuery = $prestasi->anggota()
            ->where('peran', 'pengaju')
            ->where(function ($q) use ($user) {
                $q->whereHas('sivitas', fn ($query) => $query->where('user_id', $user->id));
                if ($user->nim_nip) {
                    $q->orWhere('nim_nip', $user->nim_nip);
                }
            });

        abort_unless(
            $ownerQuery->exists(),
            403,
            'Anda tidak berhak memperbaiki pengajuan ini.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | SIMPAN PENGAJUAN PRESTASI
    |--------------------------------------------------------------------------
    */

    public function store(Request $request)
    {
        $user = $request->user();

        abort_unless(
            $user && in_array($user->role, ['mahasiswa', 'dosen'], true),
            403,
            'Hanya mahasiswa dan dosen yang dapat mengajukan prestasi.'
        );

        $prestasi = null;
        if ($request->filled('editing_prestasi_id')) {
            $prestasi = Prestasi::with('bukti')->findOrFail(
                $request->input('editing_prestasi_id')
            );
            $this->authorizeResubmission($user, $prestasi);
        }

        $sivitas = Sivitas::where('user_id', $user->id)->first();

        if (! $sivitas) {
            return back()
                ->withErrors([
                    'pengajuan' => 'Profil sivitas belum terhubung dengan akun ini.',
                ])
                ->withInput();
        }

        $validated = $request->validate([
            'submission_token' => [
                'required',
                'uuid',
            ],

            'kategori_id' => [
                'required',
                'exists:kategori_prestasis,id',
            ],

            'tingkat_id' => [
                'required',
                'exists:tingkat_prestasis,id',
            ],

            'nama_prestasi' => [
                'required',
                'string',
                'max:255',
            ],

            'jenis_prestasi' => [
                'required',
                'in:individu,tim',
            ],

            'peringkat' => [
                'nullable',
                'string',
                'max:100',
            ],

            'tahun' => [
                'required',
                'integer',
                'min:2000',
                'max:2100',
            ],

            'penyelenggara' => [
                'required',
                'string',
                'max:255',
            ],

            'deskripsi' => [
                'nullable',
                'string',
                'max:5000',
            ],

            'anggota_tim' => [
                'exclude_unless:jenis_prestasi,tim',
                'required',
                'array',
                'min:1',
            ],

            'anggota_tim.*.nama' => [
                'required',
                'string',
                'max:255',
            ],

            'anggota_tim.*.nim' => [
                'required',
                'string',
                'max:50',
                'distinct',
            ],

            'dosen_pembimbing_nama' => [
                'nullable',
                'required_with:dosen_pembimbing_nip',
                'string',
                'max:255',
            ],

            'dosen_pembimbing_nip' => [
                'nullable',
                'required_with:dosen_pembimbing_nama',
                'string',
                'max:50',
            ],

            'bukti_sertifikat' => [
                $prestasi ? 'nullable' : 'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:2048',
            ],

            'bukti_dokumentasi' => [
                $prestasi ? 'nullable' : 'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:2048',
            ],

            'bukti_sk' => [
                'nullable',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:2048',
            ],
        ], [
            'submission_token.required' => 'Token pengajuan tidak valid. Silakan muat ulang halaman formulir.',
            'kategori_id.required' => 'Kategori prestasi wajib dipilih.',
            'kategori_id.exists' => 'Kategori prestasi yang dipilih tidak ditemukan dalam sistem.',
            'tingkat_id.required' => 'Tingkat prestasi wajib dipilih.',
            'tingkat_id.exists' => 'Tingkat prestasi yang dipilih tidak ditemukan dalam sistem.',
            'nama_prestasi.required' => 'Nama prestasi / judul kejuaraan wajib diisi.',
            'nama_prestasi.max' => 'Nama prestasi maksimal 255 karakter.',
            'jenis_prestasi.required' => 'Jenis kepesertaan (individu atau tim) wajib dipilih.',
            'peringkat.max' => 'Capaian / juara / peringkat maksimal 100 karakter.',
            'tahun.required' => 'Tahun perolehan prestasi wajib diisi.',
            'tahun.integer' => 'Tahun perolehan harus berupa angka tahun yang valid.',
            'tahun.min' => 'Tahun perolehan minimal tahun 2000.',
            'tahun.max' => 'Tahun perolehan tidak boleh melebihi tahun 2100.',
            'penyelenggara.required' => 'Instansi / nama penyelenggara wajib diisi.',
            'penyelenggara.max' => 'Nama penyelenggara maksimal 255 karakter.',
            'deskripsi.max' => 'Deskripsi prestasi maksimal 5000 karakter.',
            'anggota_tim.required' => 'Untuk jenis prestasi tim/kelompok, minimal masukkan 1 anggota tim.',
            'anggota_tim.min' => 'Untuk jenis prestasi tim/kelompok, minimal masukkan 1 anggota tim.',
            'anggota_tim.*.nama.required' => 'Nama lengkap setiap anggota tim wajib diisi.',
            'anggota_tim.*.nim.required' => 'NIM setiap anggota tim wajib diisi.',
            'anggota_tim.*.nim.distinct' => 'Terdapat duplikasi NIM pada daftar anggota tim yang dimasukkan.',
            'dosen_pembimbing_nama.required_with' => 'Nama dosen pembimbing wajib diisi jika NIP dosen diisi.',
            'dosen_pembimbing_nip.required_with' => 'NIP dosen pembimbing wajib diisi jika nama dosen diisi.',
            'bukti_sertifikat.required' => 'Berkas sertifikat penghargaan wajib diunggah.',
            'bukti_sertifikat.file' => 'Berkas sertifikat harus berupa file dokumen/gambar yang valid.',
            'bukti_sertifikat.mimes' => 'Berkas sertifikat harus berformat PDF, JPG, JPEG, atau PNG.',
            'bukti_sertifikat.max' => 'Ukuran berkas sertifikat melebihi batas maksimal (maksimal 2 MB).',
            'bukti_dokumentasi.required' => 'Berkas foto dokumentasi kegiatan / penyerahan piala wajib diunggah.',
            'bukti_dokumentasi.file' => 'Berkas dokumentasi harus berupa file yang valid.',
            'bukti_dokumentasi.mimes' => 'Berkas foto dokumentasi harus berformat PDF, JPG, JPEG, atau PNG.',
            'bukti_dokumentasi.max' => 'Ukuran berkas foto dokumentasi melebihi batas maksimal (maksimal 2 MB).',
            'bukti_sk.file' => 'Berkas SK tugas / surat tugas harus berupa file yang valid.',
            'bukti_sk.mimes' => 'Berkas SK tugas harus berformat PDF, JPG, JPEG, atau PNG.',
            'bukti_sk.max' => 'Ukuran berkas SK tugas melebihi batas maksimal (maksimal 2 MB).',
        ]);

        if ($prestasi) {
            foreach ([
                'bukti_sertifikat' => 'Sertifikat',
                'bukti_dokumentasi' => 'Dokumentasi',
            ] as $field => $jenis) {
                $buktiTersimpan = $prestasi->bukti
                    ->contains(fn ($bukti) => $bukti->jenis_bukti === $jenis);

                if (! $request->hasFile($field) && ! $buktiTersimpan) {
                    return back()
                        ->withErrors([$field => "Unggah {$jenis} untuk melengkapi pengajuan."])
                        ->withInput();
                }
            }
        }

        /*
         * VALIDASI AWAL ANGGOTA TIM (Penulisan DB dilakukan atomik di dalam DB::transaction)
         */

        $anggotaTimInput = [];

        if ($validated['jenis_prestasi'] === 'tim') {
            foreach ($validated['anggota_tim'] as $index => $anggota) {
                $nim = trim($anggota['nim']);
                $nama = trim($anggota['nama']);

                if ($nim === trim((string) $user->nim_nip)) {
                    return back()
                        ->withErrors([
                            "anggota_tim.$index.nim" =>
                                'NIM pengaju tidak perlu dimasukkan kembali sebagai anggota tambahan.',
                        ])
                        ->withInput();
                }

                $anggotaTimInput[] = [
                    'nama' => $nama,
                    'nim_nip' => $nim,
                ];
            }
        }

        /*
         * Simpan dosen pembimbing sebagai snapshot pengajuan.
         * Validasi terhadap data resmi dapat dihubungkan ke API kampus nanti;
         * dosen pembimbing tidak diwajibkan memiliki akun SIPRESKA.
         */
        $dosenPembimbing = null;

        if (! empty($validated['dosen_pembimbing_nip'])) {
            $dosenPembimbing = [
                'nama' => trim($validated['dosen_pembimbing_nama']),
                'nim_nip' => trim($validated['dosen_pembimbing_nip']),
            ];
        }

        /*
         * PENCEGAHAN PENGIRIMAN ULANG
         */

        $cacheKey = 'sipreska:prestasi-submit:'
            . $user->id . ':'
            . $validated['submission_token'];

        if (! Cache::add($cacheKey, true, now()->addMinutes(15))) {
            return back()
                ->withErrors([
                    'pengajuan' =>
                        'Formulir ini sudah pernah dikirim. Silakan periksa daftar prestasimu.',
                ]);
        }

        $buktiFiles = [
            'bukti_sk' => 'SK Tugas',
            'bukti_sertifikat' => 'Sertifikat',
            'bukti_dokumentasi' => 'Dokumentasi',
        ];

        $uploadedPaths = [];
        $replacedPaths = [];
        $isResubmission = $prestasi !== null;

        try {
            DB::transaction(function () use (
                $request,
                $user,
                $validated,
                $prestasi,
                $sivitas,
                $anggotaTimInput,
                $dosenPembimbing,
                $buktiFiles,
                &$uploadedPaths,
                &$replacedPaths
            ) {
                $dataPrestasi = [
                    'kategori_id' => $validated['kategori_id'],
                    'tingkat_id' => $validated['tingkat_id'],
                    'nama_prestasi' => $validated['nama_prestasi'],
                    'jenis_prestasi' => $validated['jenis_prestasi'],
                    'peringkat' => $validated['peringkat'] ?? null,
                    'tahun' => $validated['tahun'],
                    'penyelenggara' => $validated['penyelenggara'],
                    'deskripsi' => $validated['deskripsi'] ?? null,
                    'status' => 'menunggu_verifikasi',
                ];

                if ($prestasi) {
                    $prestasi->update($dataPrestasi);
                    $prestasi->anggota()
                        ->whereIn('peran', ['anggota', 'dosen_pembimbing'])
                        ->delete();
                } else {
                    $prestasi = Prestasi::create($dataPrestasi);

                    // Simpan pengaju utama.
                    $prestasi->anggota()->create([
                        'sivitas_id' => $sivitas->id,
                        'nama' => $sivitas->nama,
                        'nim_nip' => $user->nim_nip ?? $sivitas->nim,
                        'peran' => 'pengaju',
                        'keterangan' => 'Pengaju prestasi',
                    ]);
                }

                // Cocokkan atau buat profil sivitas anggota tim secara atomik berdasarkan NIM (bukan nama).
                foreach ($anggotaTimInput as $anggota) {
                    $nim = $anggota['nim_nip'];
                    $nama = $anggota['nama'];

                    $userAnggota = \App\Models\User::where('nim_nip', $nim)->first();

                    $profilAnggota = null;
                    if ($userAnggota) {
                        $profilAnggota = Sivitas::where('user_id', $userAnggota->id)->first();
                    }
                    if (! $profilAnggota) {
                        $profilAnggota = Sivitas::where('nim', $nim)->first();
                    }

                    if (! $profilAnggota) {
                        $profilAnggota = Sivitas::create([
                            'user_id' => $userAnggota?->id,
                            'nim' => $nim,
                            'nama' => $nama,
                            'jenis_sivitas' => $userAnggota?->role === 'dosen' ? 'dosen' : 'mahasiswa',
                            'program_studi' => $sivitas->program_studi ?: 'Belum diisi',
                            'fakultas' => $sivitas->fakultas ?: 'Belum diisi',
                            'status' => 'aktif',
                        ]);
                    } else {
                        $updates = [];
                        if ($userAnggota && ! $profilAnggota->user_id) {
                            $updates['user_id'] = $userAnggota->id;
                        }
                        if (! $profilAnggota->nim && $nim) {
                            $updates['nim'] = $nim;
                        }
                        if (! empty($updates)) {
                            $profilAnggota->update($updates);
                        }
                    }

                    $prestasi->anggota()->create([
                        'sivitas_id' => $profilAnggota->id,
                        'nama' => $profilAnggota->nama ?: $nama,
                        'nim_nip' => $nim,
                        'peran' => 'anggota',
                        'keterangan' => 'Anggota tim',
                    ]);
                }

                // Simpan identitas dosen pembimbing tanpa mengharuskan akun SIPRESKA.
                if ($dosenPembimbing) {
                    $prestasi->anggota()->create([
                        'sivitas_id' => null,
                        'nama' => $dosenPembimbing['nama'],
                        'nim_nip' => $dosenPembimbing['nim_nip'],
                        'peran' => 'dosen_pembimbing',
                        'keterangan' => 'Dosen pembimbing',
                    ]);
                }

                // Simpan lampiran bukti.
                foreach ($buktiFiles as $field => $jenis) {
                    if (! $request->hasFile($field)) {
                        continue;
                    }

                    $file = $request->file($field);

                    $path = $file->store(
                        'bukti-prestasi',
                        'public'
                    );

                    $uploadedPaths[] = $path;

                    $buktiLamaQuery = $prestasi->bukti();
                    if ($jenis === 'SK Tugas') {
                        $buktiLamaQuery->whereIn('jenis_bukti', [
                            'SK Tugas',
                            'Surat Keputusan (SK)',
                        ]);
                    } else {
                        $buktiLamaQuery->where('jenis_bukti', $jenis);
                    }
                    $buktiLama = $buktiLamaQuery->first();

                    if ($buktiLama) {
                        $replacedPaths[] = $buktiLama->file_path;
                        $buktiLama->update([
                            'jenis_bukti' => $jenis,
                            'nama_file' => $file->getClientOriginalName(),
                            'file_path' => $path,
                        ]);
                    } else {
                        $prestasi->bukti()->create([
                            'jenis_bukti' => $jenis,
                            'nama_file' => $file->getClientOriginalName(),
                            'file_path' => $path,
                        ]);
                    }
                }
            });

            foreach ($replacedPaths as $path) {
                Storage::disk('public')->delete($path);
            }
        } catch (\Throwable $exception) {
            foreach ($uploadedPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            Cache::forget($cacheKey);

            report($exception);

            $pesanSpesifik = 'Pengajuan belum berhasil disimpan. Silakan periksa kembali data isian formulir Anda.';
            if (config('app.debug') || auth()->user()?->role === 'super_admin') {
                $pesanSpesifik .= ' (Detail: ' . $exception->getMessage() . ')';
            }

            return back()
                ->withErrors([
                    'pengajuan' => $pesanSpesifik,
                ])
                ->withInput();
        }

        return redirect()
            ->route($user->role === 'dosen'
                ? 'dosen.prestasi.index'
                : 'prestasi')
            ->with('success', $isResubmission
                ? 'Perbaikan berhasil dikirim ulang dan menunggu verifikasi admin.'
                : 'Pengajuan prestasi berhasil dikirim dan menunggu verifikasi admin.');
    }
}
