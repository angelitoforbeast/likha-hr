<?php

namespace Tests\Feature\OtPhotos;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/** S-020.4: where the photos show. */
class PhotoScreensTest extends OtPhotoTestCase
{
    /** An overtime request as it was made before this release: no photo. */
    private function requestWithoutPhoto(): void
    {
        $this->punchedDay($this->e2, self::DR, ['08:00:00', '12:00:00', '13:00:00', '19:00:00']);
        DB::table('attendance_change_requests')->insert([
            'employee_id' => $this->e2->id, 'work_date' => self::DR, 'field' => 'approved_overtime_minutes',
            'new_value' => '90', 'old_value' => null, 'day_state' => json_encode(['has_day_row' => true, 'is_rest_day' => false, 'is_sil' => false]),
            'reason' => 'Inventory', 'origin' => 'save_all', 'requested_by' => $this->h->id, 'status' => 'pending', 'pending_marker' => 1,
            'version' => 1, 'created_at' => '2026-10-06 09:00:00', 'updated_at' => '2026-10-06 09:00:00',
        ]);
    }

    /** The card of one employee on the Approvals page. */
    private function card(string $html, string $name): string
    {
        foreach (preg_split('/(?=<div class="approval-entry )/', $html) as $part) {
            if (str_starts_with($part, '<div class="approval-entry ') && str_contains($part, '<span class="fw-bold">' . $name)) {
                return $part;
            }
        }
        $this->fail("no card for {$name}");
    }

    #[TestDox('S-020.4.1 the approvals card shows each photo and the count, and "No photo" where there is none; both can be approved')]
    public function test_s_020_4_1_approvals_cards(): void
    {
        $this->askOt(2, $this->photos(3))->assertStatus(200);
        $this->requestWithoutPhoto();
        $this->saveAll($this->h, $this->e1, self::DN, ['time_in' => '08:00'])->assertStatus(200);

        $html = $this->actingAs($this->c)->get('/approvals')->assertStatus(200)->getContent();
        $with = $this->card($html, 'Employee One');
        foreach ($this->otRequest()['photos'] as $n => $name) {
            $this->assertStringContainsString("/photos/{$name}", $with);
            $this->assertStringContainsString('aria-label="Open photo ' . ($n + 1) . ' of 3"', $with);
        }
        $this->assertStringContainsString('data-ot-photos="3"', $with);
        $this->assertStringContainsString('3 photos', $with);
        $this->assertStringNotContainsString('No photo', $with);
        $without = $this->card($html, 'Employee Two');
        $this->assertStringContainsString('data-ot-photos="0"', $without);
        $this->assertStringContainsString('No photo', $without);
        $this->assertStringContainsString('id="photoViewer"', $html);

        // A request about something else says nothing about photos.
        $this->assertSame(2, substr_count($html, 'data-ot-photos="'));

        $this->approve($this->c, $this->e1, self::DR)->assertStatus(200);
        $this->approve($this->c, $this->e2, self::DR)->assertStatus(200);
        $this->assertEquals(90, $this->day($this->e2, self::DR)['approved_overtime_minutes']);
    }

    #[TestDox('S-020.4.2 the Approved, Rejected and Withdrawn lists keep showing the photos')]
    public function test_s_020_4_2_past_lists(): void
    {
        $decide = [
            'approved'  => fn () => $this->approve($this->c, $this->e1, self::DR)->assertStatus(200),
            'rejected'  => fn () => $this->reject($this->c, $this->e1, self::DR)->assertStatus(200),
            'withdrawn' => fn () => $this->actingAs($this->h)->postJson('/attendance-requests/' . $this->otRequest()['id'] . '/withdraw')->assertStatus(200),
        ];
        foreach (array_keys($decide) as $n => $status) {
            $this->askOt($n + 1, $this->photos(2))->assertStatus(200);
            $decide[$status]();
            $names = $this->otRequest()['photos'];
            $this->assertCount(2, $names);
            $html = $this->actingAs($this->c)->get("/approvals?status={$status}")->assertStatus(200)->getContent();
            foreach ($names as $name) {
                $this->assertStringContainsString("/photos/{$name}", $html, $status);
            }
            $this->assertStringContainsString('id="photoViewer"', $html, $status);
        }
        $this->assertCount(6, $this->files());
    }

    #[TestDox('S-020.4.3 the calendar shows them on the waiting request, on a rejected one and in the edit history')]
    public function test_s_020_4_3_calendar(): void
    {
        $this->askOt(2, $this->photos(2))->assertStatus(200);
        $names = $this->otRequest()['photos'];
        $mine = $this->cell($this->calendar($this->h), $this->e1, self::DR);
        $this->assertStringContainsString("/photos/{$names[1]}", $mine);
        $this->assertStringContainsString('"can_add_photos":true', $mine);
        $this->assertStringContainsString('"can_add_photos":false', $this->cell($this->calendar($this->h2), $this->e1, self::DR));

        $this->reject($this->c, $this->e1, self::DR)->assertStatus(200);
        $rejected = $this->cell($this->calendar($this->h), $this->e1, self::DR);
        $this->assertStringContainsString("/photos/{$names[1]}", $rejected);
        $this->assertStringContainsString('"can_add_photos":false', $rejected);

        $this->askOt(1, $this->photos(1))->assertStatus(200);
        $new = $this->otRequest()['photos'][0];
        $this->approve($this->c, $this->e1, self::DR)->assertStatus(200);
        $done = $this->cell($this->calendar($this->h), $this->e1, self::DR);
        $this->assertSame(1, preg_match('/data-override-details="(.*?)" data-edited-fields/s', $done, $m));
        $history = json_decode($m[1], true);
        $this->assertCount(1, $history);
        $this->assertStringEndsWith("/photos/{$new}", $history[0]['photos'][0]);
        $this->assertSame(['Hr One', 'Ceo Tester'], [$history[0]['requested_by'], $history[0]['approved_by']]);
    }

    #[TestDox('S-020.4.4 the overtime box has the photo controls; the menu leaves the page on a phone')]
    public function test_s_020_4_4_controls(): void
    {
        $html = $this->calendar($this->h);
        foreach (['Add photos', 'Take photo', 'accept="image/jpeg,image/png,image/webp"', 'capture="environment"', 'id="photoViewer"'] as $part) {
            $this->assertStringContainsString($part, $html);
        }
        $this->assertStringContainsString('class="nav-toggle', $html);
        $this->assertStringContainsString('@media screen and (max-width: 767.98px)', $html);
    }
}
