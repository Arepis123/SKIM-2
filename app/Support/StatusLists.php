<?php

namespace App\Support;

use App\Models\LocalTransfer;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\StatusListMember;
use App\Models\User;
use App\Models\VdrBatch;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who may tick four statuses (Super Admin › Configuration › Status Lists): Received and Processed on a VDR batch,
 * Processed on a renewal, Mark as paid on a payment request (a list for VDR's and one for Renewal's:
 * PaymentRequest::paidList()), and Mark as done by hand on a VDR batch, a renewal or a
 * local transfer (SKIM still marks one done by itself when it ends). Each list holds several users; a user ticks only
 * while they may change its module. Super Admin may always tick them. Other statuses are for anyone who may change
 * the module.
 */
final class StatusLists
{
    /**
     * Each list, in menu order of its module: the record it is on (model), the status it ticks (tick: received or
     * processed, mark_paid or mark_done), its name, what ticking it does, and its module (User::MODULES).
     *
     * @var array<string, array{model: class-string, tick: string, label: string, record: string, module: string, does: string}>
     */
    public const LISTS = [
        'local_transfer.mark_done' => ['model' => LocalTransfer::class, 'tick' => 'mark_done', 'label' => 'Mark as done', 'record' => 'Local transfer', 'module' => 'local-transfer',
            'does' => 'Mark a transfer done again after a Super Admin undid it.'],
        'vdr.received' => ['model' => VdrBatch::class, 'tick' => 'received', 'label' => 'Received by Operation', 'record' => 'VDR batch', 'module' => 'vdr',
            'does' => 'Tick Received on a draft batch, once its workers are complete: they no longer change.'],
        'vdr.processed' => ['model' => VdrBatch::class, 'tick' => 'processed', 'label' => 'Processed by Operation Assistant', 'record' => 'VDR batch', 'module' => 'vdr',
            'does' => 'Tick Processed, which sends the batch for approval: they become its person in charge.'],
        'vdr.mark_done' => ['model' => VdrBatch::class, 'tick' => 'mark_done', 'label' => 'Mark as done', 'record' => 'VDR batch', 'module' => 'vdr',
            'does' => 'Mark a batch done again after a Super Admin undid it.'],
        'vdr_payment.mark_paid' => ['model' => PaymentRequest::class, 'tick' => 'mark_paid', 'label' => 'Mark as paid', 'record' => 'VDR payment request', 'module' => 'vdr',
            'does' => 'Mark an approved payment request in VDR paid: they are told once one is approved.'],
        'renewal.processed' => ['model' => PermitRenewal::class, 'tick' => 'processed', 'label' => 'Processed by Operation', 'record' => 'PLKS renewal', 'module' => 'renewal',
            'does' => 'Tick Processed, which sends the renewal for approval: they become its person in charge.'],
        'renewal.mark_done' => ['model' => PermitRenewal::class, 'tick' => 'mark_done', 'label' => 'Mark as done', 'record' => 'PLKS renewal', 'module' => 'renewal',
            'does' => 'Mark a renewal done again after a Super Admin undid it.'],
        'outsource.processed' => ['model' => OutsourceRenewal::class, 'tick' => 'processed', 'label' => 'Processed by Operation', 'record' => 'Outsource renewal', 'module' => 'renewal',
            'does' => 'Tick Processed, which sends the renewal for approval: they become its person in charge.'],
        'outsource.mark_done' => ['model' => OutsourceRenewal::class, 'tick' => 'mark_done', 'label' => 'Mark as done', 'record' => 'Outsource renewal', 'module' => 'renewal',
            'does' => 'Mark a renewal done again after a Super Admin undid it.'],
        'payment.mark_paid' => ['model' => PaymentRequest::class, 'tick' => 'mark_paid', 'label' => 'Mark as paid', 'record' => 'Renewal payment request', 'module' => 'renewal',
            'does' => 'Mark an approved payment request in Renewal paid: they are told once one is approved.'],
    ];

    /** The list for ticking $tick on a $model, or null: anyone who may change the module ticks it. (A payment request's goes by its kind.) */
    public static function keyFor(string $model, string $tick): ?string
    {
        foreach (self::LISTS as $key => $list) {
            if ($list['model'] === $model && $list['tick'] === $tick) {
                return $key;
            }
        }

        return null;
    }

    /** "VDR batch: Received by Operation". */
    public static function label(string $key): string
    {
        return self::LISTS[$key]['record'].': '.self::LISTS[$key]['label'];
    }

    /**
     * Lists by the status they tick: "Mark as done: VDR batch, PLKS renewal".
     *
     * @param  iterable<string>  $keys
     * @return list<string>
     */
    public static function byStatus(iterable $keys): array
    {
        return collect(self::LISTS)->only($keys)->groupBy('label')
            ->map(fn ($lists, string $label) => $label.': '.$lists->pluck('record')->join(', '))->values()->all();
    }

    /** Whether $user may tick the status of list $key: any Super Admin, or a user on it who may change its module. */
    public static function allows(string $key, User $user): bool
    {
        return $user->isSuperAdmin()
            || ($user->canTickIn(self::LISTS[$key]['module']) && StatusListMember::where('list_key', $key)->where('user_id', $user->id)->exists());
    }

    /**
     * The users on list $key who may tick it now, by name: whom SKIM tells when it waits.
     *
     * @return Collection<int, User>
     */
    public static function members(string $key): Collection
    {
        return User::whereIn('id', StatusListMember::where('list_key', $key)->select('user_id'))->orderBy('name')->get()
            ->filter(fn (User $user) => $user->canTickIn(self::LISTS[$key]['module']))->values();
    }

    /**
     * The lists $user is on.
     *
     * @return list<string>
     */
    public static function listsOf(User $user): array
    {
        return array_values(array_intersect(array_keys(self::LISTS), StatusListMember::where('user_id', $user->id)->pluck('list_key')->all()));
    }
}
