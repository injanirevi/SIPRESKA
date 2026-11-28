@php
    $fotoBukti = $prestasi->bukti->first(function ($bukti) {
        $extension = strtolower(
            pathinfo($bukti->file_path ?? '', PATHINFO_EXTENSION)
        );

        $jenisBukti = mb_strtolower(trim((string) ($bukti->jenis_bukti ?? '')));

        return $jenisBukti === 'dokumentasi'
            && in_array(
                $extension,
                ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'],
                true
            );
    });

    $fotoUrl = $fotoBukti
        ? \Illuminate\Support\Facades\Storage::disk('public')->url($fotoBukti->file_path)
        : null;
@endphp

<div class="prestasi-photo" style="position: relative; overflow: hidden; height: 215px !important; margin: -22px -22px 18px !important; background: linear-gradient(135deg, #f5effc, #ede4f7); border-radius: 16px 16px 0 0; display: flex; align-items: center; justify-content: center;">
    @if ($fotoUrl)
        {{-- Ambient colorful glow dari foto itu sendiri agar tidak ada bar hitam kosong --}}
        <div style="position: absolute; inset: -20px; background-image: url('{{ $fotoUrl }}?v=2'); background-size: cover; background-position: center; filter: blur(20px) saturate(1.3); opacity: 0.32; transform: scale(1.25); pointer-events: none;"></div>

        {{-- Poster utama tampil utuh (1:1), tidak gepeng, tidak terpotong, berbayang lembut elegan --}}
        <img
            src="{{ $fotoUrl }}?v=2"
            alt="Bukti foto {{ $prestasi->nama_prestasi }}"
            loading="lazy"
            style="position: relative; z-index: 1; max-height: 88%; max-width: 90%; object-fit: contain; border-radius: 10px; box-shadow: 0 6px 18px rgba(67, 39, 101, 0.16); border: 1px solid rgba(255, 255, 255, 0.75); transition: transform 0.35s ease;"
        >
    @else
        <div class="prestasi-photo-placeholder" style="position: relative; z-index: 1;">
            <span aria-hidden="true" style="display:flex; justify-content:center; align-items:center; margin-bottom:4px;">
                <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" style="color:#A494B8;"><rect width="18" height="18" x="3" y="3" rx="2" ry="2"></rect><circle cx="9" cy="9" r="2"></circle><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"></path></svg>
            </span>
            <small>Foto prestasi belum tersedia</small>
        </div>
    @endif
</div>
