<?php

namespace App\Console\Commands;

use App\Models\HubFirm;
use App\Support\PaymentReminder;
use Illuminate\Console\Command;

/** Abonelik ödeme hatırlatması — merkezden, her gün 10:00 (İstanbul). Bkz. PaymentReminder. */
class SendPaymentReminders extends Command
{
    protected $signature = 'hub:payment-reminders {--dry : Göndermeden ne gideceğini yaz}';

    protected $description = 'Ödeme günü gelen/geciken aboneliklere hatırlatma (hub\'da "Ödeme hatırlatması" açık firmalar)';

    public function handle(): int
    {
        foreach (HubFirm::where('is_active', true)->whereNull('suspended_at')->orderBy('id')->get() as $firm) {
            if (! ($s = PaymentReminder::stageFor($firm))) {
                continue;
            }
            [$stage, $p, $late] = $s;
            $this->line("{$firm->name}: {$stage} (gecikme {$late} gün)");
            if ($this->option('dry')) {
                continue;
            }
            if ($stage === PaymentReminder::OWNER) {
                $this->line(PaymentReminder::notifyOwner($firm, $p, $late) ? '  ✓ yöneticiye' : '  ✗ yöneticiye gönderilemedi');

                continue;
            }
            $r = PaymentReminder::sendToCustomer($firm, $p, $stage);
            foreach ($r['sent'] as $phone) {
                $this->line("  ✓ {$phone}");
            }
            foreach ($r['skipped'] as $phone => $why) {
                $this->line("  ✗ {$phone}: {$why}");
            }
        }

        return self::SUCCESS;
    }
}
