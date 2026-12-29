<?php

namespace App\Support;

use App\Models\ListOption;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Setting;
use App\Models\User;
use App\Models\Worker;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The email telling a counter PLKS renewal's contractor that passports are ready (Renewals\NotifyEmail), as CLAB writes
 * it (the user, 23 Dec 2026): "Passports on hold" when the contractor has Runaway workers, whose permits are to be
 * cancelled before it collects them, else "Passports ready" (kindFor()). Each has everyone's template for every
 * renewal, which the PICs change on that page, not in Configuration, kept as a Setting; and each one's own version of
 * it, if they make one, kept on their account (users.email_templates) and used by them only. Its variables (VARIABLES)
 * are filled in for the renewal; a paragraph with a variable that has nothing for the renewal (a list with no workers,
 * say) is left out, so each list goes in the paragraph that leads up to it. A template also has who to copy the email
 * to (CC), none in SKIM's own. SKIM sends it (PermitRenewal::emailContractor(), the user, 28 Dec 2026).
 */
class NotifyContractorEmail
{
    /** Its Setting, followed by the KINDS key. */
    public const SETTING = 'renewal.notify_contractor_email.';

    /** Its key in a user's email_templates, followed by the KINDS key. */
    public const KEY = 'notify_contractor_';

    /** CLAB's form for paying into its account, with the account no., that goes with the email on hold. */
    public const PAYMENT_FORM = 'files/borang-bayaran-atas-talian.pdf';

    public const PAYMENT_FORM_NAME = 'Borang Bayaran Atas Talian.pdf';

    /** @var array<string, string> each email => its name */
    public const KINDS = ['hold' => 'Passports on hold', 'ready' => 'Passports ready'];

    /** @var array<string, string> each variable => what it is filled in with */
    public const VARIABLES = [
        '{pic_name}' => 'The contractor\'s PIC, or Sir/Madam',
        '{contractor}' => 'The contractor\'s name',
        '{workorder_no}' => 'The renewal\'s workorder no. (100756/06/26)',
        '{workorder_running_no}' => 'Its running no. only (100756)',
        '{sender}' => 'Your name',
        '{ready_passports}' => 'How many passports are ready, in words and figures (one (1) ready passport)',
        '{ready_workers}' => 'The workers whose passport is ready, one a line: name, passport no. and PLKS expiry date',
        '{not_renewed_workers}' => 'Those of them JIM did not renew, one a line',
        '{runaway_count}' => 'How many Runaway workers the contractor has (3 workers)',
        '{runaway_workers}' => 'The contractor\'s Runaway workers, one a line: passport no. and name',
        '{cancel_permit_fees}' => 'The Cancel Permit fee for each nationality, as in Configuration, one fee a line',
    ];

    /** The variables that are lists: not in the subject. */
    public const LISTS = ['{ready_workers}', '{not_renewed_workers}', '{runaway_workers}', '{cancel_permit_fees}'];

    /** As CLAB sends it (the user, 23 Dec 2026). */
    public const HOLD_SUBJECT = 'PASSPORT READY HOLD - {workorder_running_no} {contractor}';

    public const HOLD_BODY = <<<'TEXT'
        Dear Sir/Madam,

        Your {ready_passports} [refer below] will be on hold due to runaway status of your worker(s) :
        {ready_workers}

        As per checking in our system, there is/are {runaway_count} which is/are listed under runaway status :
        {runaway_workers}

        In order to enable employer to collect their ready passport, permit cancellation for runaway worker(s) need to be made first. Checklist for permit cancellation is as below :
        Official letter from your company
        A copy of police report
        A copy of passport & PLKS (permit)
        Payment & proof of transaction – refer attachment for CLAB account number

        Below is a list of permit cancellation fee according to the runaway worker's nationality (charged per person) :
        {cancel_permit_fees}

        *If employer had made payment for deposit (wang cagaran) or permit cancellation before, kindly attach the CLAB official payment receipt for our acknowledgement.

        Should you require any further information or clarification, please do not hesitate to contact us at 03-20959599 (Office No.) & 012-4609599 (WhatsApp Careline).
        TEXT;

    /** Written like the one on hold, for a contractor with no Runaway workers. */
    public const READY_SUBJECT = 'PASSPORT READY - {workorder_running_no} {contractor}';

    public const READY_BODY = <<<'TEXT'
        Dear Sir/Madam,

        Your {ready_passports} [refer below] is/are ready for collection at CLAB counter :
        {ready_workers}

        Attached is the ePass and TP CIDB of each worker renewed. If you would like the passport(s) sent back by reverse courier instead, kindly reply with the courier details.

        Should you require any further information or clarification, please do not hesitate to contact us at 03-20959599 (Office No.) & 012-4609599 (WhatsApp Careline).
        TEXT;

    /** @var array<string, array{subject: string, body: string}> SKIM's own template of each email */
    public const DEFAULTS = [
        'hold' => ['subject' => self::HOLD_SUBJECT, 'body' => self::HOLD_BODY],
        'ready' => ['subject' => self::READY_SUBJECT, 'body' => self::READY_BODY],
    ];

    /** Passports on hold while the contractor has Runaway workers, else ready. */
    public static function kindFor(PermitRenewal $renewal): string
    {
        return self::runaways($renewal)->isNotEmpty() ? 'hold' : 'ready';
    }

    /**
     * Why an email can't go out from this server, for whoever is to put it right; null when it is set up (.env). Then
     * SKIM would only write it to a file, or send it from an address that isn't CLAB's.
     */
    public static function mailProblem(): ?string
    {
        return match (true) {
            in_array(config('mail.default'), ['log', 'array'], true) => 'No mail server is set (MAIL_MAILER in .env)',
            Str::endsWith((string) config('mail.from.address'), '@example.com') => 'The address emails come from is not set (MAIL_FROM_ADDRESS in .env)',
            default => null,
        };
    }

    /** @return array{cc: string, subject: string, body: string, changed_by: ?string, changed_at: ?string} everyone's template as last saved, or SKIM's */
    public static function shared(string $kind): array
    {
        $saved = Setting::valueOf(self::SETTING.$kind);

        return [
            'cc' => $saved['cc'] ?? '',
            'subject' => $saved['subject'] ?? self::DEFAULTS[$kind]['subject'],
            'body' => $saved['body'] ?? self::DEFAULTS[$kind]['body'],
            'changed_by' => $saved['changed_by'] ?? null,
            'changed_at' => $saved['changed_at'] ?? null,
        ];
    }

    /** @return array{cc: string, subject: string, body: string, changed_at: string}|null $user's own version, if they made one; saved before templates had a CC, it has everyone's */
    public static function own(User $user, string $kind): ?array
    {
        $own = $user->email_templates[self::KEY.$kind] ?? null;

        return $own ? $own + ['cc' => self::shared($kind)['cc']] : null;
    }

    public static function saveShared(User $by, string $kind, string $cc, string $subject, string $body): void
    {
        Setting::put(self::SETTING.$kind, [
            'cc' => implode(', ', self::addresses($cc)), 'subject' => trim($subject), 'body' => self::lines($body), 'changed_by' => $by->name, 'changed_at' => now()->toDateTimeString(),
        ]);
    }

    public static function saveOwn(User $user, string $kind, string $cc, string $subject, string $body): void
    {
        $user->update(['email_templates' => [
            self::KEY.$kind => [
                'cc' => implode(', ', self::addresses($cc)), 'subject' => trim($subject), 'body' => self::lines($body), 'changed_at' => now()->toDateTimeString(),
            ],
        ] + ($user->email_templates ?? [])]);
    }

    /** $user uses everyone's template of $kind again. */
    public static function deleteOwn(User $user, string $kind): void
    {
        $templates = array_diff_key($user->email_templates ?? [], [self::KEY.$kind => true]);
        $user->update(['email_templates' => $templates ?: null]);
    }

    /** @return list<string> the addresses in $text, separated by commas, semicolons, spaces or lines, each once */
    public static function addresses(string $text): array
    {
        return array_values(array_unique(preg_split('/[\s,;]+/', $text, flags: PREG_SPLIT_NO_EMPTY)));
    }

    /**
     * The variables in $text that SKIM doesn't know, or that can't go there: a list in the subject.
     *
     * @return list<string>
     */
    public static function wrongVariables(string $text, bool $inSubject): array
    {
        preg_match_all('/\{[^{}\s]*\}/', $text, $found);
        $allowed = $inSubject ? array_diff(array_keys(self::VARIABLES), self::LISTS) : array_keys(self::VARIABLES);

        return array_values(array_unique(array_diff($found[0], $allowed)));
    }

    /**
     * The $kind email filled in for $renewal's $ready workers, whose passport is ready (readyWorkers()), from $sender:
     * their own version when $own (and they have one), else everyone's.
     *
     * @param  Collection<int, PermitRenewalWorker>  $ready
     * @return array{cc: string, subject: string, message: string}
     */
    public static function for(PermitRenewal $renewal, Collection $ready, User $sender, string $kind, bool $own): array
    {
        $template = ($own ? self::own($sender, $kind) : null) ?? self::shared($kind);
        $values = self::values($renewal, $ready, $sender);
        $empty = array_keys($values, '', true);
        $paragraphs = collect(preg_split('/\n[ \t]*\n/', self::lines($template['body'])))
            ->reject(fn (string $paragraph) => collect($empty)->contains(fn (string $variable) => str_contains($paragraph, $variable)));

        return ['cc' => $template['cc'], 'subject' => strtr($template['subject'], $values), 'message' => strtr($paragraphs->implode("\n\n"), $values)];
    }

    /**
     * The workers whose passport is ready to collect, by name: the ePass ready, or JIM's refusal back (not on hold).
     *
     * @return Collection<int, PermitRenewalWorker>
     */
    public static function readyWorkers(PermitRenewal $renewal): Collection
    {
        return $renewal->workers()->where('stage', 'tp_received')->orderBy('name')->get()->reject->isOnHold()->values();
    }

    /** Whether JIM renewed them, so there is an ePass and a TP CIDB to send: not one JIM refused, or never submitted. */
    public static function hasEpass(PermitRenewalWorker $worker): bool
    {
        return ! in_array($worker->outcome, ['not_renewed', 'not_submitted'], true);
    }

    /** The passport to collect: the new one, if the worker renewed on one. */
    public static function passportNo(PermitRenewalWorker $worker): string
    {
        return $worker->new_passport_no ?: $worker->passport_no;
    }

    /**
     * "PLKS expiry: 27 Dec 2027" (the user, 28 Dec 2026): the new permit's. For one JIM didn't renew, their last permit's,
     * said so, as the new date is only the one applied for; null when SKIM has no date.
     */
    private static function plksExpiry(PermitRenewalWorker $worker): ?string
    {
        $renewed = self::hasEpass($worker);
        $expiry = $renewed ? $worker->new_permit_expires_at : $worker->permit_expires_at;

        return $expiry ? 'PLKS expiry: '.$expiry->format('d M Y').($renewed ? '' : ' (not renewed)') : null;
    }

    /** @return Collection<int, Worker> the contractor's Runaway workers, once it is asked about them */
    private static function runaways(PermitRenewal $renewal): Collection
    {
        return $renewal->asksAboutRunaways() ? $renewal->contractorRunaways() : collect();
    }

    /**
     * @param  Collection<int, PermitRenewalWorker>  $ready
     * @return array<string, string> each variable => what it is for $renewal: a list with no workers is ''
     */
    private static function values(PermitRenewal $renewal, Collection $ready, User $sender): array
    {
        $contractor = $renewal->contractor;
        $notRenewed = $ready->reject(fn (PermitRenewalWorker $worker) => self::hasEpass($worker));
        $runaways = self::runaways($renewal);
        $details = fn (PermitRenewalWorker $worker) => implode("\t", array_filter([$worker->name, self::passportNo($worker), self::plksExpiry($worker)]));

        return [
            '{pic_name}' => $contractor->pic_name ?: 'Sir/Madam',
            '{contractor}' => $contractor->name,
            '{workorder_no}' => $renewal->workorder_no,
            '{workorder_running_no}' => Str::before($renewal->workorder_no, '/'),
            '{sender}' => $sender->name,
            '{ready_passports}' => self::inWords($ready->count()).' ready '.Str::plural('passport', $ready->count()),
            '{ready_workers}' => $ready->map($details)->implode("\n"),
            '{not_renewed_workers}' => $notRenewed->map($details)->implode("\n"),
            '{runaway_count}' => $runaways->isEmpty() ? '' : $runaways->count().' '.Str::plural('worker', $runaways->count()),
            '{runaway_workers}' => $runaways->map(fn (Worker $worker) => $worker->passport_no."\t".$worker->name)->implode("\n"),
            '{cancel_permit_fees}' => self::feeLines(),
        ];
    }

    /** "RM250.00 – Cambodia / Indonesia / Thailand", a line for each fee in Configuration, the lowest first. */
    private static function feeLines(): string
    {
        return ListOption::inList('nationalities')->whereNotNull('cancel_permit_fee')->get()
            ->groupBy(fn (ListOption $nationality) => number_format((float) $nationality->cancel_permit_fee, 2, '.', ''))
            ->sortKeys(SORT_NUMERIC)
            ->map(fn (Collection $nationalities, string $fee) => 'RM'.number_format((float) $fee, 2).' – '.$nationalities->pluck('value')->implode(' / '))
            ->implode("\n");
    }

    /** "one (1)", "twenty-four (24)", "one hundred and five (105)": in figures only from 1,000. */
    private static function inWords(int $number): string
    {
        $ones = ['zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve',
            'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen'];
        $tens = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
        $belowHundred = fn (int $n) => $n < 20 ? $ones[$n] : $tens[intdiv($n, 10)].($n % 10 ? '-'.$ones[$n % 10] : '');

        if ($number >= 1000 || $number < 0) {
            return number_format($number);
        }
        $words = $number < 100 ? $belowHundred($number)
            : $ones[intdiv($number, 100)].' hundred'.($number % 100 ? ' and '.$belowHundred($number % 100) : '');

        return "{$words} ({$number})";
    }

    /** $text with one kind of line break, as typed in any browser, without blank lines at either end. */
    public static function lines(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text), "\n");
    }
}
