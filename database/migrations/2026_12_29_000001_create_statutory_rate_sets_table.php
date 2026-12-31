<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Statutory rates kept by ZamPayroll (PAYE bands, NAPSA, NHIMA, SDL and the
 * tax treatment of gratuity and severance), each set effective from a month.
 * Read from the central (landlord) database by every company.
 *
 * Also adds employer contributions and SDL to each payslip record, so the
 * cost to the company can be shown and filed.
 *
 * Nothing existing is changed or deleted: company payroll rules keep their
 * rows; the engine simply stops reading statutory values from them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('statutory_rate_sets')) {
            Schema::create('statutory_rate_sets', function (Blueprint $table) {
                $table->id();
                $table->date('effective_from')->unique();
                $table->string('label', 120);
                $table->string('status', 20)->default('active');   // active | draft
                $table->json('rates');
                $table->text('notes')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });

            $base = [
                'paye' => ['bands' => [
                    ['upto' => 5100, 'rate' => 0],
                    ['upto' => 7100, 'rate' => 20],
                    ['upto' => 9200, 'rate' => 30],
                    ['upto' => null, 'rate' => 37],
                ]],
                'napsa' => ['employee_rate' => 5, 'employer_rate' => 5, 'monthly_ceiling' => 37236],
                'nhima' => ['employee_rate' => 1, 'employer_rate' => 1, 'basis' => 'basic'],
                'sdl' => ['rate' => 0.5],
                'termination' => ['gratuity' => 'napsa_only', 'severance' => 'napsa_only'],
            ];
            $y2027 = $base;
            $y2027['nhima']['basis'] = 'gross';

            DB::table('statutory_rate_sets')->insert([
                [
                    'effective_from' => '2026-01-01',
                    'label' => '2026 rates',
                    'status' => 'active',
                    'rates' => json_encode($base),
                    'notes' => 'The rates ZamPayroll used before this table existed. NAPSA ceiling K 37,236 a month (K 1,861.80 each side).',
                    'created_at' => now(), 'updated_at' => now(),
                ],
                [
                    'effective_from' => '2027-01-01',
                    'label' => '2027 rates',
                    'status' => 'draft',
                    'rates' => json_encode($y2027),
                    'notes' => "Draft: switch to Active once confirmed.\n- NHIMA moves to gross pay from January 2027.\n- NAPSA 2027 ceiling: update when NAPSA publishes it (2026 figure kept for now).\n- PAYE: the 2027 Budget proposes a 39.5% top band; not included until it is enacted and the threshold is confirmed.",
                    'created_at' => now(), 'updated_at' => now(),
                ],
            ]);
        }

        if (Schema::hasTable('payrolls')) {
            Schema::table('payrolls', function (Blueprint $table) {
                if (! Schema::hasColumn('payrolls', 'employer_napsa')) {
                    $table->decimal('employer_napsa', 12, 2)->nullable();
                    $table->decimal('employer_nhima', 12, 2)->nullable();
                    $table->decimal('sdl', 12, 2)->nullable();
                    $table->unsignedBigInteger('statutory_rate_set_id')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payrolls') && Schema::hasColumn('payrolls', 'employer_napsa')) {
            Schema::table('payrolls', function (Blueprint $table) {
                $table->dropColumn(['employer_napsa', 'employer_nhima', 'sdl', 'statutory_rate_set_id']);
            });
        }
        Schema::dropIfExists('statutory_rate_sets');
    }
};
