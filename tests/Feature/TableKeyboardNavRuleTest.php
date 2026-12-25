<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * UX kuralı (kullanıcı 25.12): satır satır girilen her tablo (Repeater->table) satış kalemlerindeki yön tuşlarını taşır —
 * ↑ ↓ satır, ← → hücre, Enter listeyi açar, son satırda ↓ yeni satır (TradeLines::keyboardNav). Yeni tablo eklenince bu test
 * hatırlatır. İstisna yalnız bilerek: aşağıdaki listede gerekçesiyle.
 */
class TableKeyboardNavRuleTest extends TestCase
{
    /** dosya => gerekçe */
    private const EXEMPT = [
        'app/Filament/Resources/PropertyTaxProjects/Pages/DeclarationBuilder.php' => 'Emlak beyanı (Yıldız canlı kullanıyor) — eklenmesi kullanıcıya soruldu, karar bekliyor',
    ];

    public function test_every_table_repeater_has_keyboard_navigation(): void
    {
        $missing = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app')));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $rel = str_replace(base_path() . '/', '', $file->getPathname());
            if (isset(self::EXEMPT[$rel])) {
                continue;
            }
            $code = file_get_contents($file->getPathname());
            // Her Repeater::make( … zincirinin (bir sonraki Repeater::make'e ya da dosya sonuna kadar) içinde ->table([ varsa keyboardNav da olmalı.
            $chunks = preg_split('/(?=Repeater::make\()/', $code);
            foreach (array_slice($chunks, 1) as $chunk) {
                if (str_contains($chunk, '->table([') && ! str_contains($chunk, 'keyboardNav()')) {
                    preg_match('/Repeater::make\(([^)]*)\)/', $chunk, $m);
                    $missing[] = $rel . ' ' . ($m[1] ?? '?');
                }
            }
        }

        $this->assertSame([], $missing, "Yön tuşları eksik tablo(lar): ->extraAttributes(TradeLines::keyboardNav()) ekle.\n" . implode("\n", $missing));
    }
}
