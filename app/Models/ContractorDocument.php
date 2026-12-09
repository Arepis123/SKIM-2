<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContractorDocument extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['uploaded_at' => 'datetime'];
    }

    public const TYPES = [
        'ssm' => 'SSM registration',
        'cidb' => 'CIDB certificate',
        'clab' => 'CLAB membership',
        'finance' => 'Financial',
        'other' => 'Other',
    ];

    public const STATUSES = [
        'verified' => ['label' => 'Verified', 'color' => 'green'],
        'pending' => ['label' => 'Pending review', 'color' => 'amber'],
        'rejected' => ['label' => 'Rejected', 'color' => 'red'],
    ];

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? ucfirst($this->type);
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status]['label'] ?? ucfirst($this->status);
    }

    public function statusColor(): string
    {
        return self::STATUSES[$this->status]['color'] ?? 'zinc';
    }

    public function sizeForHumans(): string
    {
        return $this->size >= 1048576
            ? number_format($this->size / 1048576, 1).' MB'
            : max(1, round($this->size / 1024)).' KB';
    }

    public function extension(): string
    {
        return strtoupper(pathinfo($this->file_name, PATHINFO_EXTENSION));
    }
}
