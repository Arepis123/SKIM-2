<?php

namespace Tests\Feature;

use App\Livewire\Renewals\NotifyEmail;
use App\Livewire\Renewals\Show;
use App\Mail\PassportsReady;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\RenewalDocument;
use App\Models\User;
use App\Models\Worker;
use App\Support\NotifyContractorEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Part\DataPart;
use Tests\TestCase;

/** SKIM emails a counter PLKS renewal's contractor that its passports are ready, with the files (Renewals\NotifyEmail). */
class NotifyContractorEmailTest extends TestCase
{
    use RefreshDatabase;

    private Contractor $contractor;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.from.address' => 'skim@clab.test']);
        $this->contractor = Contractor::create([
            'clab_id' => 'CLAB000100', 'registration_no' => 'R100', 'name' => 'Mega Bina Sdn. Bhd.', 'ssm_no' => 'S100',
            'cidb_grade' => 'G4', 'cidb_expires_at' => today()->addYear(), 'state' => 'Selangor', 'hq_city' => 'Shah Alam',
            'pic_name' => 'Encik Izzat', 'phone' => '0123456789', 'email' => 'office@megabina.test', 'workers' => 0, 'status' => 'active',
            'membership_status' => 'active', 'membership_expires_at' => today()->addYear(), 'registered_at' => '2026-01-01',
        ]);
        $this->staff = User::factory()->create(['name' => 'Nurul Nadia', 'email' => 'nurul@clab.test', 'role' => User::ROLE_STAFF]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function worker(string $name, string $passportNo, array $attributes = []): Worker
    {
        return $this->contractor->workerRecords()->create(array_merge([
            'name' => $name, 'passport_no' => $passportNo, 'nationality' => 'Myanmar', 'type' => 'normal', 'status' => 'active', 'substatus' => 'Hired',
            'permit_expires_at' => today()->addYear(), 'entered_at' => today()->subYears(3),
        ], $attributes));
    }

    /** Renewed by JIM yesterday, with the TP CIDB in: the contractor is to be notified. */
    private function renewal(Worker ...$workers): PermitRenewal
    {
        $renewal = PermitRenewal::create([
            'workorder_no' => PermitRenewal::nextWorkorderNo(today()), 'contractor_id' => $this->contractor->id, 'branch' => 'KL', 'status' => 'tp_received',
            'submitted_at' => today()->subDays(10), 'attending_officer' => 'Nurul Nadia', 'created_by' => 'Nurul Nadia', 'sender_name' => 'Encik Izzat', 'sender_phone' => '012',
        ]);
        $renewal->addWorkers($workers);
        $renewal->workers()->update(['stage' => 'tp_received', 'outcome' => 'renewed', 'jim_received_at' => today()->subDay(), 'tp_received_at' => today()->subDay()]);

        return $renewal->refresh();
    }

    /** @param  array<string, string>  $query */
    private function page(PermitRenewal $renewal, array $query = []): Testable
    {
        return Livewire::actingAs($this->staff)->withQueryParams($query)->test(NotifyEmail::class, ['renewal' => $renewal]);
    }

    private function pdf(string $name, int $kilobytes = 200): UploadedFile
    {
        return UploadedFile::fake()->create($name, $kilobytes, 'application/pdf');
    }

    public function test_the_email_is_sent_with_each_workers_files_and_records_them_as_notified(): void
    {
        Mail::swap(new MailManager(app()));
        config(['mail.default' => 'array']);
        $kyaw = $this->worker('Kyaw Zin', 'A04103260');
        $runaway = $this->worker('Budi Santoso', 'B1', ['status' => 'inactive', 'substatus' => 'Runaway']);
        $renewal = $this->renewal($kyaw, $this->worker('Thura Oo', 'A04103261'));
        [$kyawLine, $thuraLine] = $renewal->workers;

        // Notify contractor opens the email for the workers ticked; the other waits
        Livewire::actingAs($this->staff)->test(Show::class, ['renewal' => $renewal])->call('startProgress', 'tp_received')
            ->assertSet('toldVia', 'skim')->set('progressIds', [])->call('writeEmail')->assertHasErrors('progressIds')
            ->set('progressIds', [(string) $kyawLine->id])->call('writeEmail')
            ->assertRedirect(route('renewals.notify-email', ['renewal' => $renewal, 'workers' => (string) $kyawLine->id]));

        $page = $this->page($renewal, ['workers' => (string) $kyawLine->id])
            ->assertSet('workerIds', [$kyawLine->id])->assertSet('to', 'office@megabina.test')
            ->assertDontSee('Thura Oo')
            ->set('incoming', [UploadedFile::fake()->createWithContent('a04103260 (1).pdf', '%PDF-1.4 ePass'), UploadedFile::fake()->createWithContent('A04103260_TP.pdf', '%PDF-1.4 TP')])->assertHasNoErrors()
            ->set('cc', 'finance@clab.test; ops@clab.test')->call('confirmSend')->assertHasNoErrors()
            ->call('send')->assertHasNoErrors()->assertRedirect(route('renewals.show', $renewal));

        $this->assertStringContainsString("one (1) ready passport [refer below] will be on hold due to runaway status of your worker(s) :\nKyaw Zin\tA04103260\tPLKS expiry: ".today()->addYears(2)->format('d M Y')."\n\n", $page->get('message'));

        $documents = $renewal->documents()->pluck('path', 'file_name');
        $this->assertEqualsCanonicalizing(['A04103260.pdf', 'A04103260-TP.pdf'], $documents->keys()->all());
        $addresses = fn (array $addresses) => array_map(fn (Address $address) => $address->getAddress(), $addresses);
        $email = app('mailer')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame([['skim@clab.test'], ['office@megabina.test'], ['finance@clab.test', 'ops@clab.test'], ['nurul@clab.test'], $page->get('subject')],
            [$addresses($email->getFrom()), $addresses($email->getTo()), $addresses($email->getCc()), $addresses($email->getReplyTo()), $email->getSubject()]);
        $attached = collect($email->getAttachments())->mapWithKeys(fn (DataPart $file) => [$file->getFilename() => $file->getBody()])->all();
        $this->assertEquals([
            'A04103260.pdf' => Storage::get($documents['A04103260.pdf']), 'A04103260-TP.pdf' => Storage::get($documents['A04103260-TP.pdf']),
            'Borang Bayaran Atas Talian.pdf' => file_get_contents(resource_path(NotifyContractorEmail::PAYMENT_FORM)),
        ], $attached);

        // Kept as sent; the worker is notified today and the contractor asked about its runaway worker
        $sent = $renewal->emails()->sole();
        $this->assertSame(['hold', 'office@megabina.test', 'finance@clab.test, ops@clab.test', [$kyawLine->id], 'Nurul Nadia'],
            [$sent->kind, $sent->sent_to, $sent->copied_to, $sent->worker_ids, $sent->sent_by]);
        $this->assertSame(['A04103260.pdf', 'A04103260-TP.pdf', 'Borang Bayaran Atas Talian.pdf'], array_column($sent->attachments, 'name'));
        $this->assertSame(['contractor_told', 'skim', 'Nurul Nadia', today()->toDateString()],
            [$kyawLine->refresh()->stage, $kyawLine->contractor_told_via, $kyawLine->contractor_told_by, $kyawLine->contractor_told_at->toDateString()]);
        $this->assertSame('tp_received', $thuraLine->refresh()->stage);
        $this->assertNull($runaway->runawayChecks()->sole()->answer);
        $this->assertTrue($renewal->logs()->pluck('remarks')->contains('Contractor emailed from SKIM (office@megabina.test) for Kyaw Zin. Passports ready to collect.'));
        $this->assertTrue(ActivityLog::where('action', 'emailed')->where('subject_id', $renewal->id)->exists());

        // On the worker's record too: the ePass as the work permit, the TP CIDB as Others
        $this->assertEqualsCanonicalizing([['permit', 'ePass'], ['other', 'TP CIDB']], $kyaw->documents()->get()->map(fn ($document) => [$document->type, $document->description])->all());
    }

    public function test_nothing_is_recorded_when_the_mail_server_refuses_the_email(): void
    {
        Mail::swap(new MailManager(app()));
        Mail::extend('refusing', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('550 No such user');
            }

            public function __toString(): string
            {
                return 'refusing';
            }
        });
        config(['mail.default' => 'refusing', 'mail.mailers.refusing' => ['transport' => 'refusing']]);
        $kyaw = $this->worker('Kyaw Zin', 'A04103260');
        $renewal = $this->renewal($kyaw);

        $this->page($renewal)->set('incoming', [$this->pdf('A04103260.pdf')])->call('send')
            ->assertHasErrors('send')->assertNoRedirect()->assertSee('Nothing was recorded.');

        $this->assertSame(['tp_received', 0, 0], [$renewal->workers()->value('stage'), $renewal->emails()->count(), $kyaw->documents()->count()]);
        $this->assertFalse(ActivityLog::where('action', 'emailed')->exists());
        // The files stay, to try again
        $this->assertSame(['A04103260.pdf'], $renewal->documents()->pluck('file_name')->all());
    }

    public function test_files_are_matched_to_workers_by_passport_no_and_staff_place_the_others(): void
    {
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'), $this->worker('Thura Oo', 'A0410326'));
        [$kyaw, $thura] = $renewal->workers;
        $thura->update(['new_passport_no' => 'C777']);
        $stored = fn (string $name, int $daysAgo) => tap(RenewalDocument::store($renewal, $this->pdf($name), $this->staff))->update(['uploaded_at' => now()->subDays($daysAgo)]);
        $stored('A04103260.pdf', 9); // the passport brought in with the application, before there was an ePass
        $stored('A04103260 FOMEMA.pdf', 0);
        $tp = $stored('A0410326-TP CIDB.pdf', 0); // from the Documents tab, named by the old passport
        $names = fn (Testable $page) => collect($page->instance()->workerFiles)->map(fn (array $files) => array_map(fn (?RenewalDocument $file) => $file?->file_name, $files))->all();

        $page = $this->page($renewal);
        $this->assertSame([$kyaw->id => ['epass' => null, 'tp' => null], $thura->id => ['epass' => null, 'tp' => 'A0410326-TP CIDB.pdf']], $names($page));
        $this->assertSame(['ePass of Kyaw Zin', 'TP CIDB of Kyaw Zin', 'ePass of Thura Oo'], $page->instance()->missing);

        // One that names no worker goes as another document, until staff say whose it is
        $page->set('incoming', [$this->pdf('scan0001.pdf'), $this->pdf('Surat.docx')]);
        $scan = $renewal->documents()->where('file_name', 'scan0001.pdf')->sole();
        $this->assertSame(['scan0001.pdf', 'Surat.docx'], $page->instance()->otherFiles->pluck('file_name')->all());
        $page->set("fileIs.{$scan->id}", "{$thura->id}:tp")->assertHasNoErrors();
        // Named by the passport they collect, in place of the one there; which stays in the renewal's documents
        $this->assertSame('C777-TP.pdf', $names($page)[$thura->id]['tp']);
        $this->assertSame(['C777-TP.pdf', 'Surat.docx'], array_column($page->instance()->attached, 'name'));
        $page->call('leaveOut', $scan->id);
        $this->assertNull($names($page)[$thura->id]['tp']);
        $this->assertModelExists($tp);
        $page->set("fileIs.{$tp->id}", "{$thura->id}:tp")->assertStatus(400);
    }

    public function test_the_addresses_and_the_files_are_checked_before_it_is_sent(): void
    {
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'));

        $page = $this->page($renewal)->set('to', '')->set('cc', 'finance')->call('send')->assertHasErrors(['to', 'cc'])
            ->set('to', 'office@megabina.test')->set('cc', '')
            // Not a file Brevo takes: over 4 MB, or a webp
            ->set('incoming', [$this->pdf('A04103260.pdf', 4097)])->assertHasErrors('incoming.0')
            ->set('incoming', [UploadedFile::fake()->create('A04103260.webp', 100, 'image/webp')])->assertHasErrors('incoming.0')
            // For the only worker renewed, "ePass" is enough to tell; 4 files, 16 MB in all
            ->set('incoming', [$this->pdf('ePass.pdf', 4096), $this->pdf('TP.pdf', 4096), $this->pdf('Surat 1.pdf', 4096), $this->pdf('Surat 2.pdf', 4096)])
            ->assertHasNoErrors()->call('send')->assertHasErrors('attached');
        $this->assertSame([], $page->instance()->missing);

        // The Documents tab takes a larger one, too big for the email
        $page->call('leaveOut', $renewal->documents()->where('file_name', 'A04103260-TP.pdf')->value('id'));
        $big = RenewalDocument::store($renewal, $this->pdf('A04103260-TP.pdf', 5000), $this->staff);
        $page->call('send')->assertHasErrors('attached')->assertSee('A04103260-TP.pdf: over 4 MB');
        Mail::assertNothingSent();

        $page->call('leaveOut', $big->id)->call('send')->assertHasNoErrors();
        Mail::assertSentCount(1);
    }

    public function test_it_is_not_sent_once_the_contractor_has_been_notified_by_someone_else(): void
    {
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'));
        $page = $this->page($renewal);
        $renewal->fresh()->tellContractor($this->staff, today(), 'phone', [$renewal->workers()->value('id')]);

        $page->call('send')->assertHasErrors('send')->assertNoRedirect();

        Mail::assertNothingSent();
        $this->assertSame(['phone', 0], [$renewal->workers()->value('contractor_told_via'), $renewal->emails()->count()]);
    }

    public function test_an_email_sent_can_be_read_and_sent_again_without_changing_the_renewal(): void
    {
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'));
        $this->page($renewal)->set('incoming', [$this->pdf('A04103260.pdf'), $this->pdf('Surat.docx')])
            ->set('to', 'wrong@megabina.test')->set('message', "Dear Encik Izzat,\nReady.")->call('send')->assertHasNoErrors();
        $first = $renewal->emails()->sole();

        // Anyone who opens the renewal reads it; view only, without sending it again
        $viewer = User::factory()->create(['role' => User::ROLE_STAFF, 'view_only_modules' => ['renewal']]);
        $again = route('renewals.notify-email', ['renewal' => $renewal, 'again' => $first->id]);
        Livewire::actingAs($viewer)->withQueryParams(['tab' => 'log'])->test(Show::class, ['renewal' => $renewal])
            ->assertSee('wrong@megabina.test')->call('openEmail', $first->id)->assertSee('Dear Encik Izzat,')->assertDontSee($again);
        $this->actingAs($viewer)->get($again)->assertForbidden();

        $this->page($renewal->fresh(), ['again' => (string) $first->id])
            ->assertSet('to', 'wrong@megabina.test')->assertSet('message', "Dear Encik Izzat,\nReady.")
            ->set('to', 'office@megabina.test')->call('send')->assertHasNoErrors();

        Mail::assertSentCount(2);
        $second = $renewal->emails()->first();
        $this->assertSame(['office@megabina.test', ['A04103260.pdf', 'Surat.docx']], [$second->sent_to, array_column($second->attachments, 'name')]);
        $this->assertSame(['contractor_told', 'contractor_told'], [$renewal->fresh()->status, $renewal->workers()->value('stage')]);
        $this->assertSame('Contractor emailed again from SKIM (office@megabina.test).', $renewal->logs()->value('remarks'));

        // Handed over, the renewal is done and locked: read only
        $renewal->refresh()->handOver($this->staff, today(), 'counter', null, [$renewal->workers()->value('id')]);
        Livewire::actingAs($this->staff)->test(Show::class, ['renewal' => $renewal->fresh()])->call('openEmail', $first->id)->assertSee('Dear Encik Izzat,')->assertDontSee($again);
        $this->actingAs($this->staff)->get($again)->assertForbidden();

        // An email of another renewal is not found here
        $other = $this->renewal($this->worker('Thura Oo', 'A04103261'));
        $this->actingAs($this->staff)->get(route('renewals.notify-email', ['renewal' => $other, 'again' => $first->id]))->assertNotFound();
    }

    public function test_the_live_server_does_not_send_until_its_email_is_set_up(): void
    {
        config(['mail.default' => 'log']);
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'));
        $this->page($renewal)->assertSee('Emails don\'t go out from here yet');

        app()->detectEnvironment(fn () => 'production');
        $this->page($renewal)->assertSee('SKIM can\'t send emails yet')->call('send')->assertForbidden();

        Mail::assertNothingSent();
        $this->assertSame('tp_received', $renewal->workers()->value('stage'));

        config(['mail.default' => 'smtp', 'mail.from.address' => 'hello@example.com']);
        $this->page($renewal)->assertSee('MAIL_FROM_ADDRESS');
    }

    public function test_the_message_goes_as_written_with_its_lists_in_columns(): void
    {
        $renewal = $this->renewal($this->worker('Kyaw Zin', 'A04103260'));
        $email = $renewal->emails()->create([
            'kind' => 'ready', 'sent_to' => 'office@megabina.test', 'subject' => 'Ready', 'message' => "Dear <b>Izzat</b> & co,\n\nReady:\nKyaw Zin\tA04103260\n\nThank you.",
            'worker_ids' => [], 'attachments' => [], 'sent_by' => 'Nurul Nadia', 'sent_by_id' => $this->staff->id, 'sent_at' => now(),
        ]);

        $mail = new PassportsReady($email);

        $mail->assertSeeInHtml('Dear <b>Izzat</b> & co,');
        $mail->assertDontSeeInHtml('<b>Izzat</b>', false);
        $mail->assertSeeInOrderInHtml(['<td', 'Kyaw Zin</td>', 'A04103260</td>', 'Thank you.'], false);
        $mail->assertSeeInText("Dear <b>Izzat</b> & co,\n\nReady:\nKyaw Zin\tA04103260\n\nThank you.");
    }
}
