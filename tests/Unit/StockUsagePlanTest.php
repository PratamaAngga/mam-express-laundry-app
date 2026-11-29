<?php

namespace Tests\Unit;

use App\Services\StockService;
use PHPUnit\Framework\TestCase;

class StockUsagePlanTest extends TestCase
{
    /** @return array{id: int, stock: float, minimum: float, rate: float} */
    private function item(int $id, float $stock, float $minimum, float $rate = 0.010): array
    {
        return ['id' => $id, 'stock' => $stock, 'minimum' => $minimum, 'rate' => $rate];
    }

    public function test_kelompok_ditebak_dari_nama_dan_pelembut_atau_prewash_dikecualikan(): void
    {
        $this->assertSame('deterjen', StockService::guessGroup('Liquid detergent'));
        $this->assertSame('deterjen', StockService::guessGroup('Detergent Cair Linso'));
        $this->assertSame('pewangi', StockService::guessGroup('Premium Air Freshener Multo'));
        $this->assertSame('pewangi', StockService::guessGroup('Pewangi Lavender'));
        $this->assertNull(StockService::guessGroup('Pre-wash detergent'));
        $this->assertNull(StockService::guessGroup('Pelembut pakaian'));
        $this->assertNull(StockService::guessGroup('Plastic packaging'));
    }

    public function test_yang_aman_dipakai_dari_stok_paling_sedikit_dulu(): void
    {
        $plan = StockService::plan([$this->item(3, 9.87, 8), $this->item(7, 10, 0)], 4.5);

        $this->assertSame([3], array_keys($plan));
        $this->assertSame(0.045, $plan[3]);
    }

    public function test_setelah_menyentuh_batas_pindah_ke_produk_lain(): void
    {
        // produk 3 aman (8,02 > 8), terpakai 0,045 -> 7,975 (<= 8), pesanan berikutnya pindah ke produk 7
        $first = StockService::plan([$this->item(3, 8.02, 8), $this->item(7, 10, 0)], 4.5);
        $this->assertSame([3], array_keys($first));

        $second = StockService::plan([$this->item(3, 7.975, 8), $this->item(7, 10, 0)], 4.5);
        $this->assertSame([7], array_keys($second));
    }

    public function test_kalau_semua_sudah_di_batas_pakai_yang_sisanya_paling_banyak(): void
    {
        $plan = StockService::plan([$this->item(1, 2, 5), $this->item(8, 4, 5)], 3);

        $this->assertSame([8], array_keys($plan));
    }

    public function test_restock_langsung_terbaca_pada_pesanan_berikutnya(): void
    {
        // semua di batas -> pakai yang terbanyak (3); setelah produk 7 di-restock jadi aman, ia dipakai
        $before = StockService::plan([$this->item(3, 7, 8), $this->item(7, 1, 8)], 3);
        $this->assertSame([3], array_keys($before));

        $after = StockService::plan([$this->item(3, 7, 8), $this->item(7, 20, 8)], 3);
        $this->assertSame([7], array_keys($after));
    }

    public function test_kekurangan_dilanjutkan_ke_produk_berikutnya(): void
    {
        // butuh 0,045; produk 1 hanya punya 0,02 (aman, paling sedikit) -> sisa 0,025 diambil dari produk 2
        $plan = StockService::plan([$this->item(1, 0.02, 0), $this->item(2, 10, 0)], 4.5);

        $this->assertEqualsWithDelta(0.02, $plan[1], 0.0001);
        $this->assertEqualsWithDelta(0.025, $plan[2], 0.0001);
    }

    public function test_sisa_kebutuhan_dihitung_dengan_laju_merek_berikutnya(): void
    {
        // produk 1 laju 0,010 hanya sanggup 0,02 dari 0,045 (44,4%); produk 2 laju 0,020 menanggung 55,6% x 0,090 = 0,05
        $plan = StockService::plan([$this->item(1, 0.02, 0, 0.010), $this->item(2, 10, 0, 0.020)], 4.5);

        $this->assertEqualsWithDelta(0.02, $plan[1], 0.0001);
        $this->assertEqualsWithDelta(0.05, $plan[2], 0.0001);
    }

    public function test_produk_stok_nol_dilewati_dan_tanpa_kandidat_tidak_ada_pemotongan(): void
    {
        $this->assertSame([2], array_keys(StockService::plan([$this->item(1, 0, 0), $this->item(2, 5, 0)], 3)));
        $this->assertSame([], StockService::plan([], 3));
        $this->assertSame([], StockService::plan([$this->item(1, 0, 5)], 3));
    }

    public function test_stok_tidak_pernah_dipotong_melebihi_yang_ada(): void
    {
        $plan = StockService::plan([$this->item(1, 0.01, 0)], 4.5);

        $this->assertSame([1 => 0.01], $plan);
    }
}
