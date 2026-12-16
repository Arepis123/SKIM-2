<?php

namespace App\Models;

use Database\Factories\TrustedBrowserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * A browser a user signed in on with an emailed code (two-step sign-in, Auth\Login), trusted for DAYS days: no code
 * there until then. The browser keeps a random token in a cookie of its own for each user; only the token's hash is
 * kept here. "Sign out everywhere" forgets them all. Pruned once expired.
 */
class TrustedBrowser extends Model
{
    /** @use HasFactory<TrustedBrowserFactory> */
    use HasFactory, MassPrunable;

    public const DAYS = 30;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The cookie with this browser's token for $user: one each, so people sharing a computer each have their own. */
    public static function cookieName(User $user): string
    {
        return 'skim_trusted_'.$user->id;
    }

    /** Whether the browser making $request is still trusted for $user; noted as used if so. */
    public static function trusts(User $user, Request $request): bool
    {
        $token = $request->cookie(self::cookieName($user));

        if (! is_string($token) || $token === '') {
            return false;
        }

        $browser = static::where('user_id', $user->id)
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->first();

        $browser?->update(['last_used_at' => now()]);

        return $browser !== null;
    }

    /** Trusts the browser making $request for $user for DAYS days. */
    public static function trust(User $user, Request $request): void
    {
        $token = Str::random(64);

        static::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'last_used_at' => now(),
            'expires_at' => now()->addDays(self::DAYS),
        ]);

        Cookie::queue(self::cookieName($user), $token, self::DAYS * 24 * 60);
    }

    public function prunable(): Builder
    {
        return static::where('expires_at', '<=', now());
    }
}
