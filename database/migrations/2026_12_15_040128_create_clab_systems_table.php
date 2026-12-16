<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * CLAB's systems on the sign-in page carousel, as SKIM had them in code: SKIM first (it shows its Home boxes, so
     * it has no screenshot), then each system with the web copy of its sign-in page in public/images/systems.
     */
    private const STARTING_SYSTEMS = [
        ['Sistem SKIM', 'Contractors, foreign workers, VDR, PLKS renewals and local transfers, in one system.', null],
        ['e-Salary', "Workers' pay and payslips: basic salary, allowances, EPF and SOCSO.", 'e-salary'],
        ['e-Booking', 'Workplace reservations: meeting rooms, pool cars and laptops.', 'e-booking'],
        ['e-CLAB Portal', "Contractors' foreign worker applications at their fingertips: e-FOMEMA, e-Contractor, e-Lanjutan and e-COM.", 'e-clab-portal'],
        ['e-Tuntutan', 'Foreign worker insurance claims for FWHS, Green Card and PERKESO, from submission to closure.', 'e-tuntutan'],
        ['Aduan System', 'Lodge a complaint and follow it until it is resolved.', 'aduan'],
        ['e-PKK Portal', "CIDB's e-PKK portal, now at epkk.com.my.", 'e-pkk'],
        ['e-Biodata', "Candidate workers' biodata from recruiters: the solution to your manpower needs.", 'e-biodata'],
        ['e-CLAB Online', "CLAB's payment dashboard: accurate data, instant access.", 'e-clab-online'],
    ];

    public function up(): void
    {
        Schema::create('clab_systems', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->string('description', 200);
            $table->string('screenshot')->nullable();
            $table->boolean('is_skim')->default(false);
            $table->boolean('is_visible')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();

        DB::table('clab_systems')->insert(array_map(fn (array $system, int $i): array => [
            'name' => $system[0],
            'description' => $system[1],
            'screenshot' => $system[2] ? "images/systems/{$system[2]}.jpg" : null,
            'is_skim' => $system[2] === null,
            'is_visible' => true,
            'sort_order' => $i + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::STARTING_SYSTEMS, array_keys(self::STARTING_SYSTEMS)));
    }

    public function down(): void
    {
        Schema::dropIfExists('clab_systems');
    }
};
