<?php

namespace App\Services\Download;

use App\Services\GalleryDl\GalleryDlPost;

final class GalleryPlan
{
    public function __construct(
        public readonly GalleryPlanKind $kind,
        public readonly ?GalleryDlPost $post = null,
    ) {}
}
