<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\BodyParameterPrecedence;

use Docuccino\Attributes\BodyParameter;

#[BodyParameter('locale', type: 'string', description: 'Of the base.', required: true)]
#[BodyParameter('source', type: 'string', description: 'Of the base.')]
abstract class ApiController {}
