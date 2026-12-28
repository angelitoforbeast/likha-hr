<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The photo files of overtime requests: checked, shrunk and kept on the private disk under a
 * random name. Which photos belong to which request is in the request's `details`.
 *
 * Every photo is opened as a picture and written again as a new JPG. That is the check that it
 * is one (its name and its stated type are not trusted), and it drops the location and anything
 * else hidden in the file.
 */
class RequestPhotos
{
    public const DIR = 'ot-photos';

    /** The most photos one request holds. */
    public const MAX = 10;

    /** The long side of a stored photo, in pixels. */
    public const MAX_SIDE = 1600;

    /** A bigger picture is refused before it is opened: opening one takes about 4 bytes of memory per pixel. */
    protected const MAX_PIXELS = 20_000_000;

    /** The rules for the `photos` field of a form. */
    public static function rules(): array
    {
        return [
            'photos'   => 'nullable|array|max:' . self::MAX,
            'photos.*' => 'file|max:10240',
        ];
    }

    public static function messages(): array
    {
        return [
            'photos.max'        => 'You can send up to ' . self::MAX . ' photos.',
            'photos.*.max'      => 'Each photo can be up to 10 MB.',
            'photos.*.file'     => 'A photo did not arrive. Please add it again.',
            'photos.*.uploaded' => 'A photo did not arrive. It may be too big. Please add it again.',
        ];
    }

    /**
     * Store the photos, run $work with their names, and take the files away again when it fails:
     * no request without its photos, no photo without its request. $work returns [result, used];
     * photos it did not use are removed too.
     *
     * @param  UploadedFile[]  $files
     * @param  callable(string[]): array{0: mixed, 1: bool}  $work
     */
    public function with(array $files, callable $work): mixed
    {
        // All of them are opened before the first is written.
        $pictures = [];
        foreach (array_values($files) as $n => $file) {
            $pictures[Str::random(40)] = $this->jpeg($file, $n + 1);
        }

        $keep = false;
        try {
            foreach ($pictures as $name => $jpeg) {
                if (!Storage::disk('local')->put(self::path($name), $jpeg)) {
                    throw new AttendanceChangeRefused('The photos could not be saved. Nothing was sent. Please try again.', 500);
                }
            }
            [$result, $keep] = $work(array_map('strval', array_keys($pictures)));

            return $result;
        } finally {
            if (!$keep && $pictures) {
                Storage::disk('local')->delete(array_map([self::class, 'path'], array_keys($pictures)));
            }
        }
    }

    public static function path(string $name): string
    {
        return self::DIR . '/' . $name . '.jpg';
    }

    /** The photo as a new JPG: upright, at most MAX_SIDE on the long side, on white. */
    protected function jpeg(UploadedFile $file, int $number): string
    {
        $refuse = fn (string $why) => throw new AttendanceChangeRefused("Photo {$number} {$why} Nothing was sent.", 422);

        $path = $file->getRealPath();
        $info = $path ? @getimagesize($path) : false;
        $open = [
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG  => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
        ][$info[2] ?? 0] ?? null;
        if (!$open) {
            $refuse('is not a JPG, PNG or WebP picture.');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            $refuse('is too large. Take a screenshot of it and add that.');
        }
        $source = @$open($path);
        if (!$source) {
            $refuse('could not be opened. Use a JPG, PNG or WebP picture.');
        }

        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $image = imagecreatetruecolor($w, $h);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        unset($source);

        ob_start();
        imagejpeg($info[2] === IMAGETYPE_JPEG ? $this->upright($image, $path) : $image, null, 85);

        return ob_get_clean();
    }

    /**
     * A camera stores a photo as the sensor saw it and notes how to turn it. The note goes with
     * the rest of the hidden data, so the picture itself is turned. The page already does this
     * when it shrinks a photo; this is for a file that was sent another way.
     */
    protected function upright(\GdImage $image, string $path): \GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) (@exif_read_data($path)['Orientation'] ?? 1) : 1;
        // Degrees are counter-clockwise; 2, 4, 5 and 7 are mirrored as well.
        $turn = [3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90][$orientation] ?? 0;
        if ($turn) {
            $image = imagerotate($image, $turn, 0);
        }
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }
}
