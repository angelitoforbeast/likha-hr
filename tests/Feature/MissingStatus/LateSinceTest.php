<?php

namespace Tests\Feature\MissingStatus;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/** Spec 024: a status that starts after days the person came in leaves those days unpaid. The screen says so. */
class LateSinceTest extends MissingStatusTestCase
{
    /** The unpaid days the row knows, or null. */
    private function openDays(\App\Models\Employee $employee): ?array
    {
        return preg_match('/data-open-days="([^"]*)"/', (string) $this->rowOf($this->page($this->h), $employee), $m)
            ? json_decode(html_entity_decode($m[1], ENT_QUOTES), true) : null;
    }

    #[TestDox('S-024.4.1 each row knows the days the person came in, without days in a final cutoff or under an earlier status')]
    public function test_s_024_4_1_the_days_of_a_row(): void
    {
        DB::table('payroll_runs')->insert(['cutoff_start' => '2026-11-11', 'cutoff_end' => '2026-11-25', 'created_by' => $this->c->id,
            'status' => 'final', 'created_at' => now(), 'updated_at' => now()]);
        $ana = $this->person('Employee Ana');
        $this->cameIn($ana, '2026-11-24', '2026-11-26', '2026-12-22');
        $ben = $this->person('Employee Ben');
        $this->statusRow($ben, '2026-01-05', '2026-12-03', $this->training);
        $this->cameIn($ben, '2026-12-03', '2026-12-04');
        $cora = $this->person('Employee Cora');

        $this->assertSame(['2026-11-26', '2026-12-22'], $this->openDays($ana));
        $this->assertSame(['2026-12-04'], $this->openDays($ben));
        $this->assertSame([], $this->openDays($cora));
    }

    #[TestDox('S-024.4.2 saving a later "Since" says how many days will not be paid; an early one says nothing')]
    public function test_s_024_4_2_said_after_the_save(): void
    {
        $ana = $this->person('Employee Ana');
        $ben = $this->person('Employee Ben');
        $cora = $this->person('Employee Cora');
        foreach ([$ana, $ben, $cora] as $employee) {
            $this->cameIn($employee, '2026-12-22', '2026-12-23');
        }

        $this->give($this->h, $ana, $this->regular, self::TODAY);
        $this->assertStringContainsString(
            'Saved. Employee Ana is Regular since Dec 29, 2026. Came in on 2 days before this date, from Dec 22, 2026. Those days will not be paid.',
            $this->text($this->page($this->h))
        );
        $this->give($this->h, $ben, $this->regular, '2026-12-23');
        $this->assertStringContainsString('Came in on 1 day before this date, Dec 22, 2026. That day will not be paid.', $this->text($this->page($this->h)));
        $this->give($this->h, $cora, $this->regular, '2026-12-22');
        $this->assertSame(1, preg_match('/id="missingStatusSaved".*?<form/s', $this->page($this->h), $m));
        $text = $this->text($m[0]);
        $this->assertStringContainsString('Employee Cora is Regular since Dec 22, 2026.', $text);
        $this->assertStringNotContainsString('not be paid.', $text);
    }
}
