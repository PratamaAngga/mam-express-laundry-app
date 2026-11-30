<?php

namespace App\Http\Controllers\Processing;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Services\OrderStatusService;

class ProcessingController extends Controller
{
    public const SHIFT_KEY = 'processing_shift_started_at';

    // Halaman Processing home
    public function home()
    {
        return view('processing.home', $this->data());
    }

    // Halaman Order list: antrean pesanan yang masih berjalan untuk petugas processing
    public function orders()
    {
        $role = auth()->user()->role;
        $statusOrder = [Order::STATUS_QUEUED => 1, Order::STATUS_PROCESSED => 2, Order::STATUS_PACKED => 3];

        // Pesanan selesai tidak ditampilkan; yang paling lama menunggu ada di atas
        $orders = Order::with(['customer', 'service', 'additionalServices'])
            ->where('status', '!=', Order::STATUS_DONE)
            ->orderBy('waktu_pesanan')
            ->orderBy('id_pesanan')
            ->limit(200)
            ->get()
            ->sortBy(fn (Order $o) => $statusOrder[$o->status] ?? 9)
            ->values()
            ->map(function (Order $o) use ($role) {
                $due = $o->waktu_pesanan->copy()->addDays($o->service->estimasi_hari);
                $next = OrderStatusService::next($o->status);

                return [
                    'code' => $o->kode_pesanan,
                    'customer' => $o->customer->nama,
                    'weight' => Order::kg($o->berat_kg),
                    'service' => $o->service->nama_layanan,
                    'addons' => $o->additionalServices->pluck('nama_tambahan')->all(),
                    'status' => $o->status,
                    'placed' => $o->waktu_pesanan->format('j M, H.i'),
                    'due' => $due->format('j M, H.i'),
                    'overdue' => $due->isPast(),
                    // Tombol aksi hanya untuk langkah yang memang jatah role ini
                    'can_advance' => OrderStatusService::allowed($role, $o->status),
                    'next_label' => $next ? (Order::STATUS_LABELS[$next] ?? $next) : null,
                ];
            })
            ->all();

        $count = fn (string $status) => count(array_filter($orders, fn ($o) => $o['status'] === $status));

        return view('processing.orders', $this->data() + [
            'orders' => $orders,
            'statuses' => Order::STATUS_LABELS,
            'counts' => [
                'all' => count($orders),
                'queued' => $count(Order::STATUS_QUEUED),
                'processing' => $count(Order::STATUS_PROCESSED),
                'ready' => $count(Order::STATUS_PACKED),
                'overdue' => count(array_filter($orders, fn ($o) => $o['overdue'])),
            ],
        ]);
    }

    // Halaman Work session (scan -> konfirmasi -> update)
    public function workSession()
    {
        return view('processing.work-session', $this->data());
    }

    // Tombol "Start Work"
    public function startShift()
    {
        session([self::SHIFT_KEY => Carbon::now()->toIso8601String()]);

        return redirect()->route('processing.work-session');
    }

    // Tombol "Finish Shift"
    public function finishShift()
    {
        session()->forget(self::SHIFT_KEY);

        return redirect()->route('processing.home');
    }

    private function staff(): array
    {
        // Nama dan inisial diambil dari akun yang sedang login
        $nama = trim(auth()->user()->nama);
        $words = preg_split('/\s+/', $nama);

        // Langkah status yang boleh dikerjakan role ini, diambil dari aturan alur (OrderStatusService) dan label database
        $steps = collect(OrderStatusService::stepsFor(auth()->user()->role))->map(fn ($step) => [
            'from' => $step['from'],
            'to' => $step['to'],
            'from_label' => Order::STATUS_LABELS[$step['from']] ?? $step['from'],
            'to_label' => Order::STATUS_LABELS[$step['to']] ?? $step['to'],
        ])->all();

        // Contoh: "Antre Cuci → Diproses → Dikemas dan Siap Diambil"
        $labels = collect($steps)->pluck('from_label')->push(collect($steps)->last()['to_label'] ?? null)->filter()->unique()->values();

        return [
            'name' => $nama,
            'first_name' => $words[0],
            'initials' => collect($words)->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode(''),
            'role' => 'Processing',
            'task' => 'Update status',
            'steps' => $steps,
            'flow' => $labels->implode(' → '),
        ];
    }

    private function data(): array
    {
        $startedAt = session(self::SHIFT_KEY);
        $started = $startedAt ? Carbon::parse($startedAt) : null;

        return [
            'staff' => $this->staff(),
            'shift' => [
                'hours' => '08:00 – 16:00',
                'started' => $started !== null,
                'started_at' => $started ? $started->format('H:i') : null,
            ],
        ];
    }
}