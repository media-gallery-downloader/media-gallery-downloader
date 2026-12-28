<?php

namespace App\Services\Download;

use App\Services\GalleryDl\GalleryDl;
use App\Services\GalleryDl\GalleryDlException;
use App\Services\GalleryDl\GalleryDlPost;
use App\Services\GalleryDl\GalleryDlRunOptions;
use App\Services\GalleryDl\GalleryDlUnsupportedUrlException;
use App\Services\GalleryDl\GalleryRefusedException;
use Illuminate\Support\Facades\Log;

/**
 * Decides how a URL is downloaded by asking gallery-dl what the post holds:
 *
 * - a URL gallery-dl doesn't support, a post with no media of its own, or a
 *   single video: today's yt-dlp path;
 * - a single image: an image item;
 * - two or more images or videos: an album;
 * - a collection (subreddit, user page, search): refused.
 *
 * A post's links to other posts (a Reddit post linking an Imgur album) are
 * listed one by one with their own site's settings, and their media counted
 * as the post's. A linked post gallery-dl can't read leaves the rest
 * standing; it fails the download only when it was all the post had. One
 * that asks to slow down (see Throttling) is the last one listed.
 *
 * A gallery-dl failure on a site it supports is the download's failure; it
 * does not fall back to yt-dlp.
 */
class GalleryPlanner
{
    public function __construct(
        private readonly GalleryDl $galleryDl,
        private readonly GallerySiteSettings $siteSettings,
    ) {}

    /**
     * @throws GalleryRefusedException for a collection
     * @throws GalleryDlException when gallery-dl fails
     * @throws InvalidYtDlpArgumentsException when the user's arguments are refused
     */
    public function plan(string $url, DownloadOptions $options, string $workingDirectory): GalleryPlan
    {
        try {
            $post = $this->list($url, $options, $workingDirectory);
        } catch (GalleryDlUnsupportedUrlException) {
            return new GalleryPlan(GalleryPlanKind::YtDlp);
        }

        if ($post->isCollection()) {
            throw new GalleryRefusedException($post->refusalMessage());
        }

        $post = $this->withLinkedPosts($post, $url, $options, $workingDirectory);
        $items = $post->items;

        if ($items === []) {
            if ($post->failedLinks !== []) {
                throw new GalleryDlException($post->failedLinks[0]);
            }

            if ($post->links !== []) {
                Log::info('gallery-dl found only links in the post; downloading it with yt-dlp', [
                    'url' => $url,
                    'links' => $post->links,
                ]);
            }

            return new GalleryPlan(GalleryPlanKind::YtDlp, $post);
        }

        if (count($items) === 1) {
            // Listing stopped at a throttled link, so the post may hold more:
            // fail, to be listed again once the site's pause is over.
            if ($post->failedLinks !== [] && Throttling::detected($post->failedLinks[0])) {
                throw new GalleryDlException($post->failedLinks[0]);
            }

            // A single image or video isn't retried for what it lacks.
            if ($post->failedLinks !== []) {
                Log::warning('A post the download links to could not be read', ['url' => $url, 'failed' => $post->failedLinks]);
            }

            return $items[0]->isVideo()
                ? new GalleryPlan(GalleryPlanKind::YtDlp, $post)
                : new GalleryPlan(GalleryPlanKind::SingleImage, $post);
        }

        return new GalleryPlan(GalleryPlanKind::Album, $post);
    }

    /**
     * @throws GalleryDlUnsupportedUrlException
     * @throws GalleryDlException
     */
    private function list(string $url, DownloadOptions $options, string $workingDirectory): GalleryDlPost
    {
        return $this->siteSettings->apply(
            $url,
            $options,
            $workingDirectory,
            fn (GalleryDlRunOptions $runOptions) => $this->galleryDl->listPost($url, $runOptions, $workingDirectory),
        );
    }

    /**
     * $post with the media of the posts it links to, up to GalleryDl's
     * LINK_LIMIT of them, each listed with its own site's settings. A link
     * gallery-dl doesn't support, or one to a collection, is left out (and
     * logged); one it can't read is named in the post's failedLinks. Once one
     * is throttled, no more are listed, and it is named first.
     */
    private function withLinkedPosts(GalleryDlPost $post, string $url, DownloadOptions $options, string $workingDirectory): GalleryDlPost
    {
        $links = array_values(array_unique(array_filter(
            $post->links,
            // Not the post itself, nor an unsupported-URL message.
            fn (string $link) => preg_match('#^https?://#i', $link) === 1 && $link !== $url && $link !== $post->url,
        )));

        if ($links === []) {
            return $post;
        }

        if (count($links) > GalleryDl::LINK_LIMIT) {
            Log::info('The post links more than '.GalleryDl::LINK_LIMIT.' posts; only the first '.GalleryDl::LINK_LIMIT.' are followed', ['url' => $url]);
            $links = array_slice($links, 0, GalleryDl::LINK_LIMIT);
        }

        $linked = [];
        $failed = [];
        $leftOut = [];

        foreach ($links as $link) {
            try {
                $child = $this->list($link, $options, $workingDirectory);
            } catch (GalleryDlUnsupportedUrlException) {
                $leftOut[$link] = 'gallery-dl does not support it';

                continue;
            } catch (GalleryDlException $e) {
                $reason = "Linked post {$link} could not be read: ".$e->getMessage();

                if (Throttling::detected($e->getMessage())) {
                    // First: it is the download's error when the post has
                    // nothing else.
                    array_unshift($failed, $reason);

                    break;
                }

                $failed[] = $reason;

                continue;
            }

            if ($child->isCollection()) {
                $leftOut[$link] = $child->refusalMessage();

                continue;
            }

            foreach ($child->links as $nested) {
                $leftOut[$nested] = "a link inside the linked post {$link}";
            }

            $linked[] = $child;
        }

        if ($leftOut !== []) {
            Log::info('Some of the post\'s links were left out', ['url' => $url, 'links' => $leftOut]);
        }

        return $post->withLinkedPosts($linked, $failed);
    }
}
