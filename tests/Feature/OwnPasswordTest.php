<?php

namespace Tests\Feature;

use App\Filament\Pages\CompanySettingsPage;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

/** 25.12: kullanıcı kendi giriş şifresini Ayarlar → "Giriş şifresi" penceresinden değiştirir. */
class OwnPasswordTest extends TestCase
{
    use DatabaseTransactions;

    private function user(): User
    {
        $u = User::factory()->create(['password' => 'eski-sifre-1']);
        RateLimiter::clear('own-password:0:' . $u->id);
        $this->actingAs($u);

        return $u;
    }

    public function test_changes_own_password_with_current_password_and_logs_without_the_password(): void
    {
        $u = $this->user();

        Livewire::test(CompanySettingsPage::class)
            ->assertActionVisible('ownPassword')
            ->callAction('ownPassword', ['current_password' => 'eski-sifre-1', 'password' => 'yeni-sifre-22', 'password_confirmation' => 'yeni-sifre-22'])
            ->assertHasNoActionErrors()
            ->assertNotified('Şifren değişti');

        $this->assertTrue(Hash::check('yeni-sifre-22', $u->fresh()->password));
        $log = ActivityLog::where('subject_type', $u->activityType())->where('subject_id', $u->id)->latest('id')->first();
        $this->assertNotNull($log, 'İşlem Geçmişi izi');
        $this->assertStringNotContainsString('yeni-sifre-22', json_encode($log->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_wrong_current_password_short_or_mismatched_new_password_is_refused(): void
    {
        $u = $this->user();
        $page = fn () => Livewire::test(CompanySettingsPage::class);

        $page()->callAction('ownPassword', ['current_password' => 'yanlis', 'password' => 'yeni-sifre-22', 'password_confirmation' => 'yeni-sifre-22'])
            ->assertHasActionErrors(['current_password']);
        $page()->callAction('ownPassword', ['current_password' => 'eski-sifre-1', 'password' => 'kisa', 'password_confirmation' => 'kisa'])
            ->assertHasActionErrors(['password']);
        $page()->callAction('ownPassword', ['current_password' => 'eski-sifre-1', 'password' => 'yeni-sifre-22', 'password_confirmation' => 'baska-sifre-3'])
            ->assertHasActionErrors(['password_confirmation']);

        $this->assertTrue(Hash::check('eski-sifre-1', $u->fresh()->password), 'şifre değişmedi');
    }

    public function test_five_wrong_tries_lock_even_the_right_password_for_a_while(): void
    {
        $u = $this->user();
        $page = fn () => Livewire::test(CompanySettingsPage::class);
        foreach (range(1, 5) as $i) {
            $page()->callAction('ownPassword', ['current_password' => 'yanlis-' . $i, 'password' => 'yeni-sifre-22', 'password_confirmation' => 'yeni-sifre-22']);
        }
        $page()->callAction('ownPassword', ['current_password' => 'eski-sifre-1', 'password' => 'yeni-sifre-22', 'password_confirmation' => 'yeni-sifre-22'])
            ->assertHasActionErrors(['current_password']);

        $this->assertTrue(Hash::check('eski-sifre-1', $u->fresh()->password));
        RateLimiter::clear('own-password:0:' . $u->id);
    }
}
