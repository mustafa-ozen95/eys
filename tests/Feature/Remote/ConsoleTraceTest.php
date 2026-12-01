<?php

declare(strict_types=1);

namespace Tests\Feature\Remote;

use App\Enums\AccessType;
use App\Enums\UserStatus;
use App\Models\ConsoleSession;
use App\Models\Credential;
use App\Models\CredentialGroup;
use App\Models\OsUpdateState;
use App\Models\SubGroup;
use App\Models\User;
use App\Services\Authorization\UserPermissionResolver;
use App\Services\Remote\RemoteSessionStore;
use App\Services\Remote\TtydManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * KAPANIŞ HABERİ HER ZAMAN GELMEZ.
 *
 * Kullanıcı düğmeye basarsa, pencereyi kapatırsa ya da sekmeden çıkarsa
 * tarayıcı haber veriyor. Ama tarayıcı ÇÖKERSE, makine uykuya girerse ya da
 * ağ koparsa kimse haber veremez; o zamana kadar kayıtta "açıldı" satırı
 * olup "kapandı" satırı olmuyordu — bir oturumun ne zaman bittiği denetimde
 * hiç yazmıyordu.
 *
 * Bu testler izin her iki yoldan da kapandığını kanıtlar.
 */
final class ConsoleTraceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(['*/api/tokens' => Http::response(['authToken' => 'sahte', 'dataSource' => 'json'])]);

        $this->mock(TtydManager::class, function ($mock): void {
            $mock->shouldReceive('start')->andReturnUsing(function ($target, string $token): array {
                app(RemoteSessionStore::class)->reservePort(7501, $token);

                return ['port' => 7501, 'path' => '/ssh-proxy/7501/'];
            });

            $mock->shouldReceive('stop')->andReturnNull();
        });
    }

    public function test_acilan_oturum_ize_yazilir(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        $iz = ConsoleSession::query()->where('token', $jeton)->firstOrFail();

        $this->assertSame($user->id, $iz->user_id);
        $this->assertSame($credential->id, $iz->credential_id);
        $this->assertSame(7501, $iz->port);
        $this->assertNull($iz->closed_at);
    }

    public function test_kullanici_kapatinca_iz_kapanir(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        $this->actingAs($user)
            ->postJson(route('ajax.remote.disconnect'), ['token' => $jeton])
            ->assertOk();

        $iz = ConsoleSession::query()->where('token', $jeton)->firstOrFail();

        $this->assertNotNull($iz->closed_at);
        $this->assertSame('kullanici', $iz->closed_reason);
    }

    public function test_canli_tutma_izin_sesini_tazeler(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        ConsoleSession::query()->where('token', $jeton)->update(['last_seen_at' => now()->subMinutes(5)]);

        $this->actingAs($user)
            ->postJson(route('ajax.remote.keep-alive'), ['token' => $jeton])
            ->assertJsonPath('alive', true);

        $iz = ConsoleSession::query()->where('token', $jeton)->firstOrFail();

        $this->assertTrue($iz->last_seen_at->greaterThan(now()->subMinute()));
    }

    /** Konsol penceresi keep-alive ile yoklar: makinede kurulum başlarsa uyarı gelir. */
    public function test_canli_tutma_kurulum_uyarisini_dondurur(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        $this->actingAs($user)
            ->postJson(route('ajax.remote.keep-alive'), ['token' => $jeton])
            ->assertJsonPath('notice', null);

        OsUpdateState::create(['credential_id' => $credential->id, 'apply_status' => OsUpdateState::SURUYOR]);

        $this->actingAs($user)
            ->postJson(route('ajax.remote.keep-alive'), ['token' => $jeton])
            ->assertJsonPath('alive', true)
            ->assertJson(fn ($json) => $json->where('notice', fn ($m) => str_contains((string) $m, 'kuruluyor'))->etc());
    }

    /** Başkasının jetonuyla uyarı (makinenin durumu) okunamaz. */
    public function test_baskasinin_jetonu_uyari_dondurmez(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);
        OsUpdateState::create(['credential_id' => $credential->id, 'apply_status' => OsUpdateState::SURUYOR]);

        $this->actingAs(User::factory()->create(['status' => UserStatus::Active]))
            ->postJson(route('ajax.remote.keep-alive'), ['token' => $jeton])
            ->assertJsonPath('alive', false)
            ->assertJsonPath('notice', null);
    }

    /**
     * TARAYICI ÇÖKERSE: kimse haber vermez, izi zamanlayıcı kapatır.
     */
    public function test_sesi_kesilen_oturum_zamanlayiciyla_kapanir(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        /* Canlı tutma kesileli çok oldu: tarayıcı gitmiş. */
        ConsoleSession::query()->where('token', $jeton)->update(['last_seen_at' => now()->subMinutes(30)]);

        $this->artisan('console:prune')->assertSuccessful();

        $iz = ConsoleSession::query()->where('token', $jeton)->firstOrFail();

        $this->assertNotNull($iz->closed_at);
        $this->assertSame('dustu', $iz->closed_reason);

        /* Kayıt da düşer ve DÜŞEN kişinin adına yazılır. */
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'console_closed',
            'user_id' => $user->id,
        ]);
    }

    /** Süren oturuma dokunulmaz: bir saniyelik kesinti oturumu düşürmemeli. */
    public function test_suren_oturum_kapatilmaz(): void
    {
        [$user, $credential] = $this->hazirla();
        $jeton = $this->ac($user, $credential);

        $this->artisan('console:prune')->assertSuccessful();

        $this->assertNull(ConsoleSession::query()->where('token', $jeton)->value('closed_at'));
    }

    /** @return array{0: User, 1: Credential} */
    /**
     * Kayıtlar ekranı makineyi söyler: "Konsol açıldı: SSH (ssh)" hangi
     * makine olduğunu anlatmıyordu; birçok kaydın adı erişim türü.
     */
    public function test_konsol_kaydi_alt_grup_ve_adi_soyler(): void
    {
        [$user, $credential] = $this->hazirla();
        $alt = SubGroup::factory()->create(['credential_group_id' => $credential->credential_group_id, 'name' => 'NS1']);
        $credential->update(['name' => 'SSH', 'alt_grup_id' => $alt->id]);

        $jeton = $this->ac($user, $credential);
        $this->actingAs($user)->postJson(route('ajax.remote.disconnect'), ['token' => $jeton])->assertOk();

        $this->assertDatabaseHas('activity_logs', ['action' => 'console_opened', 'summary' => 'Konsol açıldı: NS1 - SSH (ssh)']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'console_closed', 'summary' => 'Konsol kapatıldı: NS1 - SSH (ssh)']);

        $dusen = $this->ac($user, $credential);
        ConsoleSession::query()->where('token', $dusen)->update(['last_seen_at' => now()->subMinutes(30)]);
        $this->artisan('console:prune')->assertSuccessful();

        $this->assertDatabaseHas('activity_logs', ['action' => 'console_closed', 'summary' => 'Konsol kapandı (bağlantı düştü): NS1 - SSH (ssh)']);
    }

    /** Alt grubu olmayan kayıtta grubun adı söylenir. */
    public function test_alt_grubu_olmayan_kayitta_grup_adi_soylenir(): void
    {
        [$user, $credential] = $this->hazirla();
        $credential->group->update(['name' => 'Sunucular']);
        $credential->update(['name' => 'SSH']);

        $this->ac($user, $credential);

        $this->assertDatabaseHas('activity_logs', ['action' => 'console_opened', 'summary' => 'Konsol açıldı: Sunucular - SSH (ssh)']);
    }

    private function hazirla(): array
    {
        $user = User::factory()->create(['status' => UserStatus::Active]);
        $group = CredentialGroup::factory()->create();

        $credential = Credential::factory()->for($group, 'group')->create([
            'access_type' => AccessType::Ssh,
            'host' => '192.0.2.40',
            'port' => 22,
            'username' => 'yonetici',
            'password' => 'gizli-parola',
        ]);

        app(UserPermissionResolver::class)->syncResource(
            $user,
            'credential_group',
            [],
            ['view' => [$group->getKey()], 'connect' => [$group->getKey()]],
        );

        return [$user->fresh(), $credential];
    }

    private function ac(User $user, Credential $credential): string
    {
        return $this->actingAs($user)
            ->postJson(route('ajax.remote.connect'), ['id' => $credential->uuid, 'reason' => 'bakim'])
            ->json('token');
    }
}
