<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bahan_baku', function (Blueprint $table) {
            // Bahan sekelompok (mis. 'deterjen', 'pewangi') saling menggantikan saat stok dipotong. Null = berdiri sendiri
            $table->string('kelompok_pemakaian', 30)->nullable()->index();
        });

        // Isi awal dari nama bahan (daftar kata sama dengan StockService::guessGroup; sengaja disalin
        // supaya migration ini tidak berubah artinya kalau kode aplikasi berubah). Pelembut dan pre-wash dikecualikan.
        foreach (DB::table('bahan_baku')->get(['id_bahan', 'nama_bahan', 'id_tambahan_pemicu']) as $row) {
            $name = strtolower($row->nama_bahan);
            $group = null;

            $skip = false;
            foreach (['pre-wash', 'prewash', 'pelembut', 'softener'] as $word) {
                $skip = $skip || str_contains($name, $word);
            }

            if (! $skip) {
                foreach (['freshener', 'pewangi', 'parfum', 'fragrance'] as $word) {
                    if (str_contains($name, $word)) {
                        $group = 'pewangi';
                    }
                }

                if ($group === null) {
                    foreach (['detergent', 'deterjen'] as $word) {
                        if (str_contains($name, $word)) {
                            $group = 'deterjen';
                        }
                    }
                }
            }

            if ($group !== null) {
                DB::table('bahan_baku')->where('id_bahan', $row->id_bahan)->update(['kelompok_pemakaian' => $group]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('bahan_baku', function (Blueprint $table) {
            $table->dropIndex(['kelompok_pemakaian']);
            $table->dropColumn('kelompok_pemakaian');
        });
    }
};
