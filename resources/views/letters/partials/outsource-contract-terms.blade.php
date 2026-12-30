{{--
    The terms of CLAB's outsource contract and the signatures, shared by the local transfer contract
    (letters/outsource-contract), the VDR batch contract (letters/vdr-contract) and the contract of workers already with
    the contractor, renewed or not (letters/placement-contract). Needs $returnBy: the contract's last day. Placeholder wording: replace it with CLAB's
    official contract text.
--}}
<p>Both parties agree that:</p>

<ol class="letter-list">
    <li>
        Every month the Contractor reports each worker's hours, overtime and deductions in CLAB's e-Salary system and pays CLAB,
        which pays the workers their salary.
    </li>
    <li>The Contractor keeps the workers' work permits (PLKS) and passports valid. CLAB reminds the Contractor before they expire.</li>
    <li>The Contractor uses the workers only on its own construction sites and does not pass them to anyone else.</li>
    <li>The Contractor looks after the workers' accommodation and welfare under Malaysian law while they are placed with it.</li>
    <li>The Contractor tells CLAB at once if a worker leaves, absconds, is injured or dies.</li>
    <li>
        The Contractor returns every worker to CLAB by <strong>{{ $returnBy->format('d F Y') }}</strong>.
        To keep a worker longer, the Contractor applies to CLAB for a new contract before that date.
    </li>
</ol>

<div class="letter-signs">
    <div class="letter-sign">
        <p>Signed for CLAB</p>
        <div class="letter-sign-line"></div>
        <p class="letter-muted">Name:<br>Date:</p>
    </div>
    <div class="letter-sign">
        <p>Signed for the Contractor</p>
        <div class="letter-sign-line"></div>
        <p class="letter-muted">Name:<br>Date:</p>
    </div>
</div>
