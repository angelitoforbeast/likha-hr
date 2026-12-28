<?php

namespace Tests\Feature\OtPhotos;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Approvals\ApprovalsTestCase;

/** Shared parts of the cases of spec 020: photo proof on overtime requests. */
abstract class OtPhotoTestCase extends ApprovalsTestCase
{
    protected const NEEDS_PHOTO = 'Add at least one photo as proof of the overtime.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        // The calendar permission as HR staff and admins have it on the live site.
        foreach (['hr_staff', 'admin'] as $role) {
            DB::table('feature_permissions')->updateOrInsert(
                ['feature_key' => 'nav_attendance_calendar', 'role' => $role],
                ['feature_label' => 'Attendance Calendar', 'category' => 'nav', 'can_view' => true, 'can_edit' => true]
            );
        }
    }

    /** @return UploadedFile[] */
    protected function photos(int $count = 1, int $width = 60, int $height = 40): array
    {
        return array_map(fn ($n) => UploadedFile::fake()->image("photo{$n}.jpg", $width, $height), range(1, $count));
    }

    /** A file with this content, whatever its name says. */
    protected function upload(string $content, string $name = 'photo.jpg'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    /** Overtime asked on E1's punched day. $photos null = the field is not sent at all. */
    protected function askOt(string|int|float $hours, array $photos = [], ?User $user = null, array $extra = [], ?string $reason = self::REASON): TestResponse
    {
        return $this->saveAll($user ?? $this->h, $this->e1, self::DR, ['approved_ot_hours' => (string) $hours, 'photos' => $photos] + $extra, $reason);
    }

    protected function addPhotos(User $user, int $requestId, array $photos): TestResponse
    {
        return $this->actingAs($user)->post("/attendance-requests/{$requestId}/photos", ['photos' => $photos], ['Accept' => 'application/json']);
    }

    /** The stored photo files. */
    protected function files(): array
    {
        return Storage::disk('local')->allFiles('ot-photos');
    }

    /** The overtime request of a day, newest first, as a plain array with `photos` = its photo names. */
    protected function otRequest(?Employee $employee = null, string $date = self::DR): ?array
    {
        $row = DB::table('attendance_change_requests')->where('employee_id', ($employee ?? $this->e1)->id)
            ->where('work_date', $date)->where('field', 'approved_overtime_minutes')->orderByDesc('id')->first();
        if (!$row) {
            return null;
        }
        $row = (array) $row;
        $row['photos'] = array_column(json_decode($row['details'] ?? 'null', true)['photos'] ?? [], 'name');

        return $row;
    }

    protected function photoUrl(array $request, int $index = 0): string
    {
        return "/attendance-requests/{$request['id']}/photos/{$request['photos'][$index]}";
    }

    protected function official120(): void
    {
        DB::table('attendance_days')->where('employee_id', $this->e1->id)->whereDate('work_date', self::DR)->update(['approved_overtime_minutes' => 120]);
    }

    /** A JPG of 80 × 40, red on the left and blue on the right, with an EXIF block: orientation 6 and a GPS part. */
    protected function sidewaysJpegWithLocation(): string
    {
        $image = imagecreatetruecolor(80, 40);
        imagefilledrectangle($image, 0, 0, 39, 39, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 40, 0, 79, 39, imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = ob_get_clean();

        // TIFF: IFD0 at 8 with two entries (orientation, GPS pointer), then the GPS part at 38.
        $tiff = "II*\0" . pack('V', 8)
            . pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, 6, 0)
            . pack('vvVV', 0x8825, 4, 1, 38)
            . pack('V', 0)
            . pack('v', 1) . pack('vvV', 0x0001, 2, 2) . "N\0\0\0" . pack('V', 0);
        $exif = "Exif\0\0" . $tiff;

        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
    }
}
