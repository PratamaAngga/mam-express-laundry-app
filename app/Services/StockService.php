<?php

namespace App\Services;

use App\Exceptions\InvalidStatusTransition;
use App\Models\Order;
use App\Models\RawMaterial;
use App\Models\RestockOrder;
use App\Models\StockLog;
use App\Models\StockNotification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Pengurangan stok bahan baku otomatis (milik backend).
 * Aturan: tiap bahan punya pemakaian_per_kg; bahan dengan id_tambahan_pemicu hanya terpakai pada
 * pesanan yang memilih layanan tambahan itu. Bahan sekelompok (kelompok_pemakaian) saling menggantikan.
 * Dipotong saat pesanan mulai diproses.
 */
class StockService
{
    /** Kebutuhan bahan untuk berat tertentu, dibulatkan ke 3 desimal (sama dengan ketelitian kolom stok). */
    public static function amount(float $kg, float $ratePerKg): float
    {
        return round($kg * $ratePerKg, 3);
    }

    // Kelompok bahan yang saling menggantikan (mis. beberapa merek deterjen). Bahan tanpa kelompok berdiri sendiri.
    public const GROUP_DETERGENT = 'deterjen';
    public const GROUP_FRESHENER = 'pewangi';

    /**
     * Tebakan kelompok dari nama bahan, dipakai saat supplier menambah produk. Hanya tebakan:
     * produk tetap tidak dipotong otomatis sebelum owner mengisi laju pemakaiannya.
     * Pelembut dan pre-wash sengaja dikecualikan: fungsinya berbeda, bukan pengganti deterjen utama.
     */
    public static function guessGroup(string $name): ?string
    {
        $n = strtolower($name);

        foreach (['pre-wash', 'prewash', 'pelembut', 'softener'] as $skip) {
            if (str_contains($n, $skip)) {
                return null;
            }
        }

        foreach (['freshener', 'pewangi', 'parfum', 'fragrance'] as $word) {
            if (str_contains($n, $word)) {
                return self::GROUP_FRESHENER;
            }
        }

        foreach (['detergent', 'deterjen'] as $word) {
            if (str_contains($n, $word)) {
                return self::GROUP_DETERGENT;
            }
        }

        return null;
    }

    /**
     * Urutan pemakaian produk dalam satu kelompok:
     * 1) yang masih aman (di atas minimum), stok paling SEDIKIT dulu, supaya botol yang hampir habis dihabiskan lebih dulu;
     * 2) kalau semuanya sudah di batas minimum atau di bawahnya, yang sisanya paling BANYAK dulu.
     * Produk dengan stok 0 tidak ikut. Pemilihan dihitung ulang setiap pesanan, jadi restock otomatis terbaca.
     *
     * @param  array<int, array{id: int, stock: float, minimum: float, rate: float}>  $candidates
     * @return array<int, array{id: int, stock: float, minimum: float, rate: float}>
     */
    public static function usageOrder(array $candidates): array
    {
        $safe = [];
        $low = [];

        foreach ($candidates as $c) {
            if ($c['stock'] <= 0) {
                continue;
            }

            if (self::isLow($c['stock'], $c['minimum'])) {
                $low[] = $c;
            } else {
                $safe[] = $c;
            }
        }

        usort($safe, fn ($a, $b) => [$a['stock'], $a['id']] <=> [$b['stock'], $b['id']]);
        usort($low, fn ($a, $b) => [$b['stock'], $a['id']] <=> [$a['stock'], $b['id']]);

        return array_merge($safe, $low);
    }

    /**
     * Berapa yang dipotong dari tiap produk untuk cucian seberat $kg. Kalau produk terpilih tidak cukup,
     * sisa kebutuhan (dalam bentuk pecahan, karena laju tiap merek bisa berbeda) dilanjutkan ke produk berikutnya.
     * Kebutuhan yang tetap tidak terpenuhi dibiarkan (stok tidak pernah negatif, produksi tidak berhenti).
     *
     * @param  array<int, array{id: int, stock: float, minimum: float, rate: float}>  $candidates
     * @return array<int, float>  id_bahan => jumlah yang dipotong
     */
    public static function plan(array $candidates, float $kg): array
    {
        $remaining = 1.0; // porsi kebutuhan yang belum terpenuhi
        $result = [];

        foreach (self::usageOrder($candidates) as $c) {
            if ($remaining <= 0.000001) {
                break;
            }

            $full = $kg * $c['rate']; // kebutuhan penuh kalau produk ini sendirian
            if ($full <= 0) {
                continue;
            }

            $take = round(min($full * $remaining, $c['stock']), 3);
            if ($take <= 0) {
                continue;
            }

            $result[$c['id']] = $take;
            $remaining = max(0.0, $remaining - $take / $full);
        }

        return $result;
    }

    // Sama dengan definisi di RawMaterial::isLow: stok yang menyentuh atau di bawah batas minimum (FR-12)
    public static function isLow(float $stock, float $minimum): bool
    {
        return $stock <= $minimum;
    }

    /** Stok baru saja "menyeberang" dari aman ke di bawah batas (peringatan hanya dikirim saat ini). */
    public static function crossedIntoLow(float $before, float $after, float $minimum): bool
    {
        return ! self::isLow($before, $minimum) && self::isLow($after, $minimum);
    }

    /**
     * Satuan input laju pemakaian di halaman owner: bahan bersatuan liter diketik dalam ml per kg
     * (lebih mudah dipahami), selebihnya memakai satuan bahan itu sendiri.
     *
     * @return array{label: string, factor: float} factor = pengali dari satuan input ke satuan bahan
     */
    public static function usageUnit(string $satuan): array
    {
        return match (strtolower(trim($satuan))) {
            'l', 'liter', 'liters', 'litre', 'litres' => ['label' => 'ml', 'factor' => 0.001],
            default => ['label' => $satuan, 'factor' => 1.0],
        };
    }

    // Nilai yang diketik owner (mis. 10 ml/kg) -> disimpan dalam satuan bahan (0,010 liter/kg)
    public static function toStoredRate(float $input, string $satuan): float
    {
        return round($input * self::usageUnit($satuan)['factor'], 4);
    }

    // Kebalikannya, untuk ditampilkan lagi di formulir
    public static function toDisplayRate(float $stored, string $satuan): float
    {
        return round($stored / self::usageUnit($satuan)['factor'], 3);
    }

    /** Alasan jumlah yang diterima tidak valid; null kalau boleh (0 sampai jumlah yang dipesan). */
    public static function receiptError(float $ordered, float $received): ?string
    {
        if ($received < 0) {
            return 'The received quantity cannot be negative.';
        }

        if ($received > $ordered) {
            return 'The received quantity cannot be more than what was ordered.';
        }

        return null;
    }

    /**
     * Konfirmasi restock diterima (FR-16): stok bertambah sesuai jumlah yang BENAR-BENAR datang,
     * dicatat di log_stok sebagai "masuk", dan status restock menjadi "diterima".
     * Semuanya satu transaksi; klik ganda ditolak karena status sudah bukan "dikirim".
     *
     * @param  array<int|string, mixed>  $received  id_detail => jumlah yang diterima
     */
    public function receiveRestock(int $restockId, array $received): RestockOrder
    {
        return DB::transaction(function () use ($restockId, $received) {
            // kunci baris restock dulu, supaya dua permintaan bersamaan tidak sama-sama menambah stok
            $restock = RestockOrder::lockForUpdate()->findOrFail($restockId);

            if ($restock->status !== 'dikirim') {
                throw new InvalidStatusTransition('Only shipped orders can be confirmed as received.');
            }

            // urut per bahan, sama seperti pemotongan stok, mencegah saling kunci antar transaksi
            $details = $restock->details()->orderBy('id_bahan')->get();

            // periksa semua jumlah SEBELUM mengubah apa pun
            foreach ($details as $detail) {
                $qty = $received[$detail->id_detail] ?? null;

                if ($qty === null || ! is_numeric($qty)) {
                    throw new InvalidArgumentException('Enter the received quantity for every material.');
                }

                $error = self::receiptError((float) $detail->jumlah, (float) $qty);

                if ($error !== null) {
                    throw new InvalidArgumentException($error);
                }
            }

            $now = now();

            foreach ($details as $detail) {
                $qty = round((float) $received[$detail->id_detail], 3);

                $detail->jumlah_diterima = $qty;
                $detail->status = 'diterima';
                $detail->save();

                if ($qty <= 0) {
                    continue; // tidak ada yang datang: stok tidak berubah
                }

                $material = RawMaterial::lockForUpdate()->findOrFail($detail->id_bahan);
                $material->stok_saat_ini = round((float) $material->stok_saat_ini + $qty, 3);
                $material->save();

                StockLog::create([
                    'id_bahan'   => $material->id_bahan,
                    'id_restock' => $restock->id_restock,
                    'id_pesanan' => null,
                    'tipe'       => 'masuk',
                    'jumlah'     => $qty,
                    'waktu'      => $now,
                ]);
            }

            $restock->forceFill(['status' => 'diterima', 'tanggal_diterima' => $now])->save();

            return $restock;
        });
    }

    /**
     * Potong stok untuk satu pesanan. Dipanggil dari dalam transaksi perubahan status,
     * jadi kalau gagal, status pesanan ikut batal. Aman dipanggil dua kali (tidak memotong ganda).
     *
     * Bahan dengan kelompok_pemakaian yang sama (mis. dua merek deterjen) saling menggantikan: tiap pesanan
     * hanya memakai satu produk per kelompok sesuai usageOrder(), dengan sisa dilanjutkan ke produk berikutnya
     * bila tidak cukup. Bahan tanpa kelompok dipotong sendiri seperti sebelumnya.
     *
     * @return array<int, array{nama_bahan: string, sisa: float, minimum: float, satuan: string}>
     *         bahan yang BARU menyentuh batas minimum (untuk dikirimi peringatan WhatsApp setelah transaksi selesai)
     */
    public function consumeForOrder(Order $order, User $actor): array
    {
        $low = [];

        $order->loadMissing('additionalServices');
        $addonIds = $order->additionalServices->pluck('id_tambahan')->all();
        $kg = (float) $order->berat_kg;
        $now = now();

        $materials = RawMaterial::whereNotNull('pemakaian_per_kg')
            ->where(function ($q) use ($addonIds) {
                $q->whereNull('id_tambahan_pemicu');
                if ($addonIds) {
                    $q->orWhereIn('id_tambahan_pemicu', $addonIds);
                }
            })
            ->orderBy('id_bahan') // urutan tetap mencegah saling kunci antar transaksi
            ->lockForUpdate()
            ->get()
            ->keyBy('id_bahan');

        // Pemakaian pesanan ini yang sudah tercatat (anti potong ganda), dan anggota tiap kelompok
        $loggedIds = StockLog::where('id_pesanan', $order->id_pesanan)
            ->where('tipe', 'keluar')
            ->pluck('id_bahan')
            ->map(fn ($id) => (int) $id)
            ->all();

        $groupMembers = [];
        foreach (RawMaterial::whereNotNull('kelompok_pemakaian')->get(['id_bahan', 'kelompok_pemakaian']) as $m) {
            $groupMembers[$m->kelompok_pemakaian][] = (int) $m->id_bahan;
        }

        // Satu unit = satu kelompok, atau satu bahan yang berdiri sendiri
        $units = [];
        foreach ($materials as $material) {
            $key = $material->kelompok_pemakaian ?: 'solo:' . $material->id_bahan;
            $units[$key][] = $material;
        }

        foreach ($units as $key => $members) {
            $memberIds = str_starts_with($key, 'solo:')
                ? [(int) $members[0]->id_bahan]
                : ($groupMembers[$key] ?? []);

            // Kelompok ini sudah dipotong untuk pesanan ini (oleh produk mana pun): lewati
            if (array_intersect($memberIds, $loggedIds) !== []) {
                continue;
            }

            $candidates = array_map(fn ($m) => [
                'id'      => (int) $m->id_bahan,
                'stock'   => (float) $m->stok_saat_ini,
                'minimum' => (float) $m->stok_minimum,
                'rate'    => (float) $m->pemakaian_per_kg,
            ], $members);

            foreach (self::plan($candidates, $kg) as $id => $used) {
                $material = $materials[$id];
                $before = (float) $material->stok_saat_ini;
                $after = round($before - $used, 3);

                $material->stok_saat_ini = $after;
                $material->save();

                StockLog::create([
                    'id_bahan'   => $material->id_bahan,
                    'id_restock' => null,
                    'id_pesanan' => $order->id_pesanan,
                    'tipe'       => 'keluar',
                    'jumlah'     => $used,
                    'waktu'      => $now,
                ]);

                if (self::crossedIntoLow($before, $after, (float) $material->stok_minimum)) {
                    $this->notifyLowStock($material, $after);

                    $low[] = [
                        'nama_bahan' => $material->nama_bahan,
                        'sisa'       => $after,
                        'minimum'    => (float) $material->stok_minimum,
                        'satuan'     => $material->satuan,
                    ];
                }
            }
        }

        return $low;
    }

    private function notifyLowStock(RawMaterial $material, float $remaining): void
    {
        $owner = User::where('role', 'owner_admin')->where('status_aktif', true)->orderBy('id_user')->first();

        if (! $owner) {
            return;
        }

        $unit = $material->satuan;

        StockNotification::create([
            'id_bahan'      => $material->id_bahan,
            'id_user_owner' => $owner->id_user,
            'pesan'         => "Stok {$material->nama_bahan} menipis: sisa " . RawMaterial::formatNumber($remaining)
                . " {$unit} (batas minimum " . RawMaterial::formatNumber($material->stok_minimum) . " {$unit}). Segera ajukan restock.",
        ]);

    }
}
