<?php

namespace Tests\Feature\OtPhotos;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestDox;

/** S-020.3: who may see a photo and who may add one. */
class PhotoAccessTest extends OtPhotoTestCase
{
    #[TestDox('S-020.3.1 the CEO and users of the calendar get the picture, private and not guessed at by the browser')]
    public function test_s_020_3_1_allowed(): void
    {
        $this->askOt(2, $this->photos(2))->assertStatus(200);
        $url = $this->photoUrl($this->otRequest(), 1);

        foreach ([$this->c, $this->h, $this->h2, $this->m] as $user) {
            $reply = $this->actingAs($user)->get($url)->assertStatus(200)
                ->assertHeader('Content-Type', 'image/jpeg')
                ->assertHeader('X-Content-Type-Options', 'nosniff');
            $cache = $reply->headers->get('Cache-Control');
            $this->assertStringContainsString('private', $cache);
            $this->assertStringContainsString('no-cache', $cache, 'the sign-in is checked at every view');
            $this->assertStringNotContainsString('public', $cache);
            $this->assertSame(Storage::disk('local')->get('ot-photos/' . $this->otRequest()['photos'][1] . '.jpg'), $reply->streamedContent());
        }
        // Asked again, the browser may use what it has, after the same check.
        $this->actingAs($this->h)->get($url, ['If-None-Match' => $reply->headers->get('ETag')])->assertStatus(304);
    }

    #[TestDox('S-020.3.2 no calendar permission: 403, the same for a photo that does not exist; a guest gets the login page')]
    public function test_s_020_3_2_refused(): void
    {
        $this->askOt(2, $this->photos(1))->assertStatus(200);
        $url = $this->photoUrl($this->otRequest());

        DB::table('feature_permissions')->where('feature_key', 'nav_attendance_calendar')->where('role', 'admin')->update(['can_view' => false]);
        // Nor a CEO who is not one any more: the role is read now, not when the page was opened.
        $formerCeo = User::factory()->create(['role' => 'ceo', 'name' => 'Former Ceo']);
        DB::table('users')->where('id', $formerCeo->id)->update(['role' => 'admin']);
        foreach ([$this->m, $formerCeo->fresh()] as $user) {
            $this->actingAs($user)->get($url)->assertStatus(403);
            $this->actingAs($user)->get('/attendance-requests/999999/photos/' . str_repeat('a', 40))->assertStatus(403);
        }

        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect('/login');
        // There is no public address for the file.
        $this->assertStringStartsWith('ot-photos/', $this->files()[0]);
        $this->assertSame([], Storage::disk('local')->allFiles('public'));
    }

    #[TestDox('S-020.3.3 a photo is found only under its own request')]
    public function test_s_020_3_3_other_address(): void
    {
        $this->askOt(2, $this->photos(1))->assertStatus(200);
        $request = $this->otRequest();
        $this->saveAll($this->h, $this->e1, self::DN, ['time_in' => '08:00'])->assertStatus(200);
        $other = $this->pending($this->e1, self::DN)['time_in']['id'];

        $this->actingAs($this->h);
        $this->get("/attendance-requests/{$other}/photos/{$request['photos'][0]}")->assertStatus(404);
        $this->get("/attendance-requests/{$request['id']}/photos/" . str_repeat('a', 40))->assertStatus(404);
        $this->get("/attendance-requests/{$request['id']}/photos/..%2F..%2F.env")->assertStatus(404);
        $this->get("/attendance-requests/{$request['id']}/photos/{$request['photos'][0]}.jpg")->assertStatus(404);

        // A file that is gone from the disk is a missing page, not an error.
        Storage::disk('local')->delete($this->files());
        $this->get($this->photoUrl($request))->assertStatus(404);
    }

    #[TestDox('S-020.3.4 HR adds photos to its own waiting request; the CEO must look again before approving')]
    public function test_s_020_3_4_add_more(): void
    {
        $this->askOt(2, $this->photos(1))->assertStatus(200);
        $request = $this->otRequest();
        $seen = $this->seen($this->e1, self::DR);

        $reply = $this->addPhotos($this->h, $request['id'], $this->photos(2))->assertStatus(200)
            ->assertJson(['success' => true, 'message' => '2 photos added.']);
        $this->assertCount(3, $reply->json('day_requests.0.photos'));
        $after = $this->otRequest();
        $this->assertSame($request['photos'][0], $after['photos'][0]);
        $this->assertCount(3, $after['photos']);
        $this->assertSame([$request['new_value'], $request['reason']], [$after['new_value'], $after['reason']]);

        $this->approve($this->c, $this->e1, self::DR, ['seen' => $seen])->assertStatus(409);
        $this->approve($this->c, $this->e1, self::DR)->assertStatus(200);
        $this->assertCount(3, $this->otRequest()['photos'], 'they stay after the approval');

        $this->addPhotos($this->h, $request['id'], $this->photos(1))->assertStatus(409);
        $this->assertCount(3, $this->files());
    }

    #[TestDox('S-020.3.5 nobody adds photos to another person\'s, a decided or another kind of request, or on a locked date')]
    public function test_s_020_3_5_add_refused(): void
    {
        $this->askOt(2, $this->photos(1))->assertStatus(200);
        $id = $this->otRequest()['id'];
        $this->saveAll($this->h, $this->e1, self::DN, ['time_in' => '08:00'])->assertStatus(200);
        $timeId = $this->pending($this->e1, self::DN)['time_in']['id'];

        $this->addPhotos($this->h2, $id, $this->photos(1))->assertStatus(403);
        $this->addPhotos($this->c, $id, $this->photos(1))->assertStatus(403);
        $this->addPhotos($this->h, $timeId, $this->photos(1))->assertStatus(422);
        $this->addPhotos($this->h, $id, [])->assertStatus(422)->assertJson(['message' => 'Choose at least one photo.']);
        $this->addPhotos($this->h, $id, $this->photos(10))->assertStatus(422)
            ->assertJson(['message' => 'A request can have up to 10 photos. This one already has 1.']);
        $this->addPhotos($this->h, $id, [$this->upload('not a picture')])->assertStatus(422);
        $this->lock(self::DR);
        $this->addPhotos($this->h, $id, $this->photos(1))->assertStatus(423);

        $this->assertCount(1, $this->files());
        $this->assertSame(1, (int) $this->otRequest()['version']);
    }
}
