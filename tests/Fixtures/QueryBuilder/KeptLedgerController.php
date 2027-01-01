<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\QueryBuilder;

use Spatie\QueryBuilder\QueryBuilder;
use Workbench\App\Models\Ledger;

/** A route that sends the whole model, and one that lets a request choose its fields. */
final class KeptLedgerController
{
    public function show(): Ledger
    {
        return new Ledger;
    }

    public function latest(): Ledger
    {
        return QueryBuilder::for(Ledger::class)->allowedFields('reference', 'opened_at')->firstOrFail();
    }
}
