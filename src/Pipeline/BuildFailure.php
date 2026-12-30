<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Pipeline;

use Docuccino\Core\Provenance\ClassNames;
use Docuccino\Core\Provenance\SourcePathResolver;
use Docuccino\Laravel\Support\UnreadAccess;
use ParseError;
use ReflectionClass;
use Throwable;

/**
 * What to tell an author about an operation that would not build: where it was raised, what was
 * running, and what to try next. Only files, lines and class names are read off a trace and never an
 * argument, because a diagnostic is published.
 *
 * @internal
 */
final readonly class BuildFailure
{
    private const string CONTRACTS = '/^Docuccino\\\\Core\\\\Extensions\\\\Contracts\\\\/';

    /** A class that is not there, as PHP and reflection each say it. */
    private const string MISSING_CLASS = '/^(?:class|interface|trait|enum) "[^"]+" (?:not found|does not exist)$/i';

    public function __construct(private SourcePathResolver $paths) {}

    /** @param  string  $building  what was being documented, as its author would name it */
    public function help(Throwable|string $failure, string $building): string
    {
        if (is_string($failure)) {
            return 'Building '.$building.".\n"
                .'Correct the route, or remove it. A class that was just added or moved needs `composer dump-autoload`.';
        }

        if ($failure instanceof UnreadAccess) {
            return 'Building '.$building.".\n".$failure->help;
        }

        // What was wrapped is where it went wrong.
        while ($failure->getPrevious() !== null) {
            $failure = $failure->getPrevious();
        }

        $raised = $this->place($failure->getFile(), $failure->getLine());
        $reached = self::owner($failure->getFile()) === 'application' ? $raised : null;
        $extension = null;
        foreach ($failure->getTrace() as $call) {
            $class = $call['class'] ?? '';
            if ($class === DocumentGenerator::class) {
                break;
            }

            $extension ??= $this->extension($class);
            if (self::owner($call['file'] ?? '') === 'application') {
                $reached ??= $this->place($call['file'] ?? '', $call['line'] ?? 0);
            }
        }

        return implode("\n", array_filter([
            'Building '.$building.($extension === null ? '' : ', in the extension '.$extension).'.',
            $raised === null ? null : 'Raised at '.$raised.($reached === null || $reached === $raised ? '' : ', reached from '.$reached).'.',
            match (true) {
                preg_match(self::MISSING_CLASS, $failure->getMessage()) === 1 => 'Nothing can be loaded under that name. Check how it is spelled where it is used and that its package is installed. A class that was just added or moved needs `composer dump-autoload`; a name the container should know needs a binding.',
                $failure instanceof ParseError => 'PHP can\'t read that file. Correct the syntax there.',
                $extension !== null => 'That extension is not part of Docuccino. Fix it if it is yours, or report it to the package it comes from.',
                $reached !== null => 'That is this application\'s code, loaded or called to read the route. A build handles no request for the route and signs nobody in, so code that needs either fails here.',
                self::owner($failure->getFile()) === 'docuccino' => 'That is Docuccino\'s own code, so this is a bug in Docuccino. Please report it at https://github.com/docuccino/docuccino/issues with this message and its code, the place above, and your versions of PHP, laravel/framework and docuccino/laravel.',
                default => 'The cause can\'t be told from here. If this is a controller, look first at its constructor: a build may construct it, so everything it asks for has to be there outside a request.',
            },
        ]));
    }

    /** The class, where it is an extension Docuccino does not ship. */
    private function extension(string $class): ?string
    {
        return class_exists($class, false)
            && preg_grep(self::CONTRACTS, class_implements($class)) !== []
            && self::owner((string) (new ReflectionClass($class))->getFileName()) !== 'docuccino'
                ? (new ClassNames($this->paths))->ofName($class)
                : null;
    }

    /** `file:line` as the application would write it, or null where no file holds the code. */
    private function place(string $file, int $line): ?string
    {
        if (self::owner($file) === null) {
            return null;
        }

        $file = str_replace('\\', '/', $file);
        $vendor = strrpos($file, '/vendor/');

        return ($vendor === false ? $this->paths->relative($file) : substr($file, $vendor + 1)).':'.$line;
    }

    /** Whose code a file is. A closure out of the route cache gives its source as its file, which is nobody's. */
    private static function owner(string $file): ?string
    {
        // Docuccino's packages stand side by side, installed or in its own repository.
        $packages = preg_quote(str_replace('\\', '/', dirname(__DIR__, 3)), '#');

        return match (true) {
            ! is_file($file) => null,
            preg_match('#^'.$packages.'/[^/]+/src/#', str_replace('\\', '/', $file)) === 1 => 'docuccino',
            str_contains(str_replace('\\', '/', $file), '/vendor/') => 'library',
            default => 'application',
        };
    }
}
