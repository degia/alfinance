<?php

namespace Tests\Feature;

use App\Jobs\RecomputeBudgetProgressJob;
use App\Jobs\RecomputeDashboardSnapshotJob;
use App\Jobs\RecomputeFinancialHealthJob;
use App\Models\Account;
use App\Models\DashboardDailySnapshot;
use App\Models\DashboardSnapshot;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Cache\CacheContext;
use App\Services\Cache\WorkspaceCache;
use App\Services\Dashboard\DashboardAggregator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->withWorkspace()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    /*
    |--------------------------------------------------------------------------
    | Pemilih periode
    |--------------------------------------------------------------------------
    | Daftar bulan harus berjangkar pada bulan berjalan. Kalau jangkarnya ikut
    | bergeser mengikuti bulan yang dibuka, memilih bulan lampau membuat semua
    | bulan sesudahnya hilang dari pilihan dan user terjebak di masa lalu.
    */

    public function test_the_month_picker_lists_the_last_two_years_ending_this_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));

        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $options = $page->toArray()['props']['month_options'];

                // 24 bulan terakhir, terbaru di atas.
                $this->assertCount(24, $options);
                $this->assertSame('2026-11', $options[0]['value']);
                $this->assertSame('September 2026', $options[2]['label']);
                $this->assertSame('2024-12', $options[23]['value']);
            });
    }

    public function test_selecting_an_earlier_month_keeps_later_months_in_the_picker(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));

        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        // Bulan yang dibuka tidak boleh menggeser jangkar daftar: kalau ikut
        // bergeser, Maret hanya menawarkan Maret dan bulan-bulan sebelumnya.
        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id])
            ->get(route('dashboard', ['month' => '2026-03']))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $values = array_column($page->toArray()['props']['month_options'], 'value');

                $this->assertSame('2026-11', $values[0]);
                $this->assertContains('2026-11', $values);
                $this->assertContains('2026-03', $values);

                // Urutan tetap mundur tanpa lompatan, jadi bulan tepat setelah
                // Maret ikut bisa dipilih.
                $descending = $values;
                rsort($descending);
                $this->assertSame($descending, $values);

                $march = array_search('2026-03', $values, true);
                $this->assertSame('2026-04', $values[$march - 1]);
            });
    }

    public function test_a_month_older_than_the_window_is_appended_instead_of_hidden(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));

        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        // Tautan lama tetap harus bisa menampilkan bulannya sendiri di dropdown.
        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id])
            ->get(route('dashboard', ['month' => '2023-01']))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $values = array_column($page->toArray()['props']['month_options'], 'value');

                $this->assertSame('2026-11', $values[0]);
                $this->assertSame('2023-01', end($values));
            });
    }

    public function test_a_future_month_does_not_hide_the_current_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));

        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        // URL yang disunting manual boleh menunjuk bulan mendatang; dropdown
        // harus menampilkannya tanpa mengorbankan bulan berjalan.
        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id])
            ->get(route('dashboard', ['month' => '2027-02']))
            ->assertOk()
            ->assertInertia(function (Assert $page): void {
                $values = array_column($page->toArray()['props']['month_options'], 'value');

                $this->assertSame('2027-02', $values[0]);
                $this->assertContains('2026-11', $values);
            });
    }

    public function test_the_total_balance_card_excludes_savings_accounts()
    {
        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id]);

        Account::factory()->forWorkspace($workspace)->cash('Dompet Tunai', '450000.00')->create();
        Account::factory()->forWorkspace($workspace)->bank('BCA', '1250000.00')->create();
        Account::factory()->forWorkspace($workspace)->saving('Tabungan', '9000000.00')->create();

        // Angka di kartu "Saldo total" = kas + bank saja. Akun tabungan tetap
        // tampil di halaman Akun, tapi uangnya sudah disisihkan.
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('kpi.total_balance', '1700000.00'),
            );
    }

    public function test_users_without_a_workspace_are_redirected_to_workspace_selection()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('workspaces.index'));
    }

    /*
    |--------------------------------------------------------------------------
    | Rekap harian (line chart dashboard)
    |--------------------------------------------------------------------------
    | Diuji lewat `DashboardAggregator` secara langsung: di produksi jalur ini
    | ada di dalam job, sedangkan yang relevan di sini adalah aturan pengelompokan
    | per tanggal dan bentuk payload yang sampai ke halaman.
    */

    public function test_daily_rows_group_transactions_by_date(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::parse('2026-09-01');

        Transaction::factory()->from($account)->income('3000000.00')->on('2026-09-02')->create();
        // Dua pengeluaran di tanggal sama harus dijumlahkan, bukan menimpa.
        Transaction::factory()->from($account)->expense('150000.00')->on('2026-09-02')->create();
        Transaction::factory()->from($account)->expense('500000.00')->on('2026-09-02')->create();
        Transaction::factory()->from($account)->expense('75000.00')->on('2026-09-05')->create();

        app(DashboardAggregator::class)->recomputeForMonth($workspace->id, $month);

        $days = DashboardDailySnapshot::allWorkspaces()
            ->where('workspace_id', $workspace->id)
            ->orderBy('date')
            ->get();

        $this->assertCount(2, $days);

        $this->assertSame('2026-09-02', $days[0]->dateKey());
        $this->assertSame('3000000.00', $days[0]->total_income);
        $this->assertSame('650000.00', $days[0]->total_expense);
        $this->assertSame('2350000.00', $days[0]->net_cash_flow);
        $this->assertSame(3, $days[0]->transaction_count);

        $this->assertSame('2026-09-05', $days[1]->dateKey());
        $this->assertSame('0.00', $days[1]->total_income);
        $this->assertSame('75000.00', $days[1]->total_expense);
    }

    public function test_monthly_totals_stay_identical_after_the_grouping_change(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::parse('2026-09-01');
        $target = Account::factory()->forWorkspace($workspace)->bank('BCA')->create();

        Transaction::factory()->from($account)->income('3000000.00')->on('2026-09-02')->create();
        Transaction::factory()->from($account)->expense('650000.00')->on('2026-09-02')->create();
        Transaction::factory()->from($account)->transfer($target, '400000.00')->on('2026-09-03')->create();
        // Pending tidak boleh masuk agregat, sama seperti sebelumnya.
        Transaction::factory()->from($account)->expense('99000.00')->on('2026-09-03')->pending()->create();

        $snapshot = app(DashboardAggregator::class)->recomputeForMonth($workspace->id, $month);

        // Snapshot bulanan kini dijumlahkan dari baris harian, jadi ini sekaligus
        // jadi regression check bahwa total tidak bergeser.
        $this->assertSame('3000000.00', $snapshot->total_income);
        $this->assertSame('650000.00', $snapshot->total_expense);
        $this->assertSame('400000.00', $snapshot->total_transfer);
        $this->assertSame('2350000.00', $snapshot->net_cash_flow);
        $this->assertSame(3, $snapshot->transaction_count);

        // Total harian harus sama dengan total bulanan — kalau tidak, salah satu
        // dari keduanya menghitung ulang dari sumber yang berbeda.
        $daily = DashboardDailySnapshot::allWorkspaces()
            ->where('workspace_id', $workspace->id)
            ->get();

        $this->assertSame(
            (float) $snapshot->total_income,
            (float) $daily->sum('total_income'),
        );
        $this->assertSame(
            (float) $snapshot->total_expense,
            (float) $daily->sum('total_expense'),
        );
    }

    public function test_recomputing_removes_daily_rows_whose_transactions_are_gone(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::parse('2026-09-01');

        $transaction = Transaction::factory()
            ->from($account)
            ->expense('75000.00')
            ->on('2026-09-05')
            ->create();

        $aggregator = app(DashboardAggregator::class);
        $aggregator->recomputeForMonth($workspace->id, $month);

        $this->assertSame(1, DashboardDailySnapshot::allWorkspaces()->where('workspace_id', $workspace->id)->count());

        $transaction->delete();
        $aggregator->recomputeForMonth($workspace->id, $month);

        // Upsert saja akan meninggalkan baris lama; tanggal tanpa transaksi harus
        // hilang supaya tabel tidak menumpuk baris yang tidak pernah dihitung ulang.
        $this->assertSame(0, DashboardDailySnapshot::allWorkspaces()->where('workspace_id', $workspace->id)->count());
    }

    public function test_the_daily_chart_has_one_point_per_day_of_the_month(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::parse('2026-09-01');

        // Baris harian sengaja dibangun dari transaksi + agregator, bukan di-seed
        // langsung ke tabel agregat: agregator adalah satu-satunya penulisnya, dan
        // di sini `QUEUE_CONNECTION` = sync sehingga job KPI ikut berjalan inline.
        Transaction::factory()->from($account)->income('3000000.00')->on('2026-09-02')->create();
        Transaction::factory()->from($account)->expense('650000.00')->on('2026-09-02')->create();

        app(DashboardAggregator::class)->recomputeForMonth($workspace->id, $month);

        $this->get(route('dashboard', ['month' => '2026-09']))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('daily_cash_flow.month', '2026-09')
                ->where('daily_cash_flow.days', 30)
                ->where('daily_cash_flow.is_pending', false)
                // September: 30 titik, dan hanya tanggal 2 yang punya data.
                ->has('daily_cash_flow.points', 30)
                ->where('daily_cash_flow.points.1.income', '3000000.00')
                ->where('daily_cash_flow.points.1.expense', '650000.00')
                ->where('daily_cash_flow.points.1.has_data', true)
                // Hari tanpa transaksi ikut ada supaya garis tidak berlubang.
                ->where('daily_cash_flow.points.0.income', '0.00')
                ->where('daily_cash_flow.points.0.has_data', false)
                ->where('daily_cash_flow.total_income', '3000000.00')
                ->where('daily_cash_flow.total_expense', '650000.00'),
            );
    }

    public function test_the_daily_chart_is_pending_until_the_aggregate_exists(): void
    {
        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        // Aggregate bulanan sudah ada (workspace lama), tapi agregat harian belum.
        DashboardSnapshot::factory()
            ->forWorkspace($workspace)
            ->forMonth(CarbonImmutable::now()->format('Y-m'))
            ->create();

        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Nol, bukan null: chart harus punya sumbu waktu penuh walau data
                // belum dihitung.
                ->where('daily_cash_flow.is_pending', true)
                ->where('daily_cash_flow.total_income', '0.00')
                ->has('daily_cash_flow.points', CarbonImmutable::now()->daysInMonth),
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Angka menyusul setelah transaksi disimpan
    |--------------------------------------------------------------------------
    | Di produksi job agregat berjalan di antrean, jadi dashboard bisa dibuka
    | SEBELUM job selesai. Antrean dipalsukan di sini supaya urutan itu terjadi.
    */

    public function test_opening_the_dashboard_before_the_job_finishes_does_not_pin_old_numbers(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::now()->format('Y-m');

        Transaction::factory()->forWorkspace($workspace)->from($account)
            ->expense('50000.00')->on($month.'-01')->create();
        app(DashboardAggregator::class)->recomputeForMonth($workspace->id, $month);

        Queue::fake();

        $this->recordExpense($account, '25000.00', $month.'-01');

        // Job belum jalan: angka lama, tapi halaman tahu harus memuat ulang.
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('is_refreshing', true)
            ->where('daily_cash_flow.total_expense', '50000.00'));

        $this->runQueuedAggregates();

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('is_refreshing', false)
            ->where('daily_cash_flow.total_expense', '75000.00'));
    }

    public function test_finishing_a_job_drops_numbers_cached_while_it_was_running(): void
    {
        [$workspace, $account] = $this->workspaceWithCash();
        $month = CarbonImmutable::now()->format('Y-m');

        Transaction::factory()->forWorkspace($workspace)->from($account)
            ->expense('50000.00')->on($month.'-01')->create();
        app(DashboardAggregator::class)->recomputeForMonth($workspace->id, $month);

        Queue::fake();

        // Cache terisi angka lama, lalu transaksi masuk tanpa event sehingga
        // tidak ada yang menghapus cache selain job itu sendiri.
        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('daily_cash_flow.total_expense', '50000.00'));
        Transaction::factory()->forWorkspace($workspace)->from($account)
            ->expense('40000.00')->on($month.'-01')->create();

        app()->call([new RecomputeDashboardSnapshotJob($workspace->id, $month), 'handle']);

        $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('daily_cash_flow.total_expense', '90000.00'));
    }

    public function test_a_transaction_saved_while_the_job_runs_keeps_the_page_refreshing(): void
    {
        [$workspace] = $this->workspaceWithCash();
        $cache = app(WorkspaceCache::class);

        $cache->markRefreshing($workspace->id, CacheContext::Dashboard, '2026-12');
        $seenByRunningJob = $cache->refreshToken($workspace->id, CacheContext::Dashboard, '2026-12');
        $cache->markRefreshing($workspace->id, CacheContext::Dashboard, '2026-12');

        $cache->finishRefreshing($workspace->id, CacheContext::Dashboard, '2026-12', $seenByRunningJob);

        $this->assertTrue($cache->isRefreshing($workspace->id, '2026-12'));
        $this->assertFalse($cache->isRefreshing($workspace->id, '2026-11'));
        $this->assertFalse($cache->isRefreshing($workspace->id + 1, '2026-12'));
    }

    private function recordExpense(Account $account, string $amount, string $date): void
    {
        $this->post(route('transactions.store'), [
            'account_id' => $account->id,
            'type' => 'expense',
            'amount' => $amount,
            'occurred_at' => $date,
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    /**
     * Jalankan job agregat yang tertahan di antrean palsu, termasuk job yang
     * baru diantrekan oleh job lain.
     */
    private function runQueuedAggregates(): void
    {
        foreach ([RecomputeDashboardSnapshotJob::class, RecomputeBudgetProgressJob::class, RecomputeFinancialHealthJob::class] as $class) {
            $jobs = Queue::pushed($class);
            $this->assertNotEmpty($jobs, $class.' tidak diantrekan.');

            foreach ($jobs as $job) {
                app()->call([$job, 'handle']);
            }
        }
    }

    /**
     * @return array{0: Workspace, 1: Account}
     */
    private function workspaceWithCash(): array
    {
        $user = User::factory()->withWorkspace()->create();
        $workspace = $user->workspaces()->sole();

        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id]);

        $account = Account::factory()->forWorkspace($workspace)->cash('Dompet Tunai')->create();

        return [$workspace, $account];
    }
}
