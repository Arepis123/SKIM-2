<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Support\OptionLists;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Super Admin > Configuration: what SKIM offers, kept by Super Admin, one section at a time (/configuration/{section}).
 * Sections are grouped by area, in menu order: the sign-in page (its CLAB systems, its form and two-step sign-in),
 * Home (its boxes), Approvals (each kind of application's approval steps, who stands in for an approver who is away, and who ticks the statuses with a list), then each list in OptionLists, with Labour's Cancel Permit fees after its nationalities and its
 * recruiters after its banks, Renewal's FOMEMA fees before its lists, and Finance's fees for its receipts.
 */
#[Layout('layouts.app')]
#[Title('Configuration')]
class Index extends Component
{
    use SuperAdminOnly;

    /** The areas, in menu order; one without a section yet is left out. */
    private const AREAS = ['Sign-In Page', 'Home', 'Approvals', 'Contractor', 'Labour', 'Local Transfer', 'VDR', 'Renewal', 'Finance'];

    #[Locked]
    public string $section = '';

    public function mount(?string $section = null): void
    {
        $this->section = $section ?? 'clab-systems';

        abort_unless($this->sectionLabel() !== null, 404);
    }

    /**
     * Each area's sections: key => label.
     *
     * @return array<string, array<string, string>>
     */
    #[Computed]
    public function areas(): array
    {
        $areas = array_fill_keys(self::AREAS, []);
        $areas['Sign-In Page']['clab-systems'] = 'CLAB Systems';
        $areas['Sign-In Page']['sign-in-form'] = 'Sign-In Form';
        $areas['Sign-In Page']['two-step'] = 'Two-Step Sign-In';
        $areas['Home']['home-boxes'] = 'Boxes';
        $areas['Approvals']['approval-steps'] = 'Approval Steps'; // Configuration\ApprovalSteps
        $areas['Approvals']['stand-ins'] = 'Stand-Ins'; // Configuration\StandIns
        $areas['Approvals']['status-lists'] = 'Status Lists'; // Configuration\StatusLists
        $areas['Renewal']['fomema-fees'] = 'FOMEMA Fees'; // Settings: Configuration\FomemaFees
        $areas['Renewal']['green-card-fee'] = 'Green Card Fee'; // a Setting: Configuration\GreenCardFee

        $areas['Finance']['receipt-fees'] = 'Receipt Fees'; // Settings: Configuration\ReceiptFees
        $areas['Finance']['country-fees'] = 'Fees by Country'; // kept on each nationality: Configuration\CountryFees

        foreach (OptionLists::all() as $key => $list) {
            $areas[$list['area']][$key] = $list['label'];

            if ($key === 'nationalities') {
                $areas['Labour']['cancel-permit-fees'] = 'Cancel Permit Fees'; // kept on each nationality: Configuration\CancelPermitFees
            }
            if ($key === 'banks') {
                $areas['Labour']['recruiters'] = 'Recruiters'; // a table of its own: Configuration\Recruiters
            }
        }

        return array_filter($areas);
    }

    public function sectionLabel(): ?string
    {
        foreach ($this->areas as $sections) {
            if (isset($sections[$this->section])) {
                return $sections[$this->section];
            }
        }

        return null;
    }

    public function render()
    {
        return view('livewire.configuration.index');
    }
}
