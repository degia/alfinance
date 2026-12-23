<?php

namespace Tests\Feature;

use App\Enums\CardColor;
use App\Enums\CardDesign;
use App\Enums\WorkspaceRole;
use App\Models\Account;
use App\Models\User;
use App\Models\Workspace;
use App\Services\RemoteImages\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tampilan kartu akun: motif, background, dan logo.
 */
class AccountCardAppearanceTest extends TestCase
{
    use RefreshDatabase;

    /** PNG 1×1 transparan. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    /** @var array<string, array<int, string>> */
    private array $dns = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->mock(HostResolver::class, fn ($mock) => $mock->shouldReceive('resolve')
            ->andReturnUsing(fn (string $host): array => $this->dns[$host] ?? ['93.184.216.34']));
    }

    public function test_an_account_is_created_with_design_logo_and_background(): void
    {
        $workspace = $this->signIn();

        $this->post(route('accounts.store'), [
            ...$this->payload(),
            'card_design' => CardDesign::Kawung->value,
            'card_color' => CardColor::Teal->value,
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
            'background' => UploadedFile::fake()->image('bg.png', 856, 540),
        ])->assertSessionHasNoErrors();

        $account = Account::allWorkspaces()->sole();
        $directory = "workspaces/{$workspace->id}/accounts/{$account->id}";

        $this->assertSame(CardDesign::Kawung, $account->card_design);
        Storage::disk('local')->assertExists("{$directory}/{$account->card_logo}");
        Storage::disk('local')->assertExists("{$directory}/{$account->card_background}");

        $this->get(route('accounts.index'))->assertInertia(fn ($page) => $page
            ->where('accounts.0.card_design', 'kawung')
            ->where('accounts.0.card_color', 'teal')
            ->where('accounts.0.logo_url', fn (string $url): bool => str_starts_with($url, "/accounts/{$account->id}/images/logo?v=")));

        $this->get(route('accounts.images.show', [$account, 'logo']))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_images_are_replaced_kept_and_removed(): void
    {
        $workspace = $this->signIn();
        $account = Account::factory()->forWorkspace($workspace)->cash('Dompet')->create();

        $this->put(route('accounts.update', $account), [...$this->payload(), 'logo' => UploadedFile::fake()->image('a.png')]);
        $first = $account->fresh()->card_logo;

        // Simpan tanpa menyentuh logo: tetap ada.
        $this->put(route('accounts.update', $account), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame($first, $account->fresh()->card_logo);

        $this->put(route('accounts.update', $account), [...$this->payload(), 'logo' => UploadedFile::fake()->image('b.png')]);
        $this->assertNotSame($first, $account->fresh()->card_logo);
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->put(route('accounts.update', $account), [...$this->payload(), 'remove_logo' => true]);
        $this->assertNull($account->fresh()->card_logo);
        $this->assertCount(0, Storage::disk('local')->allFiles());
        $this->get(route('accounts.images.show', [$account, 'logo']))->assertNotFound();
    }

    public function test_invalid_appearance_is_rejected(): void
    {
        $this->signIn();

        $this->post(route('accounts.store'), [
            ...$this->payload(),
            'card_design' => 'tidak-ada',
            'card_color' => 'tidak-ada',
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'),
            'background' => UploadedFile::fake()->create('bg.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors(['card_design', 'card_color', 'logo', 'background']);
    }

    public function test_images_of_another_workspace_are_not_reachable(): void
    {
        $foreign = Account::factory()->forWorkspace(Workspace::factory()->create())->cash('Asing')->create();
        $foreign->forceFill(['card_logo' => 'logo-x.png'])->save();
        Storage::disk('local')->put("workspaces/{$foreign->workspace_id}/accounts/{$foreign->id}/logo-x.png", 'x');

        $workspace = $this->signIn();
        $this->get(route('accounts.images.show', [$foreign->id, 'logo']))->assertNotFound();

        // Nama berkas hasil impor backup tidak bisa keluar dari folder akunnya.
        $own = Account::factory()->forWorkspace($workspace)->cash('Milik')->create();
        $own->forceFill(['card_logo' => "../../../{$foreign->workspace_id}/accounts/{$foreign->id}/logo-x.png"])->save();
        $this->get(route('accounts.images.show', [$own, 'logo']))->assertNotFound();
    }

    public function test_a_direct_image_url_is_returned_as_a_preview(): void
    {
        $this->signIn();
        Http::fake(['https://cdn.example.com/logo.png' => Http::response($this->png())]);

        $this->fetchLogo('https://cdn.example.com/logo.png')
            ->assertOk()
            ->assertJson(['image' => 'data:image/png;base64,'.self::PNG]);
    }

    public function test_the_best_icon_of_a_website_is_used(): void
    {
        $this->signIn();
        Http::fake([
            'https://bank.example.com' => Http::response('', 301, ['Location' => 'https://www.bank.example.com/id/']),
            'https://www.bank.example.com/id/' => Http::response(
                '<html><head><link rel="shortcut icon" href="/small.ico"><link rel="apple-touch-icon" href="../touch.png"></head></html>',
            ),
            'https://www.bank.example.com/touch.png' => Http::response($this->png()),
        ]);

        // Tanpa https:// pun diterima.
        $this->fetchLogo('bank.example.com')->assertOk();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'small.ico'));
    }

    public function test_favicon_ico_is_the_fallback_when_the_page_refuses(): void
    {
        $this->signIn();
        Http::fake([
            'https://bank.example.com/favicon.ico' => Http::response($this->png()),
            'https://bank.example.com*' => Http::response('', 403),
        ]);

        $this->fetchLogo('https://bank.example.com/')->assertOk();
    }

    public function test_a_page_without_an_icon_reports_a_clear_error(): void
    {
        $this->signIn();
        Http::fake([
            '*/favicon.ico' => Http::response('', 404),
            '*' => Http::response('<html><body>Halo</body></html>'),
        ]);

        $this->fetchLogo('https://bank.example.com')->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    #[DataProvider('unsafeUrls')]
    public function test_internal_addresses_are_never_requested(string $url): void
    {
        $this->signIn();
        $this->dns = [
            'intern.example.com' => ['172.18.0.5'],
            'loop.example.com' => ['93.184.216.34', '127.0.0.1'],
            'meta.example.com' => ['169.254.169.254'],
            'cgnat.example.com' => ['100.64.0.1'],
        ];
        Http::fake();

        $this->fetchLogo($url)->assertUnprocessable()->assertJsonValidationErrors('url');

        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafeUrls(): array
    {
        return [
            'ip privat' => ['http://192.168.1.1/logo.png'],
            'loopback' => ['http://127.0.0.1/'],
            'ip desimal' => ['http://2130706433/'],
            'ip heksadesimal' => ['http://0x7f.1/'],
            'ipv6' => ['http://[::1]/'],
            'nama layanan docker' => ['http://redis/'],
            'localhost' => ['http://localhost/'],
            'port lain' => ['http://bank.example.com:6379/'],
            'berkas lokal' => ['file:///etc/passwd'],
            'kredensial' => ['https://user:pass@bank.example.com/'],
            'dns ke ip privat' => ['https://intern.example.com/'],
            'dns campuran' => ['https://loop.example.com/'],
            'metadata cloud' => ['https://meta.example.com/'],
            'cgnat' => ['https://cgnat.example.com/'],
        ];
    }

    public function test_redirects_and_icons_to_internal_addresses_are_blocked(): void
    {
        $this->signIn();
        $this->dns = ['intern.example.com' => ['10.0.0.5']];
        Http::fake([
            'https://pindah.example.com' => Http::response('', 302, ['Location' => 'http://intern.example.com/rahasia.png']),
            'https://ikon.example.com' => Http::response('<link rel="icon" href="http://intern.example.com/rahasia.png">'),
            '*/favicon.ico' => Http::response('', 404),
        ]);

        $this->fetchLogo('https://pindah.example.com')->assertUnprocessable();
        $this->fetchLogo('https://ikon.example.com')->assertUnprocessable();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'intern.example.com'));
    }

    public function test_viewers_cannot_fetch_logos(): void
    {
        $this->signIn(WorkspaceRole::Viewer);
        Http::fake();

        $this->fetchLogo('https://bank.example.com')->assertForbidden();

        Http::assertNothingSent();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return ['name' => 'Dompet', 'type' => 'cash', 'initial_balance' => '1000'];
    }

    private function png(): string
    {
        return (string) base64_decode(self::PNG, true);
    }

    private function fetchLogo(string $url): TestResponse
    {
        Http::preventStrayRequests();

        return $this->postJson(route('accounts.fetch-logo'), ['url' => $url]);
    }

    private function signIn(WorkspaceRole $role = WorkspaceRole::Owner): Workspace
    {
        $user = User::factory()->withWorkspace('Uji', $role)->create();
        $workspace = $user->workspaces()->sole();
        $this->actingAs($user)->withSession(['workspace_id' => $workspace->id]);

        return $workspace;
    }
}
