<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\AnswersAttendanceChanges;
use App\Models\AttendanceChangeRequest;
use App\Models\FeaturePermission;
use App\Services\AttendanceApprovalService;
use App\Services\AttendanceChangeRefused;
use App\Services\AttendanceChangeRequestService;
use App\Services\RequestPhotos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

/** The photos of an overtime request: shown to those who may see the request, added by the person who asked. */
class RequestPhotoController extends Controller
{
    use AnswersAttendanceChanges;

    /**
     * One photo. Who is asking is checked before anything is looked up, so the answer never tells
     * someone without access whether a request or a photo exists.
     */
    public function show(Request $request, string $changeRequest, string $photo)
    {
        $user = Auth::user();
        if (!AttendanceApprovalService::isCeoNow($user) && !FeaturePermission::canView((string) $user->role, 'nav_attendance_calendar')) {
            abort(403, 'You do not have access to this photo.');
        }

        $row = AttendanceChangeRequest::findOrFail((int) $changeRequest);
        $disk = Storage::disk('local');
        $path = RequestPhotos::path($photo);
        if (!in_array($photo, $row->photoNames(), true) || !$disk->exists($path)) {
            abort(404);
        }

        // no-cache: the browser may keep the picture, but asks here again before every use, so it
        // stops showing after a sign-out. A photo never changes, so its name is its version.
        $headers = [
            'Cache-Control'           => 'private, no-cache',
            'ETag'                    => '"' . $photo . '"',
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ];
        if (in_array('"' . $photo . '"', $request->getETags(), true)) {
            return response('', 304, $headers);
        }

        return $disk->response($path, 'overtime-proof.jpg', $headers + ['Content-Type' => 'image/jpeg']);
    }

    /** More photos on a waiting overtime request of one's own. */
    public function store(Request $request, AttendanceChangeRequest $changeRequest, AttendanceChangeRequestService $requests)
    {
        $request->validate(
            ['photos' => 'required|array|max:' . RequestPhotos::MAX] + RequestPhotos::rules(),
            ['photos.required' => 'Choose at least one photo.'] + RequestPhotos::messages()
        );
        $files = array_values($request->file('photos', []));

        try {
            $row = $requests->addPhotos($changeRequest, $files, Auth::user());
        } catch (AttendanceChangeRefused $e) {
            return $this->refusedResponse($e);
        }

        return response()->json([
            'success' => true,
            'message' => count($files) === 1 ? '1 photo added.' : count($files) . ' photos added.',
        ] + $this->dayRequests($row));
    }
}
