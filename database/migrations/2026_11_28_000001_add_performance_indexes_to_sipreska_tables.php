<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prestasis', function (Blueprint $table) {
            $table->index(['status', 'tahun', 'created_at'], 'prestasis_status_tahun_created_idx');
            $table->index('created_at', 'prestasis_created_at_idx');
        });

        Schema::table('anggota_prestasis', function (Blueprint $table) {
            $table->index('nim_nip', 'anggota_prestasis_nim_nip_idx');
            $table->index(['prestasi_id', 'peran'], 'anggota_prestasis_prestasi_peran_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index('role', 'users_role_idx');
        });

        Schema::table('sivitas', function (Blueprint $table) {
            $table->index('nim', 'sivitas_nim_idx');
            $table->index(['jenis_sivitas', 'status'], 'sivitas_jenis_status_idx');
        });

        Schema::table('verifikasis', function (Blueprint $table) {
            $table->index(['prestasi_id', 'tanggal_verifikasi'], 'verifikasis_prestasi_tanggal_idx');
        });
    }

    public function down(): void
    {
        Schema::table('prestasis', function (Blueprint $table) {
            $table->dropIndex('prestasis_status_tahun_created_idx');
            $table->dropIndex('prestasis_created_at_idx');
        });

        Schema::table('anggota_prestasis', function (Blueprint $table) {
            $table->dropIndex('anggota_prestasis_nim_nip_idx');
            $table->dropIndex('anggota_prestasis_prestasi_peran_idx');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_role_idx');
        });

        Schema::table('sivitas', function (Blueprint $table) {
            $table->dropIndex('sivitas_nim_idx');
            $table->dropIndex('sivitas_jenis_status_idx');
        });

        Schema::table('verifikasis', function (Blueprint $table) {
            $table->dropIndex('verifikasis_prestasi_tanggal_idx');
        });
    }
};
