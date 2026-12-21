<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\FeedbackAttachment;
use App\Services\Media\MediaUrls;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class AttachmentController extends Controller
{
    /**
     * Redirect to a short-lived signed URL (Cloudinary, S3) or stream from the local private disk.
     * Each attachment remembers its own disk, so files kept from an earlier setup still open.
     */
    public function feedback(FeedbackAttachment $attachment, MediaUrls $urls): Response
    {
        Gate::authorize('feedback.view');

        if (in_array($attachment->disk, ['cloudinary', 's3'], true)) {
            return redirect()->away($urls->signedPrivateUrl($attachment->path, $attachment->disk));
        }

        return Storage::disk($attachment->disk)->response($attachment->path, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
        ], $attachment->mime === 'application/pdf' ? 'inline' : 'inline');
    }
}
