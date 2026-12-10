<?php

namespace VanOns\LaravelAttachmentLibrary\Observers;

use VanOns\LaravelAttachmentLibrary\Facades\Glide;
use VanOns\LaravelAttachmentLibrary\Models\Attachment;

class AttachmentObserver
{
    public function creating(Attachment $attachment): void
    {
        $attachment->created_by = auth()->user()?->getAuthIdentifier();
        $attachment->updated_by = auth()->user()?->getAuthIdentifier();
    }

    public function updating(Attachment $attachment): void
    {
        $attachment->updated_by = auth()->user()?->getAuthIdentifier();
    }

    /**
     * The cached images no longer match the attachment.
     */
    public function updated(Attachment $attachment): void
    {
        if ($attachment->wasChanged(['path', 'name', 'extension', 'focal_point'])) {
            Glide::deleteCache(implode('/', array_filter([
                $attachment->getOriginal('path'),
                $attachment->getOriginal('name') . '.' . $attachment->getOriginal('extension'),
            ])));
        }
    }

    public function deleted(Attachment $attachment): void
    {
        Glide::deleteCache($attachment->full_path);
    }
}
