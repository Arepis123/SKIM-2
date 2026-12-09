<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

#[Fillable(['name', 'email', 'role', 'position', 'password', 'avatar_path', 'notification_preferences', 'menu_layout'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'notification_preferences' => 'array',
        ];
    }

    /**
     * Two-letter initials for avatars (e.g. "Test User" -> "TU").
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn (string $word) => Str::upper(Str::substr($word, 0, 1)))
            ->implode('');
    }

    /**
     * Public URL of the uploaded profile picture, or null to fall back to initials.
     */
    public function avatarUrl(): ?string
    {
        // asset() follows the current host/port, unlike Storage::url() which uses APP_URL.
        return $this->avatar_path ? asset('storage/'.$this->avatar_path) : null;
    }

    /**
     * Email notification options shown on the Settings page, with their defaults.
     * "security" is always on and cannot be turned off.
     */
    public const NOTIFICATION_DEFAULTS = [
        'applications' => true,
        'reminders' => true,
        'announcements' => false,
        'security' => true,
    ];

    /** Saved preferences merged over the defaults. */
    public function notificationPreferences(): array
    {
        return array_merge(self::NOTIFICATION_DEFAULTS, $this->notification_preferences ?? [], ['security' => true]);
    }

    /** Settings > Menu: how the menu is shown. Saved to the account, so it follows the user to any device. */
    public const MENU_LAYOUTS = [
        'sidebar' => 'Sidebar',
        'boxes' => 'Boxes',
    ];

    /**
     * Boxes: no sidebar, only the header; Home shows the modules as large boxes.
     * Management have only the Dashboard, so they keep the sidebar.
     */
    public function usesBoxMenu(): bool
    {
        return $this->menu_layout === 'boxes' && ! $this->isManagement();
    }

    public const ROLE_MANAGEMENT = 'management';

    public const ROLE_STAFF = 'staff';

    public const ROLE_SUPER_ADMIN = 'super_admin';

    /** Management can only view the Dashboard. */
    public function isManagement(): bool
    {
        return $this->role === self::ROLE_MANAGEMENT;
    }

    /** Super Admin can do everything: staff pages, the Dashboard and the Super Admin menu. */
    public function isSuperAdmin(): bool
    {
        return $this->role === self::ROLE_SUPER_ADMIN;
    }

    /** Staff positions with a step in the VDR approval chain (the CEO's step is Management's). */
    public const POSITIONS = [
        'operation' => 'Operation',
        'operation_assistant' => 'Operation Assistant',
        'hou_operation' => 'HOU Operation',
        'finance' => 'Finance',
    ];

    public function positionLabel(): ?string
    {
        return self::POSITIONS[$this->position] ?? null;
    }

    /** Staff in a position (to notify them of a VDR step waiting for them). */
    public static function inPosition(string $position)
    {
        return static::where('role', self::ROLE_STAFF)->where('position', $position);
    }

    /** Management users: each approval request from staff goes to all of them. */
    public static function approvers()
    {
        return static::where('role', self::ROLE_MANAGEMENT);
    }

    /** Landing page after sign-in: Dashboard for Management, Home for everyone else (Super Admin included). */
    public function homeRoute(): string
    {
        return $this->isManagement() ? 'dashboard' : 'home';
    }
}
