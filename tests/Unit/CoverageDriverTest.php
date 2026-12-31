<?php

declare(strict_types=1);

use Docuccino\Laravel\Engine\CoverageDriver;
use Docuccino\Laravel\Tests\Support\ConsoleApplication;
use Docuccino\Laravel\Watch\ArtisanBuildRunner;
use Symfony\Component\Process\Process;

/*
 * A Docuccino command started with a coverage driver on starts again without it. The questions asked before
 * that — is this command ours, and what was PHP itself told — are held as tables, and the restart on a real
 * command. Where a driver isn't installed a stand-in declares the functions it is known by, and like the real
 * one is settled by what PHP was started with.
 */

it('restarts a Docuccino command started from a console, and nothing else', function (array $argv, bool $ours): void {
    expect(CoverageDriver::isOurs($argv))->toBe($ours);
})->with([
    'an export' => [['artisan', 'docuccino:export'], true],
    'by path, after an option' => [['/srv/app/artisan', '--ansi', 'docuccino:watch', 'default'], true],
    'after an environment' => [['artisan', '--env', 'local', '-v', 'docuccino:export'], true],
    'after an environment in one word' => [['artisan', '--env=local', 'docuccino:export'], true],
    'a package under development' => [['vendor/bin/testbench', 'docuccino:export'], true],
    'another command' => [['artisan', 'migrate'], false],
    'another command, after an environment' => [['artisan', '--env', 'local', 'migrate'], false],
    'another command, about ours' => [['artisan', 'help', 'docuccino:export'], false],
    'the test command' => [['artisan', 'test', '--coverage'], false],
    'a test runner' => [['vendor/bin/phpunit', 'docuccino:export'], false],
    'a test runner, filtered to ours' => [['vendor/bin/pest', '--filter', 'docuccino:export'], false],
    'no command' => [['artisan'], false],
    'only options' => [['artisan', '--version'], false],
    'no command line' => [[], false],
]);

it('reads what PHP was told off a process listing, and guesses at nothing', function (string $line, ?array $options): void {
    expect(CoverageDriver::optionsIn($line, ['artisan', 'docuccino:export', 'a b']))->toBe($options);
})->with([
    'nothing' => ['php artisan docuccino:export a b', []],
    'a memory limit' => ['php -d memory_limit=2G artisan docuccino:export a b', ['-d', 'memory_limit=2G']],
    'a memory limit joined to its flag' => ['/usr/bin/php8.4 -dmemory_limit=-1 artisan docuccino:export a b', ['-dmemory_limit=-1']],
    'a binary under a path with a space' => ['/Users/me/Library/Application Support/bin/php84 -d memory_limit=2G artisan docuccino:export a b', ['-d', 'memory_limit=2G']],
    'a Composer script' => [
        '/opt/bin/php -d allow_url_fopen=1 -d disable_functions= -d memory_limit=1536M artisan docuccino:export a b',
        ['-d', 'allow_url_fopen=1', '-d', 'disable_functions=', '-d', 'memory_limit=1536M'],
    ],
    'a Composer script where functions are disabled' => ['php -d allow_url_fopen=1 -d disable_functions=exec, mail artisan docuccino:export a b', null],
    // One option holding a space, or two options: the line is the same.
    'a value that could be an option' => ['php -d error_log=x -n artisan docuccino:export a b', null],
    'a value that could be a setting' => ['php -d error_log=x -d memory_limit=2G artisan docuccino:export a b', null],
    'a value naming another php' => ['php -d error_log=a /x/php artisan docuccino:export a b', null],
    'no configuration' => ['php -n artisan docuccino:export a b', null],
    'another binary' => ['frankenphp php-cli artisan docuccino:export a b', null],
    'another command line' => ['php artisan docuccino:export', null],
    'nothing listed' => ['', null],
]);

it('reads what PHP was told off a command line kept in words', function (array $words, ?array $options): void {
    expect(CoverageDriver::optionsAmong($words, ['artisan', 'docuccino:export', 'a b']))->toBe($options);
})->with([
    'nothing' => [['php', 'artisan', 'docuccino:export', 'a b'], []],
    'a value that could be an option' => [['php', '-d', 'error_log=x -n', 'artisan', 'docuccino:export', 'a b'], ['-d', 'error_log=x -n']],
    'another program running PHP' => [['frankenphp', 'php-cli', 'artisan', 'docuccino:export', 'a b'], null],
    'a title in place of the command line' => [['php: building'], null],
    'no PHP before the script' => [['artisan', 'docuccino:export', 'a b'], null],
]);

/**
 * What an application's command said about the process it ended up in: `routes/api.php` prints it.
 *
 * @return array<string, mixed>
 */
function reportedProcess(Process $process): array
{
    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput())
        ->and(preg_match('/^process: (.*)$/m', $process->getOutput().$process->getErrorOutput(), $found))->toBe(1)
        ->and($process->getOutput().$process->getErrorOutput())->not->toContain('Warning');

    return json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);
}

/** An application whose processes have pcov on, or Xdebug in `$xdebug` mode, and say what became of it. */
function applicationWithDriver(?string $xdebug = null): ConsoleApplication
{
    $application = ConsoleApplication::make();
    $path = $application->path;

    // Read off the command line: a php.ini may have either driver off already.
    $restarted = <<<'PHP'
        function restarted(): bool {
            return str_contains((string) shell_exec('ps -ww -o args= -p '.getmypid()), ' -d pcov.enabled=0 -d xdebug.mode=off ');
        }

        PHP;
    $standIn = $xdebug === null
        ? "if (! extension_loaded('pcov') && ! restarted()) { eval('namespace pcov; function start() {}'); }"
        : sprintf(<<<'PHP'
            function xdebug_info(string $category): array {
                $mode = getenv('XDEBUG_MODE') ?: (restarted() ? '' : %s);

                return $mode === '' ? [] : ($mode === 'broken' ? throw new Error('No answer.') : explode(',', $mode));
            }
            PHP, var_export($xdebug, true));
    file_put_contents($path.'/artisan', str_replace('<?php', "<?php\n".$restarted.$standIn, (string) file_get_contents($path.'/artisan')));

    file_put_contents($path.'/routes/api.php', <<<'PHP'

        fwrite(STDERR, 'process: '.json_encode([
            'restarted' => restarted(),
            'memory' => ini_get('memory_limit'),
            'arguments' => array_slice($_SERVER['argv'], 1),
            'local' => env('FROM_ENV_LOCAL'),
        ])."\n");
        PHP, FILE_APPEND);

    return $application;
}

const PCOV_NOTICE = 'pcov is on, which can double the time a build takes. Run this as `php -d pcov.enabled=0 artisan …`';
const XDEBUG_NOTICE = 'Xdebug is on, which can double the time a build takes. Run this as `XDEBUG_MODE=off php artisan …`';

describe('a command started with a driver on', function (): void {
    afterEach(function (): void {
        // Runs after a skipped test as well.
        if (isset($this->application)) {
            $this->application->remove();
        }
    });

    it('starts again without it, as it was started', function (): void {
        $this->application = applicationWithDriver();
        // A process started with what `.env` holds in its environment would load `.env.local` instead of it.
        file_put_contents($this->application->path.'/.env', "APP_ENV=local\n", FILE_APPEND);
        file_put_contents($this->application->path.'/.env.local', "DOCUCCINO_ENGINE=null\nFROM_ENV_LOCAL=1\n");

        $process = $this->application->artisan(['docuccino:export', 'default'], php: ['-d', 'memory_limit=1234M']);

        expect(reportedProcess($process))->toBe([
            'restarted' => true,
            'memory' => '1234M',
            'arguments' => ['docuccino:export', 'default'],
            'local' => null,
        ])->and($process->getErrorOutput())->not->toContain('pcov is on');

        // An unknown document, so the exit code and the message are the new process's.
        $process = $this->application->artisan(['docuccino:export', 'a b']);

        expect($process->getExitCode())->toBe(1)
            ->and($process->getOutput().$process->getErrorOutput())->toContain('a b');
    });

    it('starts a watch session\'s rebuild again too', function (): void {
        $this->application = applicationWithDriver();
        $process = new Process(
            (new ArtisanBuildRunner($this->application->path.'/artisan'))->command(null, null),
            $this->application->path,
        );
        $process->run();

        expect(reportedProcess($process)['restarted'])->toBeTrue();
    });

    it('keeps it, runs all the same and says so once', function (array $arguments, array $php): void {
        $this->application = applicationWithDriver();
        $process = $this->application->artisan($arguments, php: $php);

        expect(reportedProcess($process)['restarted'])->toBeFalse()
            ->and(substr_count($process->getErrorOutput(), PCOV_NOTICE))->toBe(1)
            ->and($process->getOutput())->not->toContain('pcov is on');
    })->with([
        'without pcntl' => [['docuccino:export'], ['-d', 'disable_functions=pcntl_exec']],
        'where the driver is named' => [['docuccino:export'], ['-d', 'pcov.enabled=1']],
        // Artisan takes a command's name shortened, which nothing knows before the application boots.
        'under a shortened name' => [['docu:export'], []],
    ]);

    // With PHP options in the way only a command line kept in words is read back, so elsewhere it runs as it was.
    it('needs no function a host is likely to disable', function (): void {
        $this->application = applicationWithDriver();
        $process = $this->application->artisan(['docuccino:export'], php: ['-d', 'disable_functions=putenv']);

        expect(reportedProcess($process)['restarted'])->toBe(is_readable('/proc/self/cmdline'));
    });

    it('never fails the command, whatever goes wrong', function (): void {
        $this->application = applicationWithDriver('broken');

        expect(reportedProcess($this->application->artisan(['docuccino:export'], ['XDEBUG_MODE' => false]))['restarted'])->toBeFalse();
    })->skip(extension_loaded('xdebug'), 'The stand-in cannot declare what Xdebug has.');

    it('leaves every other command alone', function (): void {
        $this->application = applicationWithDriver();
        $process = $this->application->artisan(['env']);

        expect(reportedProcess($process)['restarted'])->toBeFalse()
            ->and($process->getErrorOutput())->not->toContain('pcov is on');
    });

    it('leaves Xdebug behind only as a php.ini left it', function (string $mode, array $env, bool $restarted): void {
        $this->application = applicationWithDriver($mode);
        $process = $this->application->artisan(['docuccino:export'], $env + ['XDEBUG_MODE' => false]);

        expect(reportedProcess($process)['restarted'])->toBe($restarted)
            ->and(substr_count($process->getErrorOutput(), XDEBUG_NOTICE))->toBe($restarted ? 0 : 1);
    })->with([
        'develop' => ['develop', [], true],
        'develop and coverage' => ['develop,coverage', [], true],
        'debug' => ['debug', [], false],
        'develop and debug' => ['develop,debug', [], false],
        'profile' => ['profile', [], false],
        'set in the environment' => ['develop', ['XDEBUG_MODE' => 'coverage'], false],
    ])->skip(extension_loaded('xdebug'), 'The stand-in cannot declare what Xdebug has.');
})->skip(
    ! function_exists('pcntl_exec') || (extension_loaded('pcov') && ini_get('pcov.enabled') !== '1'),
    'Needs pcntl, and pcov on where it is installed.',
);
