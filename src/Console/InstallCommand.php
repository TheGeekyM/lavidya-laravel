<?php

namespace Lavidya\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Lavidya\Laravel\LavidyaServiceProvider;

class InstallCommand extends Command
{
    protected $signature = 'lavidya:install';

    protected $description = 'Publish Lavidya\'s config and migrations, make the feed key and print what to paste in Lavidya';

    public function handle(): int
    {
        $this->callSilently('vendor:publish', ['--tag' => 'lavidya-config']);
        $this->components->task('config/lavidya.php', fn () => file_exists(config_path('lavidya.php')));

        // copied only once, whatever vendor:publish's date renaming would do on a second run
        foreach (LavidyaServiceProvider::MIGRATIONS as $i => $name) {
            $existing = glob(database_path("migrations/*_{$name}.php")) ?: [];
            if ($existing) {
                $this->components->twoColumnDetail("Migration {$name}", 'already there');

                continue;
            }
            $to = database_path('migrations/'.date('Y_m_d_His', time() + $i)."_{$name}.php");
            copy(__DIR__."/../../database/migrations/{$name}.php.stub", $to);
            $this->components->twoColumnDetail('Migration '.basename($to), '<fg=green>published</>');
        }

        $key = $this->ensureKey();

        $model = config('lavidya.order_model');
        if (! is_string($model) || ! class_exists($model) || ! is_subclass_of($model, Model::class)) {
            $this->components->warn("The order model [{$model}] wasn't found: set order_model (and the columns) in config/lavidya.php before migrating.");
        }

        $url = rtrim((string) config('app.url'), '/').'/'.trim((string) config('lavidya.feed_path', 'lavidya/results'), '/');
        $this->newLine();
        $this->line('  Paste these in Lavidya (Settings > Store > Laravel website):');
        $this->newLine();
        $this->line("  Feed URL  <options=bold>{$url}</>");
        $this->line("  Key       <options=bold>{$key}</>");
        $this->newLine();
        $this->line('  Next:');
        $this->line('   1. Add <options=bold>use \Lavidya\Laravel\TracksLavidyaRef;</> to your Order model (or fill '.config('lavidya.ref_column', 'lavidya_ref').' with Lavidya::ref() and '.config('lavidya.source_column', 'lavidya_source').' with Lavidya::source() yourself).');
        $this->line('   2. Check the order columns and statuses in config/lavidya.php.');
        $this->line('   3. Optional: add <options=bold><x-lavidya::heard /></> to the checkout form ("How did you hear about us?").');
        $this->line('   4. Run <options=bold>php artisan migrate</>, then <options=bold>php artisan lavidya:check</>.');
        if (str_starts_with($url, 'http://localhost') || str_contains($url, '127.0.0.1')) {
            $this->components->warn('APP_URL is local: Lavidya needs the public address of the site (set APP_URL, or paste the public URL + /'.trim((string) config('lavidya.feed_path'), '/').').');
        }
        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('The config is cached: run php artisan config:cache (or config:clear) so the new key is used.');
        }

        return self::SUCCESS;
    }

    /** LAVIDYA_KEY as the app sees it (.env or a real environment variable), made and written to .env when missing. */
    private function ensureKey(): string
    {
        if (filled($key = config('lavidya.key'))) {
            $this->components->twoColumnDetail('LAVIDYA_KEY', 'already set');

            return (string) $key;
        }
        $path = $this->laravel->environmentFilePath();
        $env = is_file($path) ? (string) file_get_contents($path) : '';
        if (preg_match('/^LAVIDYA_KEY=["\']?([^"\'\s]+)/m', $env, $m)) {
            $this->components->twoColumnDetail('LAVIDYA_KEY in .env', 'already set');

            return $m[1];
        }
        $key = bin2hex(random_bytes(24));
        $env = preg_match('/^LAVIDYA_KEY=.*$/m', $env)
            ? preg_replace('/^LAVIDYA_KEY=.*$/m', "LAVIDYA_KEY={$key}", $env)
            : rtrim($env, "\n").($env === '' ? '' : "\n\n")."LAVIDYA_KEY={$key}\n";
        file_put_contents($path, $env);
        config(['lavidya.key' => $key]);
        $this->components->twoColumnDetail('LAVIDYA_KEY in .env', '<fg=green>created</>');

        return $key;
    }
}
