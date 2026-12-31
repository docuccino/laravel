<?php

declare(strict_types=1);

use Docuccino\Laravel\Tests\Support\ConsoleApplication;
use Docuccino\Laravel\Tests\Support\RecordingOutput;
use Docuccino\Laravel\Watch\ArtisanBuildRunner;

/*
 * The rebuild a watch session drives, run for real: a new process, in an application on disk. What crosses
 * from the session to that process is an environment variable, so only a build that reads it back proves it.
 */

beforeEach(function (): void {
    $this->application = ConsoleApplication::make();
});

afterEach(function (): void {
    $this->application->remove();
});

it('answers a rebuild from the fragment cache, and writes what a cold build writes', function (): void {
    $runner = new ArtisanBuildRunner($this->application->path.'/artisan');
    $document = $this->application->path.'/docs/openapi.json';

    // A one-off export first, which stores nothing, so what it wrote and said is a cold build's.
    $cold = $this->application->artisan(['docuccino:export']);
    expect($cold->getExitCode())->toBe(0, $cold->getOutput().$cold->getErrorOutput())
        ->and($this->application->fragments())->toBe([]);
    $bytes = (string) file_get_contents($document);
    expect($bytes)->toContain('"/api/forms"');

    $first = new RecordingOutput(false);
    expect($runner->build($first, null, null))->toBe(0);
    $stored = $this->application->fragments();

    $second = new RecordingOutput(false);
    expect($runner->build($second, null, null))->toBe(0);

    // A fragment that missed would have been written again, as another file under the same name.
    expect($stored)->not->toBe([])
        ->and($this->application->fragments())->toBe($stored)
        ->and(file_get_contents($document))->toBe($bytes)
        ->and($second->text())->toBe($first->text())
        ->and($second->text())->toContain('integration.disabled');
});
