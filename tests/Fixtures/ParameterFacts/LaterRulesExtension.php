<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Tests\Fixtures\ParameterFacts;

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Contracts\OperationExtension;
use Docuccino\Core\Extensions\Contracts\OperationPhase;
use Docuccino\Core\Patch\Contribution;

/** Says more of a parameter that is there already, as the rules of a request do a phase later. */
final class LaterRulesExtension implements OperationExtension
{
    public function phase(): OperationPhase
    {
        return OperationPhase::Request;
    }

    public function handle(OperationDraft $operation, RouteContext $context): void
    {
        $by = Contribution::integration('rules');
        foreach (str_contains($context->route->uri, '/found/') ? ['include', 'fields', 'only', 'per_page'] : [] as $name) {
            if ($operation->hasParameter('query', $name)) {
                $parameter = $operation->parameter('query', $name);
                $parameter->setRequired(true, $by);
                $parameter->setDescription('Of a rule.', $by);
                $parameter->schema()->set('type', 'boolean', $by);
                $parameter->schema()->set('maximum', 20, $by);
            }
        }
    }
}
