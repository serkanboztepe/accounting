<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends Model
{
    use Concerns\LogsActivity;

    public function activityAction(): string
    {
        return 'Birim';
    }

    public function activitySummary(): ?string
    {
        return $this->name;
    }

    public function activityDetails(): array
    {
        return \App\Models\ActivityLog::compact(['Ad' => $this->name, 'Kod' => $this->code]);
    }

    use HasFactory;

    protected $fillable = [
        'name',
        'code',
    ];

    /** Adıyla bulur (büyük/küçük harf fark etmez), yoksa ekler — kod addan türetilir, çakışırsa sayı eklenir. */
    public static function findOrCreateByName(string $name): self
    {
        $name = trim($name);
        $found = static::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($found) {
            return $found;
        }
        $base = str($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '')->limit(20, '')->value() ?: 'birim';
        $code = $base;
        for ($i = 2; static::where('code', $code)->exists(); $i++) {
            $code = $base . $i;
        }

        return static::create(['name' => $name, 'code' => $code]);
    }

}
