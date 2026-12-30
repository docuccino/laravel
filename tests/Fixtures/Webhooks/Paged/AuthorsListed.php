<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\Webhooks\Paged;

use Docuccino\Attributes\Webhook;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\AuthorData;
use Illuminate\Pagination\LengthAwarePaginator;

#[Webhook('authors.listed', payload: LengthAwarePaginator::class.'<'.AuthorData::class.'>')]
final readonly class AuthorsListed {}
