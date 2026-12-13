<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Album;
use App\Models\Media;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Number;

class AlbumController extends Controller
{
    /**
     * An album's items in order, each with its file's full URL: what the
     * gallery's viewer fetches when an album tile is opened, and what a
     * hover-zoom browser extension needs to show the album from its tile.
     */
    public function show(Album $album): JsonResponse
    {
        return response()->json([
            'id' => $album->id,
            'title' => $album->title,
            'items' => $album->items->map(fn (Media $item) => [
                'url' => url($item->url),
                'name' => $item->name,
                'type' => $item->mime_type,
                'thumbnail' => $item->thumbnail_url ? url($item->thumbnail_url) : null,
                'size' => Number::fileSize((int) $item->size),
            ])->values(),
        ]);
    }

    /**
     * Delete an album with all of its items. Each item goes through its own
     * model (Album's deleting hook), which removes its file and thumbnail.
     */
    public function destroy(Album $album): JsonResponse
    {
        try {
            $album->delete();

            return response()->json(['success' => true]);
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }
}
