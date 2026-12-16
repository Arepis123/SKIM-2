<?php

namespace App\Models;

use Database\Factories\SignInFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A sign-in to SKIM, or one refused: Super Admin > Users shows when each user last signed in, from which browser, and
 * any wrong passwords. Recorded by App\Listeners\RecordSignIn and RecordFailedSignIn; kept for a year.
 */
class SignIn extends Model
{
    /** @use HasFactory<SignInFactory> */
    use HasFactory, MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    public const KEEP_MONTHS = 12;

    /**
     * Typed in, with an emailed code too (two-step sign-in on a new browser), or by "Remember me"; refused for a wrong
     * password or code, too many wrong passwords (Auth\Login), or a deactivated account.
     */
    public const OUTCOMES = [
        'password' => ['label' => 'Signed in', 'color' => 'green'],
        'code' => ['label' => 'Signed in with emailed code', 'color' => 'green'],
        'remembered' => ['label' => 'Signed in, remembered', 'color' => 'green'],
        'wrong_password' => ['label' => 'Wrong password', 'color' => 'red'],
        'wrong_code' => ['label' => 'Wrong code', 'color' => 'red'],
        'deactivated' => ['label' => 'Refused: deactivated', 'color' => 'zinc'],
        'locked' => ['label' => 'Locked: too many wrong passwords', 'color' => 'amber'],
    ];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Records an attempt from this request's browser. */
    public static function record(User $user, string $outcome): self
    {
        return static::create([
            'user_id' => $user->id,
            'outcome' => $outcome,
            'ip_address' => request()->ip(),
            'user_agent' => Str::limit((string) request()->userAgent(), 250, ''),
            'attempted_at' => now(),
        ]);
    }

    /** When SKIM began recording sign-ins: the oldest kept, or null before the first. */
    public static function recordedSince(): ?Carbon
    {
        $oldest = static::min('attempted_at');

        return $oldest ? Carbon::parse($oldest) : null;
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOMES[$this->outcome]['label'] ?? $this->outcome;
    }

    public function outcomeColor(): string
    {
        return self::OUTCOMES[$this->outcome]['color'] ?? 'zinc';
    }

    /** "Chrome on Windows", read from the browser's user agent: enough to tell one device from another. */
    public function browser(): string
    {
        $agent = (string) $this->user_agent;

        $browser = match (true) {
            str_contains($agent, 'Edg') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') || str_contains($agent, 'FxiOS/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };

        // iPads and Android say "Mac OS X" and "Linux" too, so they are asked first
        $system = match (true) {
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return match (true) {
            $browser && $system => "{$browser} on {$system}",
            default => $browser ?? $system ?? 'Unknown browser',
        };
    }

    /** Older than a year: removed by the daily model:prune (routes/console.php). */
    public function prunable(): Builder
    {
        return static::where('attempted_at', '<', now()->subMonths(self::KEEP_MONTHS));
    }
}
