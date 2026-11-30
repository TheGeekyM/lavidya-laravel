<?php

namespace Lavidya\Laravel;

use Illuminate\Database\Eloquent\Model;

/**
 * Add to the shop's Order model: a new order gets the ref its shopper came with (the cookie the
 * middleware keeps), unless the ref column was already filled.
 */
trait TracksLavidyaRef
{
    public static function bootTracksLavidyaRef(): void
    {
        static::creating(function (Model $order) {
            $column = config('lavidya.ref_column', 'lavidya_ref');
            if (filled($order->getAttribute($column))) {
                return;
            }
            $ref = Lavidya::ref();
            if ($ref !== null && Lavidya::hasRefColumn($order)) {
                $order->setAttribute($column, $ref);
            }
        });
    }
}
