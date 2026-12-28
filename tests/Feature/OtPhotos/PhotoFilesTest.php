<?php

namespace Tests\Feature\OtPhotos;

use App\Models\AttendanceChangeRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestDox;

/** S-020.2: only real pictures are kept, small and without hidden data; a failure leaves nothing behind. */
class PhotoFilesTest extends OtPhotoTestCase
{
    #[TestDox('S-020.2.1 a file that is not a JPG, PNG or WebP picture is refused, whatever its name')]
    public function test_s_020_2_1_not_a_picture(): void
    {
        $image = imagecreatetruecolor(10, 10);
        ob_start();
        imagegif($image);
        $gif = ob_get_clean();
        $file = UploadedFile::fake()->image('a.png', 300, 300);
        $png = file_get_contents($file->getRealPath());

        $bad = [
            'php'     => '<?php echo "x";',
            'svg'     => '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>',
            'html'    => '<html><body><script>alert(1)</script></body></html>',
            'pdf'     => "%PDF-1.4\n1 0 obj\n<<>>\nendobj",
            'gif'     => $gif,
            'cut png' => substr($png, 0, 60),
            'heic'    => "\0\0\0\x18ftypheic\0\0\0\0mif1heic" . str_repeat("\0", 64),
            'empty'   => '',
        ];
        foreach ($bad as $kind => $content) {
            // The good one before it must not be left on the disk either.
            $reply = $this->askOt(2, [...$this->photos(1), $this->upload($content)]);
            $this->assertSame(422, $reply->status(), $kind);
            $this->assertStringContainsString('JPG, PNG or WebP', $reply->json('message'), $kind);
        }

        // A size in the header that would fill the server's memory is refused before it is opened.
        $bomb = substr_replace($png, pack('NN', 30000, 30000), 16, 8);
        $this->askOt(2, [$this->upload($bomb)])->assertStatus(422);

        $this->assertSame(0, $this->requestCount());
        $this->assertSame([], $this->files());
    }

    #[TestDox('S-020.2.2 more than 10 photos, or one over 10 MB, is refused')]
    public function test_s_020_2_2_limits(): void
    {
        $this->askOt(2, $this->photos(11))->assertStatus(422)->assertJson(['message' => 'You can send up to 10 photos.']);
        $this->askOt(2, [UploadedFile::fake()->create('big.jpg', 10241, 'image/jpeg')])
            ->assertStatus(422)->assertJson(['message' => 'Each photo can be up to 10 MB.']);
        $this->saveAll($this->h, $this->e1, self::DR, ['approved_ot_hours' => '2', 'photos' => 'text'])->assertStatus(422);
        $this->saveAll($this->h, $this->e1, self::DR, ['approved_ot_hours' => '2', 'photos' => ['text']])->assertStatus(422);

        $this->assertSame(0, $this->requestCount());
        $this->assertSame([], $this->files());
        $this->askOt(2, $this->photos(10))->assertStatus(200);
        $this->assertCount(10, $this->files());
    }

    #[TestDox('S-020.2.3 a big PNG or WebP is kept as a JPG of 1600 on the long side; a small one keeps its size')]
    public function test_s_020_2_3_shrunk(): void
    {
        $webp = imagecreatetruecolor(1000, 2000);
        ob_start();
        imagewebp($webp);
        $webp = ob_get_clean();

        $this->askOt(2, [UploadedFile::fake()->image('a.png', 3000, 2000), $this->upload($webp, 'b.webp'), ...$this->photos(1, 60, 40)])->assertStatus(200);

        $sizes = array_map(function ($name) {
            $info = getimagesizefromstring(Storage::disk('local')->get("ot-photos/{$name}.jpg"));

            return [$info[0], $info[1], $info['mime']];
        }, $this->otRequest()['photos']);
        $this->assertSame([[1600, 1067, 'image/jpeg'], [800, 1600, 'image/jpeg'], [60, 40, 'image/jpeg']], $sizes);
    }

    #[TestDox('S-020.2.4 the location and every other hidden part is gone, and a sideways photo is upright')]
    public function test_s_020_2_4_exif(): void
    {
        $jpeg = $this->sidewaysJpegWithLocation();
        $path = tempnam(sys_get_temp_dir(), 'exif');
        file_put_contents($path, $jpeg);
        $before = exif_read_data($path);
        @unlink($path);
        $this->assertSame([6, 'N'], [$before['Orientation'], $before['GPSLatitudeRef']], 'the test picture has what must go');

        $this->askOt(2, [$this->upload($jpeg . '<?php echo 1; ?>')])->assertStatus(200);

        $stored = Storage::disk('local')->get('ot-photos/' . $this->otRequest()['photos'][0] . '.jpg');
        $this->assertStringNotContainsString('Exif', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
        $image = imagecreatefromstring($stored);
        // Turned a quarter to the right: the left half (red) is now the top.
        $this->assertSame([40, 80], [imagesx($image), imagesy($image)]);
        $top = imagecolorsforindex($image, imagecolorat($image, 20, 15));
        $bottom = imagecolorsforindex($image, imagecolorat($image, 20, 65));
        $this->assertGreaterThan(200, $top['red']);
        $this->assertGreaterThan(200, $bottom['blue']);
    }

    #[TestDox('S-020.2.5 a file that cannot be stored means no request; a request that fails means no file')]
    public function test_s_020_2_5_all_or_nothing(): void
    {
        // The second write fails.
        $real = Storage::disk('local');
        $writes = 0;
        $disk = \Mockery::mock($real)->makePartial();
        $disk->shouldReceive('put')->andReturnUsing(function (...$args) use ($real, &$writes) {
            return ++$writes === 2 ? false : $real->put(...$args);
        });
        Storage::set('local', $disk);
        $this->askOt(2, $this->photos(3))->assertStatus(500)
            ->assertJson(['success' => false, 'message' => 'The photos could not be saved. Nothing was sent. Please try again.']);
        Storage::set('local', $real);
        $this->assertSame(2, $writes);
        $this->assertSame(0, $this->requestCount());
        $this->assertSame([], $this->files());

        // The photos are stored, then the request cannot be: for HR, and for the CEO's own save.
        $stored = 0;
        AttendanceChangeRequest::creating(function () use (&$stored) {
            $stored = count($this->files());
            throw new \RuntimeException('the database said no');
        });
        $this->askOt(2, $this->photos(3))->assertStatus(500);
        $this->assertSame(3, $stored, 'the files were there when it failed');
        $this->assertSame([], $this->files());
        $this->askOt(2, $this->photos(3), $this->c)->assertStatus(500);
        $this->assertSame([], $this->files());
        $this->assertNull($this->day($this->e1, self::DR)['approved_overtime_minutes'], 'the CEO\'s save is undone as a whole');
        AttendanceChangeRequest::flushEventListeners();
    }
}
