<?php

namespace App\Filament\Pages;

use App\Models\CompanySettings;
use App\Support\CariLock;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class CompanySettingsPage extends Page implements HasSchemas
{
    use InteractsWithSchemas;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|\UnitEnum|null $navigationGroup = 'Sistem';

    /** Sol menüde değil, sağ üstteki profil menüsünde (AdminPanelProvider::userMenuItems) — menü kalabalık etmesin. */
    protected static bool $shouldRegisterNavigation = false;

    protected static ?int $navigationSort = 9;

    protected static ?string $title = 'Ayarlar';

    protected static ?string $navigationLabel = 'Ayarlar';

    protected string $view = 'filament.pages.company-settings';

    public array $data = [];

    public function mount(): void
    {
        $this->form->fill(CompanySettings::current()->only([
            'title', 'address', 'phone', 'email', 'tax_office', 'tax_number',
            'quote_template', 'contract_template',
        ]));
    }

    public function form(Schema $schema): Schema
    {
        $placeholderHint = 'Kullanılabilir yer tutucular: '
            . '<<firma_ad>>, <<firma_adres>>, <<firma_telefon>>, <<firma_vergi>>, '
            . '<<cari_ad>>, <<baslik>>, <<tarih>>, <<gecerlilik>>, <<proje_ad>>, '
            . '<<kalem_tablosu>>, <<toplam>>, <<odeme_plani>>, <<imza_alani>>';

        return $schema
            ->components([
                Section::make('Firma Bilgileri')
                    ->description('Çıktıların (teklif/sözleşme) üst başlığında görünür. "Biz kimiz."')
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label('Ünvan')
                            ->maxLength(255)
                            ->columnSpanFull(),
                        TextInput::make('address')->label('Adres')->maxLength(255)->columnSpanFull(),
                        TextInput::make('phone')->label('Telefon')->maxLength(255),
                        TextInput::make('email')->label('E-posta')->maxLength(255),
                        TextInput::make('tax_office')->label('Vergi Dairesi')->maxLength(255),
                        TextInput::make('tax_number')->label('Vergi No')->maxLength(255),
                    ]),

                Section::make('Teklif Şablonu')
                    ->description($placeholderHint)
                    ->visible(fn (): bool => (bool) \App\Support\Features::quotes())
                    ->schema([
                        Textarea::make('quote_template')
                            ->label('Teklif çıktı metni')
                            ->rows(8)
                            ->columnSpanFull(),
                    ]),

                Section::make('Sözleşme Şablonu')
                    ->description($placeholderHint)
                    ->visible(fn (): bool => (bool) (\App\Support\Features::contracts()
                        || \App\Support\Features::salesContracts()
                        || \App\Support\Features::purchaseContracts()))
                    ->schema([
                        Textarea::make('contract_template')
                            ->label('Sözleşme çıktı metni')
                            ->rows(8)
                            ->columnSpanFull(),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->passwordAction(),
            $this->cariPinAction(),
            Action::make('save')
                ->label('Kaydet')
                ->icon(Heroicon::OutlinedCheck)
                ->action('save'),
        ];
    }

    /**
     * Kullanıcının kendi giriş şifresi (25.12): mevcut şifre şart, 5 yanlışta 5 dk bekleme. E-posta değişmez (giriş firmayı
     * e-postadan bulur — hub'dan). Şifre yalnız bu firmanın kullanıcısında değişir; İşlem Geçmişi'ne User kaydı iz bırakır
     * (şifrenin kendisi değil). AuthenticateSession: bu oturumun izi yenilenir, diğer cihazlardaki oturumlar kapanır.
     */
    private function passwordAction(): Action
    {
        $key = fn (): string => 'own-password:' . (\App\Tenancy\Tenancy::current()?->id ?? 0) . ':' . auth()->id();
        $input = fn (string $name, string $label, string $autocomplete) => TextInput::make($name)
            ->label($label)
            ->password()
            ->revealable()
            ->required()
            ->extraInputAttributes(['autocomplete' => $autocomplete]);

        return Action::make('ownPassword')
            ->label('Giriş şifresi')
            ->icon(Heroicon::OutlinedKey)
            ->color('gray')
            ->modalHeading('Giriş şifreni değiştir')
            ->modalDescription('Panele girerken kullandığın şifre. Değişince başka cihazlardaki açık oturumlar kapanır.')
            ->modalSubmitActionLabel('Değiştir')
            ->modalWidth('md')
            ->schema([
                $input('current_password', 'Şu anki şifre', 'current-password')
                    ->rule(fn () => function (string $attribute, $value, Closure $fail) use ($key) {
                        if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($key(), 5)) {
                            $fail('Çok fazla yanlış deneme. ' . ceil(\Illuminate\Support\Facades\RateLimiter::availableIn($key()) / 60) . ' dakika sonra tekrar dene.');

                            return;
                        }
                        if (! \Illuminate\Support\Facades\Hash::check((string) $value, (string) auth()->user()->getAuthPassword())) {
                            \Illuminate\Support\Facades\RateLimiter::hit($key(), 300);
                            $fail('Şu anki şifre yanlış.');
                        }
                    }),
                $input('password', 'Yeni şifre', 'new-password')
                    ->minLength(8)
                    ->different('current_password')
                    ->validationMessages(['min' => 'Yeni şifre en az 8 karakter olmalı.', 'different' => 'Yeni şifre eskisiyle aynı olamaz.']),
                $input('password_confirmation', 'Yeni şifre (tekrar)', 'new-password')
                    ->same('password')
                    ->validationMessages(['same' => 'İki şifre aynı değil.']),
            ])
            ->action(function (array $data) use ($key): void {
                $user = auth()->user();
                $user->update(['password' => $data['password']]);
                \Illuminate\Support\Facades\RateLimiter::clear($key());
                if (request()->hasSession()) {
                    request()->session()->put('password_hash_' . \Filament\Facades\Filament::getAuthGuard(), $user->fresh()->getAuthPassword());
                }

                Notification::make()->success()->title('Şifren değişti')->body('Bir sonraki girişte yeni şifreni kullan.')->send();
            });
    }

    /** Cari kilidi PIN'i — sadece CARI_LOCK açık kurulumlarda. Değiştirmek için mevcut PIN şart. */
    private function cariPinAction(): Action
    {
        // type=text + gizleme: tarayıcı kayıtlı şifre önermesin/kaydetmesin.
        $pinInput = fn (string $name, string $label) => TextInput::make($name)
            ->label($label)
            ->required()
            ->extraInputAttributes([
                'inputmode' => 'numeric',
                'autocomplete' => 'off',
                'data-1p-ignore' => '',
                'data-lpignore' => 'true',
                'style' => '-webkit-text-security: disc; letter-spacing: .3em;',
            ]);

        return Action::make('cariPin')
            ->label('Kişiler kilidi (PIN)')
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('gray')
            ->visible(fn (): bool => CariLock::enabled())
            ->modalHeading(fn (): string => CariLock::hasPin() ? 'Kilit PIN\'ini değiştir' : 'Kilit PIN\'i belirle')
            ->modalDescription('Kişiler ve Firmalar kilitliyken bu PIN sorulur. 4–6 haneli bir sayı olsun.')
            ->modalSubmitActionLabel('Kaydet')
            ->schema(fn (): array => array_values(array_filter([
                CariLock::hasPin()
                    ? $pinInput('current_pin', 'Mevcut PIN')
                        ->rule(fn () => function (string $attribute, $value, Closure $fail) {
                            if (! CariLock::attemptPin((string) $value)) {
                                $fail(CariLock::lastAttemptMessage());
                            }
                        })
                    : null,
                $pinInput('pin', 'Yeni PIN')
                    ->regex('/^\d{4,6}$/')
                    ->validationMessages(['regex' => 'PIN 4–6 haneli bir sayı olmalı.']),
                $pinInput('pin_confirmation', 'Yeni PIN (tekrar)')
                    ->same('pin')
                    ->validationMessages(['same' => 'İki PIN aynı değil.']),
            ])))
            ->action(function (array $data): void {
                CariLock::setPin($data['pin']);
                CariLock::touch();

                Notification::make()->success()->title('PIN kaydedildi')->send();
            });
    }

    public function save(): void
    {
        CompanySettings::current()->update($this->form->getState());

        Notification::make()
            ->success()
            ->title('Ayarlar kaydedildi')
            ->send();
    }
}
