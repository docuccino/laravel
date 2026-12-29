<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BuildFailure;

use Docuccino\Attributes\ExcludeFromDocs;
use Docuccino\Attributes\InDocs;
use Illuminate\Routing\Controller;
use RuntimeException;

/** A controller that says who may call it in a constructor that needs more than a build has. */
final class UnconstructableController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth:web');

        if (! app()->bound('tenant')) {
            throw new RuntimeException('No tenant is set');
        }
    }

    public function index(): void {}

    #[ExcludeFromDocs]
    public function hidden(): void {}

    #[InDocs('internal')]
    public function elsewhere(): void {}
}
