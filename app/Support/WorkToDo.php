<?php

namespace App\Support;

use App\Models\ApprovalRequest;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\User;
use App\Models\VdrBatch;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The applications on the sidebar's Home, one by one, each with how long it has waited, longest first:
 *  - waitingFor(): what only the user can move on. Requests to approve, applications returned to them for correction,
 *    statuses they tick (StatusLists), approved payments to pay, green card receipts they are to give, and rejected ones
 *    to close off.
 *  - sentBy(): what they sent for approval, and where each waits now.
 * MenuAlerts counts the same work for Home with the box menu, by the same scopes.
 *
 * @phpstan-type Item array{key: string, icon: string, title: string, text: string, note: ?string, todo: string, color: string, since: ?CarbonInterface, url: ?string}
 */
class WorkToDo
{
    /** What is to be done with one waiting for a tick, by its status; a rejected one is closed off (TO_CLOSE_OFF). */
    private const TICKS = [
        'vdr_batch' => ['draft' => 'To receive', 'received' => 'To process'],
        'permit_renewal' => ['draft' => 'To process'],
        'outsource_renewal' => ['fomema' => 'To process'],
        'payment_request' => ['approved' => 'To pay', 'paid' => PaymentRequest::RECEIPT_TO_COME],
    ];

    private const TO_CLOSE_OFF = 'approval_rejected';

    /**
     * Since when one waits for its tick: a draft since the contractor handed it over (or it was sent back), an outsource
     * renewal since its FOMEMA started, a payment since it was approved, a green card receipt since the money was transferred.
     */
    private const SINCE = [
        'vdr_batch' => "case when vdr_batches.status = 'received' then vdr_batches.received_at else coalesce(vdr_batches.sent_back_at, vdr_batches.submitted_at, vdr_batches.created_at) end",
        'permit_renewal' => 'coalesce(permit_renewals.submitted_at, permit_renewals.created_at)',
        'outsource_renewal' => 'coalesce((select min(w.fomema_registered_at) from outsource_renewal_workers w where w.outsource_renewal_id = outsource_renewals.id), outsource_renewals.created_at)',
        'payment_request' => "case when payment_requests.status = 'paid' then payment_requests.paid_at else coalesce((select max(r.decided_at) from approval_requests r where r.subject_type = 'payment_request' and r.subject_id = payment_requests.id), payment_requests.updated_at) end",
    ];

    /**
     * What waits for $user, longest first, the first $limit of them (null: all), and how many there are. The CEO have
     * their approvals alone.
     *
     * @return array{total: int, items: list<Item>}
     */
    public static function waitingFor(User $user, ?int $limit = null): array
    {
        $parts = [self::toApprove($user, $limit)];

        if (! $user->isCeo()) {
            $returned = ApprovalRequest::returnedTo($user);
            // One returned to them may be ready to tick again too: it is listed once, as returned
            $notReturned = fn (Builder $query, string $type): Builder => $query->whereKeyNot($returned->where('subject_type', $type)->pluck('subject_id')->all());

            $parts[] = ['total' => $returned->count(), 'items' => $returned->map(fn (ApprovalRequest $request): array => self::item($request, 'Returned to you', 'orange', $request->decided_at, note: $request->endedLine()))->all()];

            if ($user->canOpen('vdr')) {
                $parts[] = self::toTick('vdr_batch', $notReturned(VdrBatch::waitingFor($user), 'vdr_batch'), $limit);
            }
            if ($user->canOpen('renewal')) {
                $parts[] = self::toTick('permit_renewal', $notReturned(PermitRenewal::waitingFor($user), 'permit_renewal'), $limit);
                $parts[] = self::toTick('outsource_renewal', $notReturned(OutsourceRenewal::waitingFor($user), 'outsource_renewal'), $limit);
            }
            // Renewal's and VDR's, each only for those who may change its module
            $parts[] = self::toTick('payment_request', PaymentRequest::toPayBy($user), $limit);
            $parts[] = self::toTick('payment_request', PaymentRequest::receiptToComeFrom($user), $limit);
        }

        return [
            'total' => array_sum(array_column($parts, 'total')),
            'items' => collect($parts)->flatMap(fn (array $part): array => $part['items'])
                ->sortBy(fn (array $item): int => $item['since']?->getTimestamp() ?? 0)
                ->take($limit ?? PHP_INT_MAX)->values()->all(),
        ];
    }

    /**
     * What $user sent for approval that is still to be decided, each with where it waits ("Pending HOU Operation") and
     * since when, longest first, the first $limit of them, and how many there are.
     *
     * @return array{total: int, items: list<Item>}
     */
    public static function sentBy(User $user, int $limit): array
    {
        $query = ApprovalRequest::where('requested_by', $user->id)->whereIn('status', ApprovalRequest::OPEN);

        return [
            'total' => $query->count(),
            'items' => $query->with(ApprovalRequest::withDetails())->longestWaiting()->limit($limit)->get()
                ->map(function (ApprovalRequest $request) use ($user): array {
                    $step = $request->currentStep();
                    // To the application itself, for those who still open its module; otherwise to the request
                    $url = $user->canOpen((string) $request->module()) ? $request->recordUrl() : null;

                    return self::item($request, $step?->waitingLabel() ?? $request->statusLabel(), 'amber', $step?->reached_at ?? $request->requested_at, $url ?? self::requestUrl($request));
                })->all(),
        ];
    }

    /** How long something has waited, in days: "Today", "1 day", "6 days". */
    public static function waited(CarbonInterface $since): string
    {
        $days = max(0, (int) $since->copy()->startOfDay()->diffInDays(today()));

        return $days === 0 ? 'Today' : $days.' '.str('day')->plural($days);
    }

    /** @return array{total: int, items: list<Item>} requests waiting for $user's decision, made in Notifications */
    private static function toApprove(User $user, ?int $limit): array
    {
        $query = ApprovalRequest::waitingForDecisionBy($user);

        return [
            'total' => $query->count(),
            'items' => $query->with(ApprovalRequest::withDetails())->longestWaiting()->limit($limit)->get()
                ->map(fn (ApprovalRequest $request): array => self::item($request, 'To approve', 'blue', $request->currentStep()?->reached_at, self::requestUrl($request),
                    $request->capacityOf($user) === 'stand_in' ? 'You stand in for '.$request->currentStep()->approver()->name.'.' : null))->all(),
        ];
    }

    /**
     * Applications of $type waiting for a tick, as $query has them.
     *
     * @param  string  $type  a TICKS key
     * @return array{total: int, items: list<Item>}
     */
    private static function toTick(string $type, Builder $query, ?int $limit): array
    {
        $table = $query->getModel()->getTable();
        // One to close off waits since it was rejected, when it was last changed
        $since = "case when {$table}.status = '".self::TO_CLOSE_OFF."' then {$table}.updated_at else ".self::SINCE[$type].' end';

        return [
            'total' => $query->count(),
            'items' => $query->select("{$table}.*")->selectRaw("{$since} as waiting_since")->with(ApprovalRequest::SUBJECT_DETAILS[$query->getModel()::class])
                ->orderBy('waiting_since')->orderBy("{$table}.id")->limit($limit)->get()
                ->map(fn ($record): array => self::item(
                    ApprovalRequest::about($record),
                    self::TICKS[$type][$record->status] ?? 'To close off',
                    isset(self::TICKS[$type][$record->status]) ? 'amber' : 'red',
                    $record->waiting_since ? Carbon::parse($record->waiting_since) : null,
                ))->all(),
        ];
    }

    /** @return Item */
    private static function item(ApprovalRequest $request, string $todo, string $color, ?CarbonInterface $since, ?string $url = null, ?string $note = null): array
    {
        return [
            'key' => "{$request->subject_type}-{$request->subject->getKey()}",
            'icon' => $request->icon(),
            'title' => $request->title(),
            'text' => implode(' · ', array_filter($request->brief())),
            'note' => $note,
            'todo' => $todo,
            'color' => $color,
            'since' => $since,
            'url' => $url ?? $request->recordUrl(),
        ];
    }

    /** The request opened on Notifications, where it is decided or followed. */
    private static function requestUrl(ApprovalRequest $request): string
    {
        return route('notifications', ['tab' => 'approvals', 'request' => $request->id]);
    }
}
