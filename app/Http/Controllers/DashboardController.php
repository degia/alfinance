<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AuthorizesWorkspaceData;
use App\Services\Dashboard\DashboardService;
use App\Support\MonthPeriod;
use App\Support\Workspace\ActiveWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Halaman dashboard (PRD.md §3.1).
 *
 * Controller ini tidak menyentuh `transactions` sama sekali: seluruh payload
 * diambil dari {@see DashboardService}, yang hanya membaca cache Redis dan
 * `dashboard_snapshots` (ARCHITECTURE.md §2.1).
 *
 * Query opsional `?month=` dipakai user saat menelusuri bulan lampau. Nilainya
 * divalidasi sebagai `YYYY-MM`/`YYYY-MM-DD`, jadi input aneh seperti "2026-13"
 * berakhir jadi 422 dari validasi, bukan exception runtime.
 */
class DashboardController extends Controller
{
    use AuthorizesWorkspaceData;

    /**
     * Berapa bulan ke belakang yang ditawarkan pemilih periode.
     */
    private const MONTH_OPTION_WINDOW = 24;

    public function __construct(private readonly DashboardService $dashboard) {}

    public function index(Request $request): Response
    {
        $this->authorizeViewData();

        $validated = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])(-\d{2})?$/'],
            'trend' => ['nullable', 'integer', 'in:6,12'],
        ]);

        $month = isset($validated['month'])
            ? MonthPeriod::from((string) $validated['month'])
            : null;

        $overview = $this->dashboard->overview(
            ActiveWorkspace::idOrFail(),
            $month?->format('Y-m'),
            (int) ($validated['trend'] ?? 6),
        );

        return Inertia::render('Dashboard', [
            ...$overview,
            'trend_options' => DashboardService::TREND_OPTIONS,
            'month_options' => $this->monthOptions($month),
        ]);
    }

    /**
     * Pilihan bulan untuk pemilih periode di halaman dashboard.
     *
     * Daftarnya berjangkar pada bulan BERJALAN, bukan pada bulan yang sedang
     * dibuka. Bila jangkarnya ikut bergeser, memilih bulan lampau akan
     * menggeser seluruh daftar ke belakang: bulan-bulan sesudahnya — termasuk
     * bulan berjalan — hilang dari pilihan, sehingga user tidak punya cara
     * kembali ke depan tanpa menyunting URL.
     *
     * Bila user membuka tautan lama yang bulannya lebih tua dari jendela
     * default, daftar diperpanjang ke belakang sampai bulan itu tercakup.
     * Bulan mendatang (dari URL yang disunting manual) diletakkan paling atas
     * supaya pemilih tetap menampilkan nilai yang sedang dibuka.
     *
     * @return list<array{value: string, label: string}>
     */
    private function monthOptions(?CarbonImmutable $selected): array
    {
        $current = CarbonImmutable::now()->startOfMonth();
        $newest = $current;
        $oldest = $current->subMonthsNoOverflow(self::MONTH_OPTION_WINDOW - 1);

        if ($selected !== null) {
            $selected = $selected->startOfMonth();

            if ($selected->greaterThan($current)) {
                $newest = $selected;
            } elseif ($selected->lessThan($oldest)) {
                $oldest = $selected;
            }
        }

        $options = [];

        for ($month = $newest; $month->greaterThanOrEqualTo($oldest); $month = $month->subMonthNoOverflow()) {
            $key = MonthPeriod::key($month);

            $options[] = [
                'value' => $key,
                'label' => MonthPeriod::longLabel($key),
            ];
        }

        return $options;
    }
}
