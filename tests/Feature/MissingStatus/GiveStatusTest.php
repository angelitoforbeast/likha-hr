<?php

namespace Tests\Feature\MissingStatus;

/** S-022.2: a status given in the row is saved as the employee page saves it. */
class GiveStatusTest extends MissingStatusTestCase
{
    public function test_s_022_2_1_same_row_as_the_employee_page(): void
    {
        $ana = $this->person('Ana Sample');
        $twin = $this->person('Twin Sample');

        $this->give($this->h, $ana, $this->regular, '2026-03-02')->assertRedirect(self::PAGE)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->menuCount($this->h));
        $this->actingAs($this->h)->post("/employees/{$twin->id}/add-status", [
            'employment_status_id' => $this->regular, 'effective_from' => '2026-03-02', 'effective_until' => '', 'remarks' => '',
        ]);

        $this->assertSame([[
            'employment_status_id' => $this->regular, 'effective_from' => '2026-03-02', 'effective_until' => null, 'remarks' => null,
        ]], $this->rowsOf('employee_status_history', $ana));
        $this->assertSame($this->rowsOf('employee_status_history', $twin), $this->rowsOf('employee_status_history', $ana));
        $this->assertNotEmpty($this->statusAudit($ana));
        $this->assertSame($this->statusAudit($twin), $this->statusAudit($ana));
        $this->assertSame('active', $this->statusOf($ana));
        $this->assertNull($this->menuCount($this->h));
    }

    public function test_s_022_2_1_message_and_today(): void
    {
        $ana = $this->person('Ana Sample');
        $ben = $this->person('Ben Sample');
        $this->give($this->h, $ana, $this->training, self::TODAY);

        $html = $this->page($this->h);
        $this->assertStringContainsString('Saved. Ana Sample is Training since Dec 29, 2026.', $this->text($html));
        $this->assertNull($this->rowOf($html, $ana));
        $this->assertNotNull($this->rowOf($html, $ben));
        $this->assertStringContainsString('id="navMissingStatusCount">1<', $html);
    }

    public function test_s_022_2_2_refused(): void
    {
        $ana = $this->person('Ana Sample');
        foreach ([
            'Choose a status.'                                  => [null, '2026-03-02'],
            'This status no longer exists. Choose another one.' => [9999, '2026-03-02'],
            'Enter the first day of this status.'               => [$this->regular, null],
            'This is not a date.'                               => [$this->regular, '2026-02-30'],
            'Check the year.'                                   => [$this->regular, '0026-03-02'],
            '"Since" must be today or earlier.'                 => [$this->regular, '2026-12-30'],
        ] as $message => [$status, $since]) {
            $this->give($this->h, $ana, $status, $since)
                ->assertRedirect(self::PAGE . '#employee-' . $ana->id)
                ->assertSessionHasErrors(["row.{$ana->id}" => 'Ana Sample: ' . $message]);
            $row = $this->text($this->rowOf($this->page($this->h), $ana));
            $this->assertStringContainsString($message, $row);
        }
        $this->give($this->h, $ana, ['x'], ['y'])->assertSessionHasErrors("row.{$ana->id}");

        $this->assertSame([], $this->rowsOf('employee_status_history', $ana));
        $this->assertSame(1, $this->menuCount($this->h));
    }

    public function test_s_022_2_2_what_was_typed_stays(): void
    {
        $ana = $this->person('Ana Sample');
        $this->give($this->h, $ana, $this->training, '2026-12-30');

        $row = $this->rowOf($this->page($this->h), $ana);
        $this->assertMatchesRegularExpression('/<option value="' . $this->training . '"\s+selected/', $row);
        $this->assertStringContainsString('value="2026-12-30"', $row);
    }

    public function test_s_022_2_3_two_people(): void
    {
        $ana = $this->person('Ana Sample');
        $this->give($this->h, $ana, $this->regular, '2026-03-02');
        $this->give($this->c, $ana, $this->training, '2026-05-04')
            ->assertRedirect(self::PAGE)
            ->assertSessionHas('warning', 'Ana Sample already has an employment status. Nothing was changed.');
        $this->assertCount(1, $this->rowsOf('employee_status_history', $ana));

        $ben = $this->person('Ben Sample');
        $this->left($this->h, [$ben->id => '2026-12-01']);
        $this->give($this->c, $ben, $this->regular, '2026-03-02')
            ->assertSessionHas('warning', 'Ben Sample is already inactive. Nothing was changed.');
        $this->assertSame([], $this->rowsOf('employee_status_history', $ben));
    }

    public function test_s_022_2_4_undo(): void
    {
        $ana = $this->person('Ana Sample');
        $this->give($this->h, $ana, $this->regular, '2026-03-02');
        $this->assertNull($this->menuCount($this->h, '/dashboard'));
        $this->give($this->h, $this->person('Ben Sample'), $this->regular, '2026-03-02');

        $html = $this->page($this->h);
        $this->assertSame(1, preg_match('/<form[^>]*action="([^"]+\/employees\/\d+\/status\/\d+)"[^>]*>(.*?)<\/form>/s', $html, $m));
        $this->assertStringContainsString('Undo', $m[2]);
        $this->assertStringContainsString('value="DELETE"', $m[2]);
        $this->actingAs($this->h)->delete($m[1], ['back_to' => 'missing-status'])
            ->assertRedirect(self::PAGE)->assertSessionHas('success', 'Undone. Ben Sample has no employment status again.');
        $this->assertSame(1, $this->menuCount($this->h));
        $this->assertCount(1, $this->rowsOf('employee_status_history', $ana), 'only the one that was undone');
    }
}