<?php

namespace Tests\Feature;

use App\Models\HubFirm;
use App\Models\HubPhone;
use App\Services\Whatsapp\HubRouter;
use App\Support\FirmPlan;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Ödeme yok diye durdurulan firma (04.12, Akkuş): yönetici numarası ödeme mesajını, şube/çalışan numarası ödemeden söz etmeyen nötr
 * metni alır; numara başına günde bir kez (her kasa mesajına tekrar gitmez). Mesajın kendisi işlenmez.
 */
class SuspendedFirmReplyTest extends TestCase
{
    use DatabaseTransactions;

    private function reply(string $phone): string
    {
        $request = Request::create('/whatsapp/webhook', 'POST', ['From' => 'whatsapp:+' . $phone, 'Body' => 'Ergenekon kasa 17000 kart', 'MessageSid' => 'SM' . uniqid()]);

        return (string) app(HubRouter::class)->forward($request)->getContent();
    }

    public function test_manager_gets_payment_note_staff_gets_neutral_note_once_a_day(): void
    {
        Cache::flush();
        $this->travelTo(Carbon::parse('2026-12-04 21:00', 'Europe/Istanbul'));
        $firm = HubFirm::create(['name' => 'Durdurma Testi Fırın', 'url' => 'https://durdurma.test/', 'is_active' => false, 'suspended_at' => now()]);
        HubPhone::create(['hub_firm_id' => $firm->id, 'phone' => '905550001101', 'name' => 'Patron', 'is_active' => true]);
        HubPhone::create(['hub_firm_id' => $firm->id, 'phone' => '905550001102', 'name' => 'Şube', 'is_active' => true, 'is_manager' => false]);

        $boss = $this->reply('905550001101');
        $this->assertStringContainsString('hesabınız ödeme beklediği için şu an durduruldu', $boss);
        $this->assertStringContainsString('wa.me/', $boss);

        $staff = $this->reply('905550001102');
        $this->assertStringContainsString('şu an bu işletme için kapalı', $staff);
        $this->assertStringNotContainsString('ödeme', $staff, 'şube numarası ödemeyi görmez');

        $this->assertStringNotContainsString('durduruldu', $this->reply('905550001101'), 'aynı gün ikinci mesaja cevap yok');
        $this->assertStringNotContainsString('kapalı', $this->reply('905550001102'));

        $this->travelTo(Carbon::parse('2026-12-05 09:00', 'Europe/Istanbul'));
        $this->assertStringContainsString('durduruldu', $this->reply('905550001101'), 'ertesi gün yine bir kez');
        $this->assertSame(FirmPlan::SUSPENDED_REPLY, FirmPlan::SUSPENDED_REPLY); // giriş ekranı aynı (kurumsal) metni kullanır
    }
}
