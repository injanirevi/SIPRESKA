<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\PrestasiController;
use App\Http\Controllers\VerifikasiController;
use App\Http\Controllers\AdminExportController;
use App\Http\Controllers\SuperAdminController;
use App\Models\Prestasi;
use App\Models\User;
use App\Models\Sivitas;
use App\Models\TingkatPrestasi;
use App\Models\KategoriPrestasi;

/*
|--------------------------------------------------------------------------
| PUBLIC - LANDING PAGE
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    // Statistik & grafik publik dihitung di level SQL dan di-cache 5 menit sebagai plain array
    // (aman untuk Laravel 13 serializable_classes=false, otomatis di-reset saat admin memverifikasi).
    $landingStats = Cache::remember('sipreska:landing_stats:v2', 300, function () {
        $totalPrestasi = Prestasi::where('status', 'disetujui')->count();

        $totalPrestasiMahasiswa = Prestasi::where('status', 'disetujui')
            ->whereHas('anggota.sivitas.user', fn ($q) => $q->where('role', 'mahasiswa'))
            ->count();

        $totalPrestasiDosen = Prestasi::where('status', 'disetujui')
            ->whereHas('anggota.sivitas.user', fn ($q) => $q->where('role', 'dosen'))
            ->count();

        $urutanTingkat = [
            'internasional' => 0,
            'nasional' => 1,
            'universitas' => 2,
            'regional/lokal' => 3,
            'regional' => 3,
        ];

        $tingkatMap = TingkatPrestasi::all()->keyBy('id');
        $statistikTingkat = Prestasi::query()
            ->where('status', 'disetujui')
            ->selectRaw('tingkat_id, COUNT(*) as total')
            ->groupBy('tingkat_id')
            ->get()
            ->map(function ($row) use ($tingkatMap) {
                $tingkatId = $row->tingkat_id ? (int) $row->tingkat_id : null;
                $tingkat = $tingkatId ? $tingkatMap->get($tingkatId) : null;

                return [
                    'id' => $tingkatId,
                    'nama' => $tingkat?->nama_tingkat ?: 'Belum ditentukan',
                    'total' => (int) $row->total,
                ];
            })
            ->sortBy(fn ($item) => $urutanTingkat[mb_strtolower(trim($item['nama']))] ?? 4)
            ->values()
            ->all();

        $kategoriKompetisi = KategoriPrestasi::whereIn('nama_kategori', ['Akademik', 'Non Akademik'])
            ->withCount(['prestasis as total_prestasi' => fn ($query) => $query->where('status', 'disetujui')])
            ->orderBy('nama_kategori')
            ->get()
            ->map(fn ($k) => [
                'id' => (int) $k->id,
                'nama_kategori' => $k->nama_kategori,
                'deskripsi' => $k->deskripsi,
                'total_prestasi' => (int) $k->total_prestasi,
            ])
            ->values()
            ->all();

        $trenPrestasi = Prestasi::query()
            ->where('status', 'disetujui')
            ->whereNotNull('tahun')
            ->where('tahun', '!=', '')
            ->selectRaw('tahun, COUNT(*) as total')
            ->groupBy('tahun')
            ->orderBy('tahun')
            ->get()
            ->map(fn ($row) => [
                'tahun' => $row->tahun,
                'total' => (int) $row->total,
            ])
            ->values()
            ->all();

        $jumlahMaksimalPrestasi = max(
            1,
            (int) (collect($trenPrestasi)->max('total') ?? 0)
        );

        return compact(
            'totalPrestasi',
            'totalPrestasiMahasiswa',
            'totalPrestasiDosen',
            'statistikTingkat',
            'kategoriKompetisi',
            'trenPrestasi',
            'jumlahMaksimalPrestasi'
        );
    });

    $statistikTingkat = collect($landingStats['statistikTingkat']);
    $trenPrestasi = collect($landingStats['trenPrestasi']);
    $kategoriKompetisi = collect($landingStats['kategoriKompetisi'])->map(function (array $row) {
        $model = new KategoriPrestasi();
        $model->forceFill($row);
        $model->exists = true;
        return $model;
    });

    // Kartu prestasi publik hanya menarik maksimal 6 baris langsung dari SQL (tidak memuat seluruh tabel ke RAM).
    $cardRelations = ['kategori', 'tingkat', 'anggota.sivitas.user', 'bukti'];

    $prestasiUnggulan = Prestasi::with($cardRelations)
        ->where('status', 'disetujui')
        ->orderByDesc('tahun')
        ->orderByDesc('created_at')
        ->take(6)
        ->get();

    $prestasiDosen = Prestasi::with($cardRelations)
        ->where('status', 'disetujui')
        ->whereHas('anggota.sivitas.user', fn ($q) => $q->where('role', 'dosen'))
        ->orderByDesc('tahun')
        ->orderByDesc('created_at')
        ->take(6)
        ->get();

    $prestasiMahasiswa = Prestasi::with($cardRelations)
        ->where('status', 'disetujui')
        ->whereHas('anggota.sivitas.user', fn ($q) => $q->where('role', 'mahasiswa'))
        ->orderByDesc('tahun')
        ->orderByDesc('created_at')
        ->take(6)
        ->get();

    return view('landing', [
        'totalPrestasi' => $landingStats['totalPrestasi'],
        'totalPrestasiMahasiswa' => $landingStats['totalPrestasiMahasiswa'],
        'totalPrestasiDosen' => $landingStats['totalPrestasiDosen'],
        'jumlahMaksimalPrestasi' => $landingStats['jumlahMaksimalPrestasi'],
        'statistikTingkat' => $statistikTingkat,
        'kategoriKompetisi' => $kategoriKompetisi,
        'trenPrestasi' => $trenPrestasi,
        'prestasiUnggulan' => $prestasiUnggulan,
        'prestasiDosen' => $prestasiDosen,
        'prestasiMahasiswa' => $prestasiMahasiswa,
    ]);

})->name('home');


/*
|--------------------------------------------------------------------------
| DAFTAR PRESTASI PUBLIK
|--------------------------------------------------------------------------
*/

Route::get('/prestasi', [
    PrestasiController::class,
    'index',
])->name('prestasi');

Route::get('/katalog-prestasi', [
    PrestasiController::class,
    'katalogPublik',
])->name('prestasi.publik');

Route::get('/katalog-prestasi/{prestasi}', [
    PrestasiController::class,
    'detailPublik',
])->name('prestasi.publik.detail');

Route::get('/profil-sivitas/{anggota}', [
    PrestasiController::class,
    'profilPesertaPublik',
])->name('prestasi.peserta.profil');
Route::get('/detail-prestasi/{prestasi}', [
    PrestasiController::class,
    'detailSatuPrestasiPublik',
])->name('prestasi.publik.rincian');


/*
|--------------------------------------------------------------------------
| ROUTE KHUSUS DOSEN
|--------------------------------------------------------------------------
| Dosen memiliki URL tersendiri untuk daftar dan pengajuan prestasi.
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    // Katalog prestasi mahasiswa disetujui, sama seperti halaman mahasiswa.
    Route::get('/dosen/daftar-prestasi', function () {
        abort_unless(
            auth()->user()->role === 'dosen',
            403,
            'Halaman ini hanya dapat diakses oleh dosen.'
        );

        return app(PrestasiController::class)->index();

    })->name('dosen.prestasi.index');


    // Form pengajuan khusus Dosen.
    Route::get('/dosen/pengajuan-prestasi', function () {
        abort_unless(
            auth()->user()->role === 'dosen',
            403,
            'Halaman ini hanya dapat diakses oleh dosen.'
        );

        return app(PrestasiController::class)->create();

    })->name('dosen.prestasi.create');

});


/*
|--------------------------------------------------------------------------
| TINGKAT KOMPETISI
|--------------------------------------------------------------------------
*/

Route::get('/tingkat-kompetisi', [
    PrestasiController::class,
    'tingkatKompetisi',
])->name('tingkat-kompetisi');

Route::get('/tingkat-kompetisi/{tingkat}', [
    PrestasiController::class,
    'detailTingkat',
])->name('tingkat-kompetisi.detail');


/*
|--------------------------------------------------------------------------
| KELOMPOK KOMPETISI
|--------------------------------------------------------------------------
*/

Route::get('/kelompok-kompetisi', [
    PrestasiController::class,
    'kelompokKompetisi',
])->name('kelompok-kompetisi');

Route::get('/kelompok-kompetisi/{kategori}', [
    PrestasiController::class,
    'detailKelompok',
])->name('kelompok-kompetisi.detail');


/*
|--------------------------------------------------------------------------
| PRESTASI SIVITAS
|--------------------------------------------------------------------------
*/

Route::get('/dosen-berprestasi', [
    PrestasiController::class,
    'dosenBerprestasi',
])->name('dosen-berprestasi');

Route::get('/mahasiswa-berprestasi', [
    PrestasiController::class,
    'mahasiswaBerprestasi',
])->name('mahasiswa-berprestasi');

Route::get('/ranking', function () {
    $rankingData = Cache::remember('sipreska:ranking_data:v2', 300, function () {
        $prestasiDisetujui = Prestasi::with([
            'tingkat',
            'kategori',
            'anggota.sivitas.user',
        ])
            ->where('status', 'disetujui')
            ->get();

        $jumlahPrestasiFakultas = [];
        $jumlahPrestasiProgramStudi = [];
        $kembaliUrl = urlencode(route('ranking'));

        foreach ($prestasiDisetujui as $prestasi) {
            $fakultasPadaPrestasi = [];
            $programStudiPadaPrestasi = [];

            foreach ($prestasi->anggota as $anggota) {
                $role = data_get($anggota, 'sivitas.user.role');
                $sivitas = $anggota->sivitas;

                if (! $sivitas || ! (
                    $role === 'mahasiswa'
                    || ($role === null && $anggota->peran === 'anggota')
                )) {
                    continue;
                }

                $fakultas = trim((string) $sivitas->fakultas);
                $programStudi = trim((string) $sivitas->program_studi);
                $fakultasValid = $fakultas !== '' && mb_strtolower($fakultas) !== 'belum diisi';
                $programStudiValid = $programStudi !== '' && mb_strtolower($programStudi) !== 'belum diisi';

                if ($fakultasValid) {
                    $fakultasPadaPrestasi[mb_strtolower($fakultas)] = $fakultas;
                }

                if ($fakultasValid && $programStudiValid) {
                    $key = mb_strtolower($fakultas . '|' . $programStudi);
                    $programStudiPadaPrestasi[$key] = [
                        'nama' => $programStudi,
                        'fakultas' => $fakultas,
                    ];
                }
            }

            $prestasiItem = [
                'id' => $prestasi->id,
                'nama_prestasi' => $prestasi->nama_prestasi,
                'peringkat' => $prestasi->peringkat ?: 'Tidak dicantumkan',
                'tingkat' => $prestasi->tingkat?->nama_tingkat ?? 'Umum',
                'kategori' => $prestasi->kategori?->nama_kategori ?? 'Umum',
                'tahun' => $prestasi->tahun ?: '—',
                'penyelenggara' => $prestasi->penyelenggara ?: '—',
                'peserta' => $prestasi->anggota->map(fn ($a) => $a->nama ?? $a->sivitas?->nama)->filter()->unique()->values()->join(', '),
                'url' => route('prestasi.publik.rincian', $prestasi->id) . '?kembali=' . $kembaliUrl,
            ];

            foreach ($fakultasPadaPrestasi as $key => $namaFakultas) {
                $jumlahPrestasiFakultas[$key] ??= [
                    'nama' => $namaFakultas,
                    'total' => 0,
                    'prestasi' => [],
                ];
                $jumlahPrestasiFakultas[$key]['total']++;
                $jumlahPrestasiFakultas[$key]['prestasi'][] = $prestasiItem;
            }

            foreach ($programStudiPadaPrestasi as $key => $programStudi) {
                $jumlahPrestasiProgramStudi[$key] ??= [
                    'nama' => $programStudi['nama'],
                    'fakultas' => $programStudi['fakultas'],
                    'total' => 0,
                    'prestasi' => [],
                ];
                $jumlahPrestasiProgramStudi[$key]['total']++;
                $jumlahPrestasiProgramStudi[$key]['prestasi'][] = $prestasiItem;
            }
        }

        return [
            'rankingFakultas' => collect(array_values($jumlahPrestasiFakultas))
                ->sort(fn ($a, $b) => ($b['total'] <=> $a['total']) ?: strcasecmp($a['nama'], $b['nama']))
                ->values()
                ->all(),
            'rankingProgramStudi' => collect(array_values($jumlahPrestasiProgramStudi))
                ->sort(fn ($a, $b) => ($b['total'] <=> $a['total']) ?: strcasecmp($a['nama'], $b['nama']))
                ->values()
                ->all(),
        ];
    });

    $rankingFakultas = collect($rankingData['rankingFakultas']);
    $rankingProgramStudi = collect($rankingData['rankingProgramStudi']);

    $kataKunci = trim((string) request('q', ''));

    if ($kataKunci !== '') {
        $cari = mb_strtolower($kataKunci);
        $rankingFakultas = $rankingFakultas->filter(
            fn ($item) => str_contains(mb_strtolower($item['nama']), $cari)
        )->values();
        $rankingProgramStudi = $rankingProgramStudi->filter(
            fn ($item) => str_contains(mb_strtolower($item['nama'] . ' ' . $item['fakultas']), $cari)
        )->values();
    }

    return view('ranking', compact('rankingFakultas', 'rankingProgramStudi', 'kataKunci'));
})->name('ranking');


/*
|--------------------------------------------------------------------------
| TENTANG
|--------------------------------------------------------------------------
*/

Route::get('/tentang', function () {
    return view('tentang');
})->name('tentang');


/*
|--------------------------------------------------------------------------
| PANDUAN PENGGUNAAN
|--------------------------------------------------------------------------
*/

Route::view('/panduan', 'panduan')->name('panduan');


/*
|--------------------------------------------------------------------------
| LOGIN DAN LOGOUT
|--------------------------------------------------------------------------
*/

Route::get('/captcha', [
    AuthController::class,
    'captcha',
])->middleware('throttle:30,1')->name('captcha');

Route::get('/login', [
    AuthController::class,
    'showLogin',
])->middleware('guest')->name('login');

Route::post('/login', [
    AuthController::class,
    'login',
])->middleware(['guest', 'throttle:15,1'])->name('login.process');

Route::post('/logout', [
    AuthController::class,
    'logout',
])->middleware('auth')->name('logout');


/*
|--------------------------------------------------------------------------
| DASHBOARD SESUAI ROLE
|--------------------------------------------------------------------------
*/

Route::get('/dashboard', function () {

    $user = auth()->user();

    /*
    |--------------------------------------------------------------------------
    | DASHBOARD MAHASISWA
    |--------------------------------------------------------------------------
    */

    if ($user->role === 'mahasiswa') {

        $prestasiMahasiswa = Prestasi::whereHas(
            'anggota',
            function ($query) use ($user) {
                $query->where(function ($sub) use ($user) {
                    $sub->whereHas('sivitas', function ($sivitasQuery) use ($user) {
                        $sivitasQuery->where('user_id', $user->id);
                    });
                    if ($user->nim_nip) {
                        $sub->orWhere('nim_nip', $user->nim_nip);
                    }
                });
            }
        );

        // 1 query GROUP BY menggantikan 4 query COUNT terpisah
        $statusCounts = (clone $prestasiMahasiswa)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $prestasiTerbaru = (clone $prestasiMahasiswa)
            ->with([
                'kategori',
                'tingkat',
                'anggota.sivitas.user',
                'bukti',
                'verifikasi',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(5)
            ->get();

        return view('dashboard.mahasiswa', [
            'totalPrestasiMahasiswa' => (int) $statusCounts->sum(),
            'pengajuanMenunggu' => (int) ($statusCounts['menunggu_verifikasi'] ?? 0),
            'prestasiDisetujui' => (int) ($statusCounts['disetujui'] ?? 0),
            'prestasiDitolak' => (int) ($statusCounts['ditolak'] ?? 0),
            'prestasiTerbaru' => $prestasiTerbaru,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DASHBOARD DOSEN
    |--------------------------------------------------------------------------
    */

    if ($user->role === 'dosen') {

        $prestasiDosen = Prestasi::whereHas(
            'anggota',
            function ($query) use ($user) {
                $query->where('peran', 'pengaju')
                    ->whereHas(
                        'sivitas',
                        function ($sivitasQuery) use ($user) {
                            $sivitasQuery->where('user_id', $user->id);
                        }
                    );
            }
        );

        // 1 query GROUP BY menggantikan 4 query COUNT terpisah
        $statusCounts = (clone $prestasiDosen)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $totalPrestasi = (int) $statusCounts->sum();
        $menungguVerifikasi = (int) ($statusCounts['menunggu_verifikasi'] ?? 0);
        $prestasiDisetujui = (int) ($statusCounts['disetujui'] ?? 0);
        $prestasiDitolak = (int) ($statusCounts['ditolak'] ?? 0);

        $prestasiTerbaru = (clone $prestasiDosen)
            ->with([
                'kategori',
                'tingkat',
                'anggota.sivitas.user',
                'bukti',
                'verifikasi',
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->take(5)
            ->get();

        return view('dashboard.dosen', [
            'totalPrestasi' => $totalPrestasi,
            'menungguVerifikasi' => $menungguVerifikasi,
            'prestasiDisetujui' => $prestasiDisetujui,
            'prestasiDitolak' => $prestasiDitolak,
            'prestasiTerbaru' => $prestasiTerbaru,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | DASHBOARD ADMIN
    |--------------------------------------------------------------------------
    */

    if (in_array($user->role, ['admin', 'super_admin'], true)) {

        $trenPrestasi = Prestasi::query()
            ->where('status', 'disetujui')
            ->whereNotNull('tahun')
            ->select('tahun')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('tahun')
            ->orderBy('tahun')
            ->get();

        $distribusiTingkatRaw = TingkatPrestasi::query()
            ->withCount(['prestasis as total' => function ($query) {
                $query->where('status', 'disetujui');
            }])
            ->get();

        $totalPrestasiDisetujuiTingkat = (int) $distribusiTingkatRaw->sum('total');

        if ($totalPrestasiDisetujuiTingkat === 0) {
            $distribusiTingkatRaw = TingkatPrestasi::query()
                ->withCount(['prestasis as total'])
                ->get();
            $totalPrestasiDisetujuiTingkat = (int) $distribusiTingkatRaw->sum('total');
        }

        $warnaPaletTingkat = ['#5B3A8E', '#C9A227', '#27834A', '#3A7BD5', '#E67E22', '#8E44AD', '#34495E'];

        $distribusiTingkat = $distribusiTingkatRaw
            ->filter(fn ($item) => (int) $item->total > 0)
            ->sortByDesc('total')
            ->values()
            ->map(function ($item, $index) use ($warnaPaletTingkat, $totalPrestasiDisetujuiTingkat) {
                $persen = $totalPrestasiDisetujuiTingkat > 0
                    ? round(($item->total / $totalPrestasiDisetujuiTingkat) * 100, 1)
                    : 0;
                $warna = $warnaPaletTingkat[$index % count($warnaPaletTingkat)];
                return [
                    'nama' => $item->nama_tingkat,
                    'total' => (int) $item->total,
                    'persen' => $persen,
                    'warna' => $warna,
                ];
            });

        $jumlahMaksimalPrestasi = max(
            1,
            (int) ($trenPrestasi->max('total') ?? 0)
        );

        // 1 query GROUP BY menggantikan 2 query COUNT role user terpisah
        $userRoleCounts = User::query()
            ->whereIn('role', ['mahasiswa', 'dosen'])
            ->selectRaw('role, COUNT(*) as total')
            ->groupBy('role')
            ->pluck('total', 'role');

        // 1 query GROUP BY menggantikan 5 query COUNT status prestasi terpisah
        $prestasiStatusCounts = Prestasi::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return view('dashboard.admin', [
            'totalMahasiswa' => (int) ($userRoleCounts['mahasiswa'] ?? 0),
            'totalDosen' => (int) ($userRoleCounts['dosen'] ?? 0),
            'totalPrestasi' => (int) $prestasiStatusCounts->sum(),
            'pengajuanHariIni' => Prestasi::whereDate('created_at', today())->count(),

            'totalMenunggu' => (int) ($prestasiStatusCounts['menunggu_verifikasi'] ?? 0),
            'totalDisetujui' => (int) ($prestasiStatusCounts['disetujui'] ?? 0),
            'totalPerluPerbaikan' => (int) ($prestasiStatusCounts['perlu_perbaikan'] ?? 0),
            'totalDitolak' => (int) ($prestasiStatusCounts['ditolak'] ?? 0),

            'trenPrestasi' => $trenPrestasi,
            'jumlahMaksimalPrestasi' => $jumlahMaksimalPrestasi,
            'distribusiTingkat' => $distribusiTingkat,
            'totalPrestasiDisetujuiTingkat' => $totalPrestasiDisetujuiTingkat,
            // Dashboard admin hanya menampilkan 5 pengajuan terbaru (hemat RAM untuk ribuan data)
            'prestasis' => Prestasi::with(['kategori', 'tingkat', 'anggota.sivitas.user', 'bukti'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->take(5)
                ->get(),
            'tingkats' => TingkatPrestasi::orderBy('nama_tingkat')->get(),
            'kategoris' => KategoriPrestasi::orderBy('nama_kategori')->get(),
        ]);
    }

    abort(403, 'Role pengguna tidak dikenali.');

})->middleware('auth')->name('dashboard');


/*
|--------------------------------------------------------------------------
| PROFIL
|--------------------------------------------------------------------------
*/

Route::get('/profil', function () {
    return redirect()->route('dashboard');
})->middleware('auth')->name('profil');


/*
|--------------------------------------------------------------------------
| PENGAJUAN PRESTASI
|--------------------------------------------------------------------------
| Route POST tetap digunakan bersama oleh Mahasiswa dan Dosen.
|--------------------------------------------------------------------------
*/

Route::middleware('auth')->group(function () {

    Route::get('/prestasi/create', [
        PrestasiController::class,
        'create',
    ])->name('prestasi.create');

    Route::post('/prestasi', [
        PrestasiController::class,
        'store',
    ])->name('prestasi.store');

    Route::get('/prestasi/{prestasi}/edit', [
        PrestasiController::class,
        'edit',
    ])->name('prestasi.edit');

    Route::put('/prestasi/{prestasi}', [
        PrestasiController::class,
        'update',
    ])->name('prestasi.update');

    Route::get('/pengajuan', function () {
        return redirect()->route('prestasi.create');
    })->name('pengajuan');

});


/*
|--------------------------------------------------------------------------
| HALAMAN ADMIN
|--------------------------------------------------------------------------
*/

Route::middleware('auth')
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | DAFTAR PRESTASI KHUSUS ADMIN
        |--------------------------------------------------------------------------
        */

        Route::get('/prestasi', function () {

            abort_unless(
                in_array(auth()->user()->role, ['admin', 'super_admin'], true),
                403,
                'Halaman ini hanya dapat diakses oleh admin.'
            );

            $prestasis = Prestasi::with([
                'kategori',
                'tingkat',
                'anggota.sivitas.user',
                'bukti',
            ])
                ->orderByDesc('created_at')
                ->get();

            $tingkats = TingkatPrestasi::orderBy('nama_tingkat')->get();
            $kategoris = KategoriPrestasi::orderBy('nama_kategori')->get();

            return view('dashboard.prestasi', compact(
                'prestasis',
                'tingkats', 'kategoris'
            ));

        })->name('prestasi.index');

        Route::get('/export/{type?}', [AdminExportController::class, 'export'])->name('export');
/*
        |--------------------------------------------------------------------------
        | PANDUAN PENGGUNAAN ADMIN
        |--------------------------------------------------------------------------
        */

        Route::get('/panduan', function () {

            abort_unless(
                in_array(auth()->user()->role, ['admin', 'super_admin'], true),
                403,
                'Halaman ini hanya dapat diakses oleh admin.'
            );

            return view('dashboard.panduan');

        })->name('panduan');


        /*
        |--------------------------------------------------------------------------
        | DAFTAR PENGAJUAN UNTUK VERIFIKASI
        |--------------------------------------------------------------------------
        */

        Route::get('/verifikasi', [
            VerifikasiController::class,
            'index',
        ])->name('verifikasi.index');


        /*
        |--------------------------------------------------------------------------
        | SIMPAN KEPUTUSAN VERIFIKASI
        |--------------------------------------------------------------------------
        */

        Route::patch('/verifikasi/{prestasi}', [
            VerifikasiController::class,
            'update',
        ])->name('verifikasi.update');

    });
/*
|--------------------------------------------------------------------------
| FITUR SUPER ADMIN (MANAJEMEN AKUN & USER)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth'])
    ->prefix('superadmin')
    ->name('superadmin.')
    ->group(function () {
        Route::get('/users', [SuperAdminController::class, 'index'])->name('users.index');
        Route::post('/users', [SuperAdminController::class, 'store'])->name('users.store');
        Route::put('/users/{user}', [SuperAdminController::class, 'update'])->name('users.update');
        Route::put('/users/{user}/password', [SuperAdminController::class, 'updatePassword'])->name('users.password');
        Route::delete('/users/{user}', [SuperAdminController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/impersonate', [SuperAdminController::class, 'impersonate'])->name('users.impersonate');
    });

Route::post('/superadmin/leave-impersonate', [SuperAdminController::class, 'leaveImpersonate'])
    ->middleware(['auth'])
    ->name('superadmin.users.leave-impersonate');
