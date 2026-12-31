<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Support;

use Illuminate\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * An application on disk with an `artisan` of its own, so a test can start a command the way a terminal
 * does: a new process, its real command line and environment, and nothing shared with the suite.
 */
final class ConsoleApplication
{
    private function __construct(public readonly string $path) {}

    public static function make(): self
    {
        $path = (string) realpath(sys_get_temp_dir()).'/docuccino-app-'.bin2hex(random_bytes(8));
        $files = new Filesystem;

        foreach (['bootstrap/cache', 'config', 'routes', 'storage/framework/views', 'storage/logs'] as $directory) {
            $files->makeDirectory($path.'/'.$directory, recursive: true);
        }

        $autoload = var_export(dirname(__DIR__, 4).'/vendor/autoload.php', true);

        $files->put($path.'/artisan', <<<PHP
            <?php

            use Docuccino\Laravel\DocuccinoServiceProvider;
            use Illuminate\Foundation\Application;
            use Symfony\Component\Console\Input\ArgvInput;

            require {$autoload};

            exit(Application::configure(basePath: __DIR__)
                ->withProviders([DocuccinoServiceProvider::class])
                ->withRouting(api: __DIR__.'/routes/api.php')
                ->withExceptions()
                ->create()
                ->handleCommand(new ArgvInput));
            PHP);

        $files->put($path.'/routes/api.php', <<<'PHP'
            <?php

            use Illuminate\Support\Facades\Route;
            use Workbench\App\Http\Controllers\FormController;

            Route::get('forms', [FormController::class, 'index']);
            PHP);

        // No analyser: it would look for one in the application's own vendor directory.
        $files->put($path.'/.env', "DOCUCCINO_ENGINE=null\n");

        return new self($path);
    }

    /**
     * Run `php artisan …` here and wait for it.
     *
     * @param  list<string>  $arguments
     * @param  array<string, string|false>  $env  false takes a variable away
     * @param  list<string>  $php  options for PHP itself, which come before the script
     */
    public function artisan(array $arguments, array $env = [], array $php = [], ?string $input = null): Process
    {
        $process = new Process([PHP_BINARY, ...$php, 'artisan', ...$arguments], $this->path, $env, $input, 120);
        $process->run();

        return $process;
    }

    /** @return array<string, int>  each stored fragment's name => the inode it was written as */
    public function fragments(): array
    {
        $found = [];
        foreach (glob($this->path.'/storage/docuccino/fragments/*.json') ?: [] as $file) {
            $found[basename($file)] = (int) fileinode($file);
        }

        return $found;
    }

    public function remove(): void
    {
        (new Filesystem)->deleteDirectory($this->path);
    }
}
