<?php

namespace Lavidya\Laravel\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Lavidya\Laravel\Feed;

/** GET /<feed_path> with Authorization: Bearer <LAVIDYA_KEY>: what Lavidya reads every 6 hours. */
class FeedController
{
    public function __invoke(Request $request, Feed $feed): JsonResponse
    {
        $key = (string) config('lavidya.key');
        if ($key === '') {
            return response()->json(['message' => 'Not found.'], 404); // no key set: the feed is off, never open
        }
        if (! hash_equals($key, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Wrong key.'], 401);
        }

        return response()->json($feed->rows())->header('Cache-Control', 'no-store, private');
    }
}
