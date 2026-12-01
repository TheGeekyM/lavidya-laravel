<?php

namespace Lavidya\Laravel;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Lavidya's results feed, with aggregate SQL only:
 * - one row per ref (last 400 days): its visits and its counted orders and revenue;
 * - one row per month for the whole shop, every counted order tagged or not ('all:YYYY-MM', last 13 months);
 * - for the same months, one row per "How did you hear about us?" answer, counting the counted orders with
 *   that answer, no ref and no source but direct ('all:heard:<source>:YYYY-MM'; months with none are left out);
 * - for the same months, one row per source a visitor came from: its visits (lavidya_visits' from:<source>)
 *   and the counted orders with that source and no ref ('all:from:<source>:YYYY-MM'; all-zero rows are left out);
 * - one all-time row ('all').
 * A from:<source> visit is never a ref row: Lavidya takes every ref not starting with 'all' for a post's tag.
 * Revenue is in the currency's minor unit (total × total_scale, rounded).
 */
class Feed
{
    public const DAYS = 400;

    public const MONTHS = 13;

    /** lavidya_visits' ref for the visits from a source: from:<source>. */
    public const FROM = 'from:';

    /** @return list<array{ref: string, visits: int, orders: int, revenue: int}> */
    public function rows(): array
    {
        $since = now()->subDays(self::DAYS);
        $order = $this->order();
        $refColumn = $order->qualifyColumn(config('lavidya.ref_column', 'lavidya_ref'));
        $created = $order->qualifyColumn(config('lavidya.created_column', 'created_at'));

        $refs = [];
        $byRef = $this->counted()
            ->whereNotNull($refColumn)
            ->where($created, '>=', $since)
            ->select([$refColumn.' as lavidya_ref_key'])
            ->selectRaw($this->totals())
            ->groupBy($refColumn)
            ->get();
        foreach ($byRef as $row) {
            $ref = Lavidya::tag($row->lavidya_ref_key) ?? (string) $row->lavidya_ref_key;
            $refs[$ref] = $this->sum($refs[$ref] ?? null, 0, $row);
        }

        $visits = DB::table('lavidya_visits')
            ->where('day', '>=', $since->toDateString())
            ->where('ref', 'not like', self::FROM.'%')
            ->groupBy('ref')
            ->select('ref')->selectRaw('SUM(visits) as visits')
            ->get();
        foreach ($visits as $row) {
            $refs[$row->ref] = $this->sum($refs[$row->ref] ?? null, (int) $row->visits, null);
        }
        ksort($refs);

        $rows = [];
        foreach ($refs as $ref => $x) {
            $rows[] = ['ref' => (string) $ref, ...$x];
        }

        // whole shop, month by month on the shop's clock (13 bounded queries: portable across drivers)
        $heardColumn = $order->qualifyColumn(config('lavidya.heard_column', 'lavidya_heard'));
        $sources = Lavidya::hasHeardColumn($order) ? Lavidya::heardSources() : []; // none until the 1.1 migration has run
        $sourceColumn = $order->qualifyColumn(config('lavidya.source_column', 'lavidya_source'));
        $hasSource = Lavidya::hasSourceColumn($order); // orders have no source until the 1.2 migration has run
        $arrivals = Lavidya::sources();
        $heard = $from = [];
        $start = now()->startOfMonth()->subMonthsNoOverflow(self::MONTHS - 1);
        for ($i = 0; $i < self::MONTHS; $i++) {
            $end = $start->copy()->addMonthNoOverflow();
            $month = $start->format('Y-m');
            $row = $this->counted()->where($created, '>=', $start)->where($created, '<', $end)->selectRaw($this->totals())->first();
            $rows[] = ['ref' => 'all:'.$month, ...$this->sum(null, 0, $row)];

            // the month's untagged orders by their "How did you hear about us?" answer: a tagged order is its post's already
            if ($sources) {
                $byAnswer = $this->counted()->where($created, '>=', $start)->where($created, '<', $end)
                    ->whereNull($refColumn)->whereIn($heardColumn, $sources)
                    // nor one with a source: it is that source's (all:from:…) already; direct says nothing of how they heard
                    ->when($hasSource, fn ($q) => $q->where(fn ($q) => $q->whereNull($sourceColumn)->orWhere($sourceColumn, 'direct')))
                    ->select([$heardColumn.' as lavidya_heard_key'])->selectRaw($this->totals())
                    ->groupBy($heardColumn)
                    ->get()->keyBy('lavidya_heard_key');
                foreach ($sources as $source) {
                    if (($answer = $byAnswer[$source] ?? null) && (int) $answer->lavidya_orders > 0) {
                        $heard[] = ['ref' => "all:heard:{$source}:{$month}", ...$this->sum(null, 0, $answer)];
                    }
                }
            }

            // where visitors came from: the month's from:<source> visits, and its orders with that source and no ref
            $visitsFrom = DB::table('lavidya_visits')
                ->where('ref', 'like', self::FROM.'%')
                ->where('day', '>=', $start->toDateString())->where('day', '<', $end->toDateString())
                ->groupBy('ref')->select('ref')->selectRaw('SUM(visits) as visits')
                ->get()->keyBy('ref');
            $ordersFrom = $hasSource
                ? $this->counted()->where($created, '>=', $start)->where($created, '<', $end)
                    ->whereNull($refColumn)->whereIn($sourceColumn, $arrivals)
                    ->select([$sourceColumn.' as lavidya_source_key'])->selectRaw($this->totals())
                    ->groupBy($sourceColumn)
                    ->get()->keyBy('lavidya_source_key')
                : collect();
            foreach ($arrivals as $source) {
                $x = $this->sum(null, (int) ($visitsFrom[self::FROM.$source]->visits ?? 0), $ordersFrom[$source] ?? null);
                if ($x['visits'] > 0 || $x['orders'] > 0 || $x['revenue'] !== 0) {
                    $from[] = ['ref' => "all:from:{$source}:{$month}", ...$x];
                }
            }
            $start = $end;
        }
        array_push($rows, ...$heard, ...$from);

        $rows[] = ['ref' => 'all', ...$this->sum(null, 0, $this->counted()->selectRaw($this->totals())->first())];

        return $rows;
    }

    /** The orders that count as sales, as a base query builder (global scopes such as soft deletes applied). */
    public function counted(): \Illuminate\Database\Query\Builder
    {
        $order = $this->order();
        $query = $order->newQuery();

        $status = config('lavidya.status_column');
        if ($status) {
            $wrapped = $query->getQuery()->getGrammar()->wrap($order->qualifyColumn($status));
            $counted = $this->lower(config('lavidya.counted_statuses', []));
            $notCounted = $this->lower(config('lavidya.not_counted_statuses', []));
            if ($counted) {
                $query->whereRaw("LOWER({$wrapped}) IN (".implode(',', array_fill(0, count($counted), '?')).')', $counted);
            } elseif ($notCounted) {
                $query->where(fn (Builder $q) => $q->whereNull($order->qualifyColumn($status))
                    ->orWhereRaw("LOWER({$wrapped}) NOT IN (".implode(',', array_fill(0, count($notCounted), '?')).')', $notCounted));
            }
        }

        if ($scope = $this->scope()) {
            $scope($query);
        }

        return $query->toBase();
    }

    private function order(): Model
    {
        $class = config('lavidya.order_model');
        if (! is_string($class) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new RuntimeException("Lavidya: the order model [{$class}] isn't an Eloquent model. Set order_model in config/lavidya.php (or LAVIDYA_ORDER_MODEL).");
        }

        return new $class;
    }

    private function totals(): string
    {
        $order = $this->order();
        $total = $order->getConnection()->getQueryGrammar()->wrap($order->qualifyColumn(config('lavidya.total_column', 'total')));

        return "COUNT(*) as lavidya_orders, COALESCE(SUM({$total}), 0) as lavidya_revenue";
    }

    /** @return array{visits: int, orders: int, revenue: int} */
    private function sum(?array $into, int $visits, ?object $row): array
    {
        $into ??= ['visits' => 0, 'orders' => 0, 'revenue' => 0];
        $into['visits'] += $visits;
        if ($row) {
            $into['orders'] += (int) $row->lavidya_orders;
            $into['revenue'] += (int) round((float) $row->lavidya_revenue * (float) config('lavidya.total_scale', 100));
        }

        return $into;
    }

    private function scope(): ?callable
    {
        if ($scope = Lavidya::orderScope()) {
            return $scope;
        }
        $scope = config('lavidya.scope');
        if (is_string($scope) && class_exists($scope)) {
            return app($scope);
        }
        if (is_string($scope) && str_contains($scope, '@')) {
            [$class, $method] = explode('@', $scope, 2);

            return [app($class), $method];
        }

        return is_callable($scope) ? $scope : null;
    }

    /** @return list<string> */
    private function lower(mixed $values): array
    {
        return array_values(array_map(fn ($v) => strtolower((string) ($v instanceof \BackedEnum ? $v->value : $v)), (array) $values));
    }
}
