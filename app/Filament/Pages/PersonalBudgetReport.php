<?php

namespace App\Filament\Pages;

use App\Support\PersonalBudget;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** Kişisel hesap "Aylık Durum": gelir − gider = kalan, son 12 ay + seçili ayın dağılımı. Hub'da "Kişisel hesap" açıksa görünür. */
class PersonalBudgetReport extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static string|\UnitEnum|null $navigationGroup = 'Raporlar';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Aylık Durum';

    protected static ?string $navigationLabel = 'Aylık Durum';

    protected static ?string $slug = 'aylik-durum';

    protected string $view = 'filament.pages.personal-budget';

    /** Seçili ay (0 = bu ay, 1 = geçen ay …) — tablodaki aya tıklayınca dağılım o ayı gösterir. */
    public int $selected = 0;

    public static function canAccess(): bool
    {
        return \App\Support\Features::personalBudget();
    }

    public function getMonths(): array
    {
        return PersonalBudget::lastMonths(12);
    }

    public function select(int $index): void
    {
        $this->selected = max(0, min(11, $index));
    }
}
