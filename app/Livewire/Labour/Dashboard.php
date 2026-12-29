<?php

namespace App\Livewire\Labour;

use App\Models\LeaveApplication;
use App\Models\Worker;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Labour > Dashboard: the foreign workers on one screen. Every figure and row links to All labours or
 * Leave application, already filtered (passport expiry sorted soonest first).
 */
#[Layout('layouts.app')]
#[Title('Labour Dashboard')]
class Dashboard extends Component
{
    /** Leave shown on the dashboard: what is still ahead or needs following up (returned and closed leave is history). */
    private const LEAVE_STATUSES = ['draft', 'pending', 'approved', 'on_leave', 'overdue'];

    /** @return array{active: int, inactive: int, added: int, addedLastMonth: int, expiring: int, notBack: int} */
    #[Computed]
    public function stats(): array
    {
        $byStatus = Worker::selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'active' => (int) ($byStatus['active'] ?? 0),
            'inactive' => (int) ($byStatus['inactive'] ?? 0),
            'added' => Worker::addedInMonth(today())->count(),
            'addedLastMonth' => Worker::addedInMonth(today()->startOfMonth()->subMonth())->count(),
            'expiring' => Worker::where('workers.status', 'active')->expiringSoon()->count(),
            'notBack' => LeaveApplication::notReturned()->count(),
        ];
    }

    /** @return list<array{label: string, count: int, url: string}> active workers by nationality, largest first */
    #[Computed]
    public function nationalityRows(): array
    {
        return Worker::where('status', 'active')->selectRaw('nationality, count(*) as total')->groupBy('nationality')
            ->orderByDesc('total')->orderBy('nationality')->limit(7)->get()
            ->map(fn (Worker $row): array => [
                'label' => $row->nationality,
                'count' => (int) $row->total,
                'url' => route('labour.workers', ['status' => 'active', 'nationality' => $row->nationality]),
            ])->all();
    }

    /** @return list<array{label: string, count: int, url: string}> active workers by type: normal or outsource (on CLAB's contract, salary through e-Salary) */
    #[Computed]
    public function typeRows(): array
    {
        $counts = Worker::where('status', 'active')->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type');

        return collect(Worker::TYPES)->map(fn (string $label, string $type): array => [
            'label' => $label,
            'count' => (int) ($counts[$type] ?? 0),
            'url' => route('labour.workers', ['status' => 'active', 'type' => $type]),
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> active workers by how soon the passport expires */
    #[Computed]
    public function passportRows(): array
    {
        return collect(Worker::PASSPORT_EXPIRY)->map(fn (array $band, string $key): array => [
            'label' => $band['label'],
            'count' => Worker::where('workers.status', 'active')->passportExpiry($key)->count(),
            'url' => route('labour.workers', ['status' => 'active', 'passport' => $key, 'sortBy' => 'passport_expires_at']),
            'badge' => $band['color'],
        ])->values()->all();
    }

    /** @return list<array{label: string, count: int, url: string, badge: string}> */
    #[Computed]
    public function leaveRows(): array
    {
        return collect(self::LEAVE_STATUSES)->map(fn (string $status): array => [
            'label' => LeaveApplication::STATUSES[$status]['label'],
            'count' => LeaveApplication::showingStatus($status)->count(),
            'url' => route('labour.leave', ['status' => $status]),
            'badge' => LeaveApplication::STATUSES[$status]['color'],
        ])->all();
    }

    public function render(): View
    {
        return view('livewire.labour.dashboard');
    }
}
