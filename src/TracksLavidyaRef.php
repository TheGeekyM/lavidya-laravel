<?php

namespace Lavidya\Laravel;

use Illuminate\Database\Eloquent\Model;

/**
 * Add to the shop's Order model:
 * - a new order gets the ref its shopper came with (the cookie the middleware keeps), unless the ref
 *   column was already filled;
 * - a new order gets the checkout's "How did you hear about us?" answer (the request's lavidya_heard,
 *   <x-lavidya::heard />), unless the heard column was already filled. Set by hand or by the request,
 *   an answer outside heard_sources is stored as null.
 */
trait TracksLavidyaRef
{
    public static function bootTracksLavidyaRef(): void
    {
        static::saving(function (Model $order) {
            $column = config('lavidya.heard_column', 'lavidya_heard');
            if ($order->isDirty($column) && $order->getAttribute($column) !== null) {
                $order->setAttribute($column, Lavidya::heard($order->getAttribute($column)));
            }
        });

        static::creating(function (Model $order) {
            $column = config('lavidya.ref_column', 'lavidya_ref');
            if (blank($order->getAttribute($column))) {
                $ref = Lavidya::ref();
                if ($ref !== null && Lavidya::hasRefColumn($order)) {
                    $order->setAttribute($column, $ref);
                }
            }

            $column = config('lavidya.heard_column', 'lavidya_heard');
            if (blank($order->getAttribute($column))) {
                $heard = Lavidya::heardFromRequest();
                if ($heard !== null && Lavidya::hasHeardColumn($order)) {
                    $order->setAttribute($column, $heard);
                }
            }
        });
    }
}
