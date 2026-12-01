<?php

return [

    /*
    | The key Lavidya sends (Authorization: Bearer <key>) to read the results feed.
    | Unset: the feed answers 404, so it is never open. `php artisan lavidya:install` makes one.
    */
    'key' => env('LAVIDYA_KEY'),

    // The feed's address on this site: APP_URL/<feed_path>. Paste it in Lavidya (Settings → Store → Laravel website).
    'feed_path' => env('LAVIDYA_FEED_PATH', 'lavidya/results'),

    /*
    | Ref capture: Lavidya's links carry ?ref=mk-… (and sometimes utm_campaign=mk-…). A middleware on the
    | `web` group keeps the ref in a cookie for `cookie_days` (the last link clicked wins) and counts one
    | visit per ref, visitor and day. Set `capture` to false to add the `lavidya.ref` middleware yourself.
    */
    'capture' => (bool) env('LAVIDYA_CAPTURE', true),
    'cookie' => 'lavidya_ref',
    'cookie_days' => (int) env('LAVIDYA_COOKIE_DAYS', 7),

    /*
    | The shop's orders. The feed reads them with aggregate SQL (it never loads every order).
    */
    'order_model' => env('LAVIDYA_ORDER_MODEL', 'App\\Models\\Order'),

    // Where the order keeps the ref it came with (added by the package's migration).
    'ref_column' => 'lavidya_ref',

    // The order's total, in major units (12.50, not 1250). Set total_scale to 1 if it is stored in minor units.
    'total_column' => 'total',
    'total_scale' => 100,

    'created_column' => 'created_at',

    /*
    | "How did you hear about us?": the checkout's optional answer (<x-lavidya::heard />, field
    | lavidya_heard), kept on the order in `heard_column` (added by the package's migration). Only these
    | answers are kept (lower case letters, digits, _ and -); anything else is stored as null. The feed
    | reports, per month, the counted orders without a ref by answer (all:heard:<source>:YYYY-MM).
    */
    'heard_column' => 'lavidya_heard',
    'heard_sources' => ['facebook', 'instagram', 'tiktok', 'youtube', 'google', 'friend', 'other'],

    /*
    | Which orders count as sales. With a status column, either list the statuses that count
    | (counted_statuses), or leave that empty and list those that don't (not_counted_statuses).
    | Matched case-insensitively; an order with no status counts unless counted_statuses is set.
    | Set status_column to null to count every order.
    */
    'status_column' => 'status',
    'counted_statuses' => [],
    'not_counted_statuses' => ['cancelled', 'canceled', 'refunded', 'failed', 'returned', 'rejected'],

    /*
    | Optional: narrow the counted orders further, e.g. only paid ones. An invokable class name or a
    | 'Class@method' / [Class::class, 'method'] callable receiving the Eloquent query builder
    | (it stays config:cache safe). Or, in a service provider: Lavidya::scopeOrdersUsing(fn ($q) => …).
    */
    'scope' => null,

];
