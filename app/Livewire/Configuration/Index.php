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
 * Home (its boxes), then each list in OptionLists, with Labour's recruiters after its banks.
 */
#[Layout('layouts.app')]
#[Title('Configuration')]
class Index extends Component
{
    use SuperAdminOnly;

    /** The areas, in menu order; one without a section yet is left out. */
    private const AREAS = ['Sign-in page', 'Home', 'Contractor', 'Labour', 'Local Transfer', 'VDR', 'Renewal'];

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
        $areas['Sign-in page']['clab-systems'] = 'CLAB systems';
        $areas['Sign-in page']['sign-in-form'] = 'Sign-in form';
        $areas['Sign-in page']['two-step'] = 'Two-step sign-in';
        $areas['Home']['home-boxes'] = 'Boxes';

        foreach (OptionLists::all() as $key => $list) {
            $areas[$list['area']][$key] = $list['label'];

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
