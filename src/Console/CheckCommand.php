<?php

namespace Lavidya\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Lavidya\Laravel\Lavidya;

class CheckCommand extends Command
{
    protected $signature = 'lavidya:check {--json : Print the rows as the feed answers them}';

    protected $description = 'Show the Lavidya results feed rows and what may be missing';

    public function handle(): int
    {
        $ok = true;
        $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('lavidya.feed_path', 'lavidya/results'), '/');
        $this->components->twoColumnDetail('Feed URL', $url);
        $this->components->twoColumnDetail('Key (LAVIDYA_KEY)', config('lavidya.key') ? 'set' : '<fg=red>not set: the feed answers 404</>');
        $ok = (bool) config('lavidya.key') && $ok;

        $hasVisits = Schema::hasTable('lavidya_visits');
        $this->components->twoColumnDetail('Table lavidya_visits', $hasVisits ? 'ok' : '<fg=red>missing: run php artisan migrate</>');

        $model = config('lavidya.order_model');
        if (! is_string($model) || ! class_exists($model)) {
            $this->components->error("The order model [{$model}] wasn't found: set order_model in config/lavidya.php.");

            return self::FAILURE;
        }
        $order = new $model;
        $hasRef = Lavidya::hasRefColumn($order);
        $this->components->twoColumnDetail("Column {$order->getTable()}.".config('lavidya.ref_column'), $hasRef ? 'ok' : '<fg=red>missing: run php artisan migrate</>');
        $this->components->twoColumnDetail("Column {$order->getTable()}.".config('lavidya.heard_column', 'lavidya_heard'), Lavidya::hasHeardColumn($order) ? 'ok' : '<fg=yellow>missing: run php artisan lavidya:install, then migrate (no heard rows until then)</>');
        $this->components->twoColumnDetail("Column {$order->getTable()}.".config('lavidya.source_column', 'lavidya_source'), Lavidya::hasSourceColumn($order) ? 'ok' : '<fg=yellow>missing: run php artisan lavidya:install, then migrate (orders keep no source until then)</>');
        $this->components->twoColumnDetail('Order model uses TracksLavidyaRef', in_array(\Lavidya\Laravel\TracksLavidyaRef::class, class_uses_recursive($model), true) ? 'yes' : 'no (fine if you fill the column yourself)');
        if (! $hasVisits || ! $hasRef) {
            return self::FAILURE;
        }

        $rows = Lavidya::feed();
        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['ref', 'visits', 'orders', 'revenue (minor units)'], $rows);
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
