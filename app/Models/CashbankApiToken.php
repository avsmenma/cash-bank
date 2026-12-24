<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class CashbankApiToken extends Model
{
    protected $table = 'cashbank_api_tokens';

    protected $fillable = [
        'user_id',
        'name',
        'token_hash',
        'abilities',
        'ip_address',
        'user_agent',
        'last_used_at',
        'expires_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected $casts = [
        'abilities' => 'array',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Issue a new cryptographically random Bearer token (SHA-256 stored).
     *
     * @param  array<int, string>  $abilities
     * @return array{token: self, plain_text_token: string}
     */
    public static function issue(
        User $user,
        string $deviceName = 'CashBank Desktop',
        array $abilities = ['desktop:cashbank'],
        ?string $ip = null,
        ?string $userAgent = null,
        int $ttlDays = 30
    ): array {
        $rawSecret = bin2hex(random_bytes(32));
        $hash = hash('sha256', $rawSecret);

        $record = static::create([
            'user_id' => $user->id,
            'name' => Str::limit(trim($deviceName) ?: 'CashBank Desktop', 120, ''),
            'token_hash' => $hash,
            'abilities' => $abilities,
            'ip_address' => $ip,
            'user_agent' => $userAgent ? Str::limit($userAgent, 255, '') : null,
            'last_used_at' => now(),
            'expires_at' => now()->addDays($ttlDays),
        ]);

        return [
            'token' => $record,
            'plain_text_token' => $record->id . '|' . $rawSecret,
        ];
    }

    public static function findValidToken(string $plainTextToken): ?self
    {
        $plainTextToken = trim($plainTextToken);
        if ($plainTextToken === '') {
            return null;
        }

        $id = null;
        $secret = $plainTextToken;

        if (str_contains($plainTextToken, '|')) {
            [$idPart, $secret] = explode('|', $plainTextToken, 2);
            if (!ctype_digit($idPart) || $secret === '') {
                return null;
            }
            $id = (int) $idPart;
        }

        $hash = hash('sha256', $secret);
        $query = static::with(['user.bankTujuan'])->where('token_hash', $hash);
        if ($id !== null) {
            $query->where('id', $id);
        }

        $record = $query->first();
        if (!$record) {
            return null;
        }

        if ($record->expires_at !== null && $record->expires_at->isPast()) {
            $record->delete();
            return null;
        }

        if (!$record->user) {
            $record->delete();
            return null;
        }

        return $record;
    }

    public function touchLastUsed(): void
    {
        if ($this->last_used_at === null || $this->last_used_at->diffInMinutes(now()) >= 5) {
            $this->forceFill(['last_used_at' => now()])->saveQuietly();
        }
    }
}
