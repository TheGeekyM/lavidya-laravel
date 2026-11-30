<?php

namespace Lavidya\Laravel;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The shop's side of Lavidya: the ref a visitor came with, visit counting and the results feed. */
final class Lavidya
{
    /**
     * A Lavidya tag: mk-<postId> with an optional platform suffix (mk-abc123-ig), a group (mk-gr-<id>),
     * the link in bio (mk-bio, mk-bio-tt) and the ad refs (mk-tt-<hex>, mk-gs-<hex>). Whole value, lower case.
     */
    public const PATTERN = '/^mk-(?:(?:gr|gs|tt)-[a-z0-9]+|[a-z0-9]+(?:-(?:ig|tt|yt|sc|x|th|pi|li|wa|gb|st|bi))?)$/D';

    /** The request attribute holding the ref captured on this very request. */
    public const ATTRIBUTE = 'lavidya_ref';

    private static ?Closure $scope = null;

    /** @var array<string, bool> */
    private static array $hasColumn = [];

    /** The value as a Lavidya tag ('mk-…', lower case), or null when it isn't one. */
    public static function tag(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = strtolower(trim($value));

        return strlen($value) <= 64 && preg_match(self::PATTERN, $value) ? $value : null;
    }

    /**
     * The ref of the visitor behind the request: the one in its link right now, else the one kept in
     * the cookie (last link clicked, `cookie_days`). Null outside a request (jobs, console) or untagged.
     */
    public static function ref(?Request $request = null): ?string
    {
        if (! $request && app()->bound('request')) {
            $request = app('request');
        }
        if (! $request) {
            return null;
        }

        return self::tag($request->attributes->get(self::ATTRIBUTE))
            ?? self::tag($request->cookies->get(config('lavidya.cookie', 'lavidya_ref')));
    }

    /** One more visit for the ref today (one statement, so visits at the same moment all count). */
    public static function countVisit(string $ref): void
    {
        $db = DB::connection();
        $table = $db->getQueryGrammar()->wrapTable('lavidya_visits');
        $db->table('lavidya_visits')->upsert(
            [['ref' => $ref, 'day' => now()->toDateString(), 'visits' => 1]],
            ['ref', 'day'],
            ['visits' => DB::raw("{$table}.visits + 1")],
        );
    }

    /** Narrow the orders the feed counts (e.g. only paid ones): fn (Builder $query) => … */
    public static function scopeOrdersUsing(?Closure $scope): void
    {
        self::$scope = $scope;
    }

    /** @internal */
    public static function orderScope(): ?Closure
    {
        return self::$scope;
    }

    /** The feed's rows, as Lavidya reads them. @return list<array{ref: string, visits: int, orders: int, revenue: int}> */
    public static function feed(): array
    {
        return app(Feed::class)->rows();
    }

    /** Whether the order's table has the ref column (asked once per table and process). */
    public static function hasRefColumn(Model $order): bool
    {
        $column = config('lavidya.ref_column', 'lavidya_ref');
        $key = $order->getConnectionName().'|'.$order->getTable().'|'.$column;

        return self::$hasColumn[$key] ??= Schema::connection($order->getConnectionName())->hasColumn($order->getTable(), $column);
    }
}
