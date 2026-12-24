<?php

namespace App\Models;

use Database\Factories\StatusListMemberFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A user on a status list (App\Support\StatusLists): they may tick that status. Gone when the user is deleted. */
class StatusListMember extends Model
{
    /** @use HasFactory<StatusListMemberFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
