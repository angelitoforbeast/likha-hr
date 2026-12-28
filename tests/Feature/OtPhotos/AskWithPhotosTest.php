<?php

namespace Tests\Feature\OtPhotos;

use App\Models\AttendanceChangeRequest;
use App\Services\AttendanceChangeRefused;
use App\Services\AttendanceChangeRequestService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestDox;

/** S-020.1: overtime is asked with photo proof, on every path. S-020.5: pay does not change. */
class AskWithPhotosTest extends OtPhotoTestCase
{
    #[TestDox('S-020.1.1 HR asks 2 h with 3 photos: one waiting request, 3 files, nothing official')]
    public function test_s_020_1_1_ask_with_photos(): void
    {
        $official = $this->official();

        $reply = $this->askOt(2, $this->photos(3))->assertStatus(200)->assertJson(['pending' => true, 'message' => 'Sent for approval.']);

        $request = $this->otRequest();
        $this->assertSame(['pending', '120'], [$request['status'], $request['new_value']]);
        $this->assertCount(3, $request['photos']);
        $this->assertSame(1, $this->requestCount());
        $this->assertEqualsCanonicalizing(array_map(fn ($name) => "ot-photos/{$name}.jpg", $request['photos']), $this->files());
        foreach ($request['photos'] as $name) {
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $name);
        }
        $this->assertSame($official, $this->official());
        $this->assertSame(3, count($reply->json('day_requests.0.photos')));
    }

    #[TestDox('S-020.1.2 no photo: refused with a clear message; no request, no file')]
    public function test_s_020_1_2_no_photo(): void
    {
        $this->askOt(2)->assertStatus(422)->assertJson(['success' => false, 'message' => self::NEEDS_PHOTO]);
        // An admin asks as HR does.
        $this->askOt('0.25', [], $this->m)->assertStatus(422)->assertJson(['message' => self::NEEDS_PHOTO]);

        $this->assertSame(0, $this->requestCount());
        $this->assertSame([], $this->files());
    }

    #[TestDox('S-020.1.3 the photo is asked for on every path that can add overtime')]
    public function test_s_020_1_3_every_path(): void
    {
        // With times in the same save, on a day without a row: nothing of the save is kept.
        $this->saveAll($this->h, $this->e1, self::DN, self::FOUR_TIMES + ['approved_ot_hours' => '1', 'photos' => []])
            ->assertStatus(422)->assertJson(['message' => self::NEEDS_PHOTO]);
        $this->assertSame(0, $this->requestCount());

        // A request that lowers needs none; raising that same request does, by asking again and by "change".
        $this->official120();
        $this->askOt(1)->assertStatus(200);
        $request = $this->otRequest();
        $this->askOt(3)->assertStatus(422)->assertJson(['message' => self::NEEDS_PHOTO]);
        $this->actingAs($this->h)->postJson("/attendance-requests/{$request['id']}/change", ['new_value' => '3', 'reason' => self::REASON])
            ->assertStatus(422)->assertJson(['message' => self::NEEDS_PHOTO]);
        $this->assertSame(['60', 1], [$this->otRequest()['new_value'], (int) $this->otRequest()['version']]);

        // The service itself refuses, whoever calls it.
        try {
            app(AttendanceChangeRequestService::class)->submit(
                $this->e2, self::DR, [AttendanceChangeRequest::FIELD_OVERTIME => '30'], self::REASON, $this->h, 'anything'
            );
            $this->fail('the service took an overtime request without a photo');
        } catch (AttendanceChangeRefused $e) {
            $this->assertSame(self::NEEDS_PHOTO, $e->getMessage());
        }

        // The bulk action and the Attendance Viewer cannot ask for overtime at all.
        $this->actingAs($this->h)->postJson('/attendance-calendar/bulk-action', [
            'date' => self::DR, 'employee_ids' => [$this->e2->id], 'action' => 'set_times', 'time_in' => '08:00',
            'approved_ot_hours' => '2', 'reason' => self::REASON,
        ])->assertStatus(200);
        $this->actingAs($this->h)->postJson('/attendance/override', [
            'employee_id' => $this->e2->id, 'work_date' => self::DR, 'field' => 'approved_overtime_minutes', 'new_value' => '120', 'reason' => self::REASON,
        ])->assertStatus(422);
        $this->assertNull($this->otRequest($this->e2));
    }

    #[TestDox('S-020.1.4 lowering, 0 and revert to auto need no photo and may carry one')]
    public function test_s_020_1_4_lowering_needs_none(): void
    {
        $this->official120();
        $this->askOt(1)->assertStatus(200)->assertJson(['pending' => true]);
        $this->askOt(0)->assertStatus(200);
        $this->saveAll($this->h, $this->e1, self::DR, ['clear_approved_ot' => true, 'photos' => []])->assertStatus(200);
        $this->assertNull($this->otRequest()['new_value']);
        $this->assertSame([], $this->files());

        $this->saveAll($this->h, $this->e1, self::DR, ['clear_approved_ot' => '1', 'photos' => $this->photos(1)])->assertStatus(200);
        $this->assertCount(1, $this->otRequest()['photos']);

        // The page sends "0" on a day whose overtime is still automatic: nothing is added.
        $this->punchedDay($this->e2, self::DR, ['08:00:00', '12:00:00', '13:00:00', '17:00:00']);
        $this->saveAll($this->h, $this->e2, self::DR, ['approved_ot_hours' => '0', 'photos' => []])->assertStatus(200)->assertJson(['pending' => true]);
    }

    #[TestDox('S-020.1.5 asking again keeps the photos already sent and adds the new ones, 10 at most')]
    public function test_s_020_1_5_ask_again(): void
    {
        $this->askOt(2, $this->photos(2))->assertStatus(200);
        $first = $this->otRequest();

        $this->askOt(3)->assertStatus(200)->assertJson(['pending' => true]);
        $this->assertSame([$first['id'], '180', $first['photos']], [$this->otRequest()['id'], $this->otRequest()['new_value'], $this->otRequest()['photos']]);

        // The same value and reason with a new photo is a change too.
        $this->askOt(3, $this->photos(1))->assertStatus(200)->assertJson(['message' => 'Sent for approval.']);
        $this->assertSame($first['photos'], array_slice($this->otRequest()['photos'], 0, 2));
        $this->assertCount(3, $this->otRequest()['photos']);

        $this->askOt(4, $this->photos(8))->assertStatus(422)
            ->assertJson(['message' => 'A request can have up to 10 photos. This one already has 3.']);
        $this->assertSame('180', $this->otRequest()['new_value']);
        $this->assertCount(3, $this->files());

        // Another person's overtime request on the day still refuses the whole save, and leaves no file.
        $this->askOt(1, $this->photos(1), $this->h2)->assertStatus(409);
        $this->assertCount(3, $this->files());

        // After a withdrawal the next request is a new one: it needs its own photo.
        $this->actingAs($this->h)->postJson("/attendance-requests/{$first['id']}/withdraw")->assertStatus(200);
        $this->askOt(2)->assertStatus(422);
        $this->assertCount(3, $this->files(), 'the withdrawn request keeps its photos');
    }

    #[TestDox('S-020.1.6 the CEO saves without a photo; with photos they are kept with the saved overtime')]
    public function test_s_020_1_6_ceo(): void
    {
        $this->askOt(2, [], $this->c)->assertStatus(200)->assertJson(['ot_changed' => true]);
        $this->assertEquals(120, $this->day($this->e1, self::DR)['approved_overtime_minutes']);
        $this->assertSame(0, $this->requestCount());

        $this->askOt(3, $this->photos(2), $this->c)->assertStatus(200)->assertJson(['ot_changed' => true]);
        $this->assertEquals(180, $this->day($this->e1, self::DR)['approved_overtime_minutes']);
        $kept = $this->otRequest();
        $this->assertCount(2, $kept['photos']);
        $this->assertSame(['approved', '120', '180'], [$kept['status'], $kept['old_value'], $kept['new_value']]);
        $this->assertSame(0, $this->requestCount('pending'));

        $cell = $this->cell($this->calendar($this->h), $this->e1, self::DR);
        $this->assertStringContainsString($kept['photos'][1], $cell);
        // The history says who saved it, not that the CEO asked and approved.
        $this->assertStringNotContainsString('"requested_by":"Ceo Tester"', $cell);
        $this->actingAs($this->c)->get('/approvals?status=approved')->assertStatus(200)->assertSee($kept['photos'][0], false)
            ->assertSee('Saved directly by the CEO');
    }

    #[TestDox('S-020.1.7 photos without an overtime change are refused, never lost in silence')]
    public function test_s_020_1_7_photos_without_overtime(): void
    {
        $this->official120();
        $this->askOt(2, $this->photos(1))->assertStatus(422)
            ->assertJson(['message' => 'The overtime is already that value, so nothing was saved.']);
        $this->saveAll($this->h, $this->e1, self::DR, ['time_in' => '08:00', 'photos' => $this->photos(1)])->assertStatus(422);
        $this->saveAll($this->h, $this->e1, self::DN, ['approved_ot_hours' => '2', 'photos' => $this->photos(1)])->assertStatus(422)
            ->assertJson(['message' => 'There is no attendance on this date yet. Enter the times first, then the overtime. Nothing was saved.']);
        $this->askOt(2, $this->photos(1), $this->c)->assertStatus(422);

        $this->assertSame(0, $this->requestCount());
        $this->assertSame([], $this->files());
    }

    #[TestDox('S-020.5 a request with photos pays nothing before it is approved')]
    public function test_s_020_5_payroll_untouched(): void
    {
        $before = $this->payrollOf($this->e1);
        $this->askOt(2, $this->photos(2))->assertStatus(200);
        $request = $this->otRequest();
        $this->assertSame($before, $this->payrollOf($this->e1));

        $this->addPhotos($this->h, $request['id'], $this->photos(1))->assertStatus(200);
        $this->assertSame($before, $this->payrollOf($this->e1));

        $this->approve($this->c, $this->e1, self::DR)->assertStatus(200);
        $this->assertGreaterThan((float) $before['ot_pay'], (float) $this->payrollOf($this->e1)['ot_pay']);
        $this->assertSame(1, DB::table('attendance_overrides')->where('field', 'approved_overtime_minutes')->count());
    }
}
