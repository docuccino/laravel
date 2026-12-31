<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Engine;

use Throwable;

/**
 * Starts a Docuccino command again without a coverage driver: pcov, or Xdebug as a php.ini left it, which can
 * double a build and settle whether they are on as PHP starts, so nothing here can switch one off for itself.
 *
 * It replaces the process rather than starting another ({@see pcntl_exec()}): the pid, the terminal, the
 * signals and the exit code stay the ones the caller has. And it runs as Composer's autoloader loads, before
 * the application puts its `.env` into an environment the new process would inherit.
 *
 * @internal
 */
final class CoverageDriver
{
    /** Named on the command line these keep a second restart from ever happening, as any driver named there does. */
    private const array OFF = ['-d', 'pcov.enabled=0', '-d', 'xdebug.mode=off'];

    /** The driver this process kept, or null where it has none. */
    private static ?string $kept = null;

    /** Called first in a process that has a driver (`src/shutdown.php`), and never the reason a command fails. */
    public static function leave(): void
    {
        try {
            /** @var list<string> $argv */
            $argv = $_SERVER['argv'] ?? [];
            $modes = function_exists('xdebug_info') ? array_filter((array) xdebug_info('mode'), is_string(...)) : [];
            $pcov = function_exists('pcov\start') && ! in_array(ini_get('pcov.enabled'), ['', '0'], true);
            self::$kept = $modes !== [] ? 'Xdebug' : ($pcov ? 'pcov' : null);

            // Xdebug debugging, profiling, or set in the environment is somebody using it.
            $used = array_diff($modes, ['develop', 'coverage']) !== [] || ($modes !== [] && getenv('XDEBUG_MODE') !== false);

            if (self::$kept === null || $used || ! self::isOurs($argv) || ! function_exists('pcntl_exec')) {
                return;
            }

            $options = self::options($argv);
            if ($options !== null && preg_match('/pcov|xdebug/i', implode(' ', $options)) === 0) {
                @pcntl_exec(PHP_BINARY, [...self::OFF, ...$options, ...$argv]);
            }
        } catch (Throwable) {
            // A function the host disabled, say: the command runs as it was started.
        }
    }

    /** What to tell whoever started this command, where it runs with a driver on. */
    public static function notice(): ?string
    {
        return self::$kept === null ? null : sprintf(
            '%s is on, which can double the time a build takes. Run this as `%s`, or switch %1$s off in php.ini.',
            self::$kept,
            self::$kept === 'pcov' ? 'php -d pcov.enabled=0 artisan …' : 'XDEBUG_MODE=off php artisan …',
        );
    }

    /**
     * Whether `$argv` starts one of our commands from an application's console. A test runner's command line
     * never does, so a build inside one keeps the driver that measures it.
     *
     * @param  list<string>  $argv
     */
    public static function isOurs(array $argv): bool
    {
        // `--env` is the one option artisan has of its own that may take its value as the next word.
        return in_array(basename($argv[0] ?? ''), ['artisan', 'testbench'], true)
            && preg_match('/^(?:--env\0[^\0]*\0|-[^\0]*\0)*docuccino:/', implode("\0", array_slice($argv, 1))) === 1;
    }

    /**
     * The options PHP itself was given, off its command line in words, as Linux keeps it. One that starts with
     * no option belongs to another program running PHP.
     *
     * @param  list<string>  $words
     * @param  list<string>  $argv
     * @return list<string>|null
     */
    public static function optionsAmong(array $words, array $argv): ?array
    {
        $options = array_slice($words, 1, -count($argv));

        return count($words) > count($argv) && array_slice($words, -count($argv)) === $argv && str_starts_with($options[0] ?? '-', '-')
            ? $options
            : null;
    }

    /**
     * The same, off the line `ps` prints, whose words are joined by spaces: only a memory limit, and what
     * Composer adds for a script, are certain to have none inside them. Beside any other option the answer is null.
     *
     * @param  list<string>  $argv
     * @return list<string>|null
     */
    public static function optionsIn(string $line, array $argv): ?array
    {
        $script = preg_quote(' '.implode(' ', $argv), '~');
        $plain = 'memory_limit=-?\d+[KMG]?|allow_url_fopen=[01]?|disable_functions=';
        $php = '~^(?:(?:(?! -).)*?/)??php[\w.-]*((?: -d ?(?:'.$plain.'))*)'.$script.'$~Di';

        return preg_match($php, $line, $found) === 1 ? preg_split('/ /', $found[1], flags: PREG_SPLIT_NO_EMPTY) ?: [] : null;
    }

    /**
     * The options PHP was given and does not hand a script, or null where they cannot be known: losing one
     * unsaid would run the build under another memory limit or without an extension.
     *
     * @param  list<string>  $argv
     * @return list<string>|null
     */
    private static function options(array $argv): ?array
    {
        $exact = @file_get_contents('/proc/self/cmdline');

        return is_string($exact) && $exact !== ''
            ? self::optionsAmong(explode("\0", substr($exact, 0, -1)), $argv)
            : self::optionsIn(rtrim((string) @shell_exec('ps -ww -o args= -p '.getmypid().' 2>/dev/null'), "\n"), $argv);
    }
}
