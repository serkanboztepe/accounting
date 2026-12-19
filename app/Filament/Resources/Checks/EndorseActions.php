<?php

namespace App\Filament\Resources\Checks;

use App\Models\Check;
use App\Models\Party;
use App\Services\Agent\Ops\AgentCard;
use App\Support\CheckEndorsement;
use App\Support\Money;
use App\Support\PartyStatement;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Çekler listesinde "Ciro et" (satır) / "Seçilenleri ciro et" (toplu) / "Ciroyu geri al" (kullanıcı 19.12). Pencere: kime, ne zaman,
 * not; altında ne olacağı (çekler + kişinin bakiyesi önce → sonra). Yazma CheckEndorsement'ta — WhatsApp ile aynı yol.
 */
final class EndorseActions
{
    public static function single(): Action
    {
        return Action::make('endorse')->label('Ciro et')->icon(Heroicon::OutlinedArrowUturnRight)->color('info')
            ->visible(fn (Check $record) => CheckEndorsement::canEndorse($record))
            ->modalHeading('Çeki ciro et')
            ->modalSubmitActionLabel('Ciro et')
            ->fillForm(fn (Check $record) => ['check_ids' => [$record->id], 'date' => now('Europe/Istanbul')->toDateString()])
            ->schema(self::form())
            ->action(fn (array $data) => self::run($data));
    }

    public static function bulk(): BulkAction
    {
        return BulkAction::make('endorseSelected')->label('Seçilenleri ciro et')->icon(Heroicon::OutlinedArrowUturnRight)->color('info')
            ->visible(fn () => CheckEndorsement::anyInHand())
            ->modalHeading('Seçilen çekleri ciro et')
            ->modalSubmitActionLabel('Ciro et')
            ->fillForm(fn (Collection $records) => ['check_ids' => $records->filter(fn (Check $c) => CheckEndorsement::canEndorse($c))->pluck('id')->all(),
                'date' => now('Europe/Istanbul')->toDateString()])
            ->schema(self::form())
            ->action(fn (array $data) => self::run($data))
            ->deselectRecordsAfterCompletion();
    }

    public static function undo(): Action
    {
        return Action::make('undoEndorse')->label('Ciroyu geri al')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
            ->visible(fn (Check $record) => $record->status === CheckEndorsement::STATUS)
            ->requiresConfirmation()
            ->modalHeading('Ciroyu geri al')
            ->modalDescription(fn (Check $record) => 'Çek yeniden elinde görünür; ' . ($record->endorsedEntry?->party?->name ?? 'karşı taraf')
                . ' hesabına yazılan ' . Money::format((float) $record->amount) . ' ₺ ödeme silinir.')
            ->action(function (Check $record) {
                CheckEndorsement::undo($record);
                Notification::make()->success()->title('Ciro geri alındı')->send();
            });
    }

    private static function form(): array
    {
        return [
            Hidden::make('check_ids'),
            Select::make('party_id')->label('Kime verdin?')
                ->options(fn () => Party::orderBy('name')->pluck('name', 'id'))
                ->searchable()->required()->live()
                ->createOptionForm([TextInput::make('name')->label('Ad')->required()->maxLength(255)])
                ->createOptionUsing(fn (array $data) => Party::create(['name' => trim($data['name'])])->id),
            DatePicker::make('date')->label('Ne zaman verdin?')->required()->live()
                ->helperText('Çekin vadesi değişmez; bu tarih ödemenin hesaba yazılacağı gündür.'),
            TextInput::make('note')->label('Not')->placeholder('ör. asansör hesabına')->maxLength(200),
            Placeholder::make('preview')->hiddenLabel()->content(fn (Get $get) => self::preview((array) $get('check_ids'), $get('party_id'))),
        ];
    }

    /** Pencerenin altındaki özet: çekler + kişinin bakiyesi önce → sonra; çeki bize veren kişiye geri veriliyorsa uyarı. */
    public static function preview(array $ids, mixed $partyId): HtmlString
    {
        $checks = Check::with('party')->whereKey($ids)->orderBy('due_date')->get();
        if ($checks->isEmpty()) {
            return new HtmlString('<span style="color:#b45309">Seçilenler arasında elde duran çek yok — yalnız elindeki (alınmış) çekler ciro edilir.</span>');
        }
        $lines = $checks->map(fn (Check $c) => e(trim(($c->party?->name ? $c->party->name . ' çeki ' : 'Çek ') . ($c->check_number ? $c->check_number . ' ' : '')
            . '· vade ' . $c->due_date?->format('d.m.Y') . ' · ' . Money::format((float) $c->amount) . ' ₺')));
        $total = (float) $checks->sum('amount');
        $html = $lines->implode('<br>') . ($checks->count() > 1 ? '<br><b>Toplam: ' . Money::format($total) . ' ₺</b>' : '');
        if ($party = $partyId ? Party::find($partyId) : null) {
            $before = round((float) PartyStatement::build($party)['balance'], 2);
            $html .= '<br><br>📒 ' . e($party->name) . ': ' . e(AgentCard::phrase($before)) . ' → <b>' . e(AgentCard::phrase($before + $total)) . '</b>';
            if ($checks->contains(fn (Check $c) => (int) $c->party_id === (int) $party->id)) {
                $html .= '<br><span style="color:#b45309">⚠️ Bu çeki zaten ' . e($party->name) . '\'den aldın. Geri mi veriyorsun?</span>';
            }
        }

        return new HtmlString($html);
    }

    private static function run(array $data): void
    {
        $party = Party::findOrFail($data['party_id']);
        $checks = Check::whereKey((array) ($data['check_ids'] ?? []))->get()->filter(fn (Check $c) => CheckEndorsement::canEndorse($c));
        if ($checks->isEmpty()) {
            Notification::make()->warning()->title('Elde duran çek seçilmedi')->send();

            return;
        }
        try {
            CheckEndorsement::endorse($checks, $party, $data['date'] ?? null, $data['note'] ?? null);
        } catch (\InvalidArgumentException $e) {
            Notification::make()->danger()->title('Ciro yapılamadı')->body($e->getMessage())->send();

            return;
        }
        Notification::make()->success()->title($checks->count() . ' çek ciro edildi → ' . $party->name)
            ->body(Money::format((float) $checks->sum('amount')) . ' ₺ ödeme ' . $party->name . ' hesabına yazıldı.')->send();
    }
}
