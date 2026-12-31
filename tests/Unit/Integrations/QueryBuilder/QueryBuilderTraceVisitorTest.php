<?php

declare(strict_types=1);

use Docuccino\Core\Inference\ConstValue;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\FoldsCallReturns;
use Docuccino\Core\Inference\SourceLocation;
use Docuccino\Core\Inference\TypeScope;
use Docuccino\Core\Provenance\SourcePathResolver;
use Docuccino\Laravel\Integrations\QueryBuilder\QbEntry;
use Docuccino\Laravel\Integrations\QueryBuilder\QueryBuilderTraceVisitor;
use Docuccino\Laravel\Tests\Fixtures\QueryBuilder\UninstalledGrade;
use Docuccino\Laravel\Tests\Support\StubTraceScope;
use Docuccino\Laravel\Tests\Support\ThrowingTraceScope;
use Docuccino\Laravel\Tests\Support\TraceScript;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * In-process proof of the QB trace visitor's harvest half over REAL php-parser nodes (a stub
 * TypeScope stands in for the engine). Complements the real-engine crown-jewel test (fixture group)
 * that proves recovery through a two-deep helper — this covers the allow-list variants (factory
 * descriptors, aggregate includes, sparse fields) and the unresolved-degradation contract the spike
 * fixture does not exercise.
 */
function traceQbSnippet(
    string $chain,
    array $customTerminals = ['paginateList'],
    array $foldedReturns = [],
    ?QueryBuilderTraceVisitor $visitor = null,
    ?ClassT $receiverType = null,
    ?TypeScope $scope = null,
): QueryBuilderTraceVisitor {
    $code = "<?php\n\$q = ".$chain.";\n";
    $parser = (new ParserFactory)->createForNewestSupportedVersion();
    $ast = $parser->parse($code) ?? [];

    $visitor ??= new QueryBuilderTraceVisitor(customTerminals: $customTerminals);
    $scope ??= new StubTraceScope($receiverType ?? new ClassT('Spatie\\QueryBuilder\\QueryBuilder'), $foldedReturns);

    $traverser = new NodeTraverser(new class($visitor, $scope) extends NodeVisitorAbstract
    {
        public function __construct(private $qb, private $scope) {}

        public function enterNode(Node $node)
        {
            if ($node instanceof Node\Expr) {
                $this->qb->enterNode($node, $this->scope);
            }

            return null;
        }
    });
    $traverser->traverse($ast);
    // The engine answers deferred return folds once the walk is over; so does the stub. A scope that
    // answered eagerly has nothing left to drain.
    if ($scope instanceof StubTraceScope) {
        $scope->drainReturnFolds();
    }

    return $visitor;
}

/**
 * @return list<array{string, string}>
 */
function entryPairs(array $entries): array
{
    return array_map(static fn (QbEntry $e): array => [$e->name, $e->kind], $entries);
}

it('recovers allowedFilters as strings and factory descriptors with their kind', function (): void {
    $facts = traceQbSnippet(
        "ListQueryBuilder::for(User::class)->allowedFilters(['name', AllowedFilter::exact('status'), AllowedFilter::partial('email'), AllowedFilter::scope('active')])"
    )->facts;

    expect(entryPairs($facts->filters))->toBe([
        ['name', 'default'],
        ['status', 'exact'],
        ['email', 'partial'],
        ['active', 'scope'],
    ]);
});

it('recovers allowedSorts (incl. AllowedSort::field) and defaultSort', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedSorts(['name', AllowedSort::field('created_at')])->defaultSort('name')"
    )->facts;

    expect(entryPairs($facts->sorts))->toBe([['name', 'default'], ['created_at', 'field']])
        ->and($facts->defaultSorts)->toBe(['name']);
});

it('recovers allowedIncludes incl. count/exists and QB v7 aggregate variants', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedIncludes(['author', AllowedInclude::count('commentsCount'), AllowedInclude::exists('publishedExists'), AllowedInclude::aggregate('rating', 'avg')])"
    )->facts;

    expect(entryPairs($facts->includes))->toBe([
        ['author', 'default'],
        ['commentsCount', 'count'],
        ['publishedExists', 'exists'],
        ['rating', 'aggregate'],
    ]);
});

it('recovers allowedFields as type.field paths', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedFields(['articles.title', 'articles.body', 'author.name'])"
    )->facts;

    expect(array_map(static fn (QbEntry $e): string => $e->name, $facts->fields))
        ->toBe(['articles.title', 'articles.body', 'author.name']);
});

it('detects the paginating terminal kind and the key the outermost call reads its page from', function (string $chain, string $kind, string $terminal, ?string $key): void {
    $facts = traceQbSnippet($chain)->facts;

    expect($facts->paginates)->toBeTrue()
        ->and($facts->paginationKind)->toBe($kind)
        ->and($facts->paginationTerminal)->toBe($terminal)
        ->and($facts->pageKey)->toBe($key);
})->with([
    'length-aware with per-page' => ['QueryBuilder::for(User::class)->paginate(25)', 'length', 'paginate', 'page'],
    'simple' => ['QueryBuilder::for(User::class)->simplePaginate()', 'simple', 'simplePaginate', 'page'],
    'cursor' => ['QueryBuilder::for(User::class)->cursorPaginate(50)', 'cursor', 'cursorPaginate', 'cursor'],
    'custom terminal (length)' => ['QueryBuilder::for(User::class)->paginateList(15)', 'length', 'paginateList', 'page'],
    // The page-name argument, which decides the key the endpoint really reads.
    'a renamed page key, positionally' => [
        "QueryBuilder::for(User::class)->paginate(25, ['*'], 'p')", 'length', 'paginate', 'p',
    ],
    'a renamed cursor key, by name' => [
        "QueryBuilder::for(User::class)->cursorPaginate(cursorName: 'after')", 'cursor', 'cursorPaginate', 'after',
    ],
    // Written but unfoldable: no key, where an absent name is the default one.
    'an unfoldable page name' => [
        'QueryBuilder::for(User::class)->paginate(25, [\'*\'], $pageName)', 'length', 'paginate', null,
    ],
    // A spread has no position of its own — it fills its index and every later one, so no argument is
    // where it looks, and the name may be in there: no key.
    'a spread' => ['QueryBuilder::for(User::class)->paginate(...$args)', 'length', 'paginate', null],
    // A name past an unreadable spread is unknowable too: unpacking a keyed array binds parameters BY
    // name, so the sequence may already have filled the one written here.
    'a name after a spread' => [
        "QueryBuilder::for(User::class)->paginate(...\$args, pageName: 'p')", 'length', 'paginate', null,
    ],
    // Except where the call site wrote the sequence out: those items ARE the arguments, at the positions
    // they take, so the page key in there is read rather than widened away.
    'a spread the call site wrote out' => [
        "QueryBuilder::for(User::class)->paginate(25, ...[['*'], 'p'])", 'length', 'paginate', 'p',
    ],
]);

it('records a diagnostic-bound unresolved entry for a non-constant filter, never silently dropping it', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedFilters(['name', AllowedFilter::exact(\$dynamic)])"
    )->facts;

    // The literal survives; the dynamic descriptor argument degrades to an unresolved note.
    expect(entryPairs($facts->filters))->toBe([['name', 'default']])
        ->and($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toContain('allowedFilters entry at test.php:');
});

it('recovers the subject model from a builder subclass\' parent::__construct', function (): void {
    // A subclass that IS the builder configures itself in its own constructor and never writes a `for()`:
    // the subject is the `Builder<Model>` its parent constructor is handed.
    $facts = traceQbSnippet(
        "parent::__construct(\\Workbench\\App\\Models\\Gadget::query()); \$this->allowedFilters(['name'])",
        receiverType: new ClassT('Spatie\\QueryBuilder\\QueryBuilder', [new ClassT('Workbench\\App\\Models\\Gadget')]),
    )->facts;

    expect($facts->subjectModel)->toBe('Workbench\\App\\Models\\Gadget')
        ->and($facts->filters)->toHaveCount(1);
});

it('ignores a __construct call that is not the parent\'s', function (): void {
    // Same argument, same types — only the `parent::` is gone, and with it any claim about the subject.
    $facts = traceQbSnippet(
        "self::__construct(\\Workbench\\App\\Models\\Gadget::query()); \$this->allowedFilters(['name'])",
        receiverType: new ClassT('Spatie\\QueryBuilder\\QueryBuilder', [new ClassT('Workbench\\App\\Models\\Gadget')]),
    )->facts;

    expect($facts->subjectModel)->toBeNull()
        ->and($facts->filters)->toHaveCount(1);
});

it('harvests a call site two trace roots both reach only once', function (): void {
    // Each root walks with its own memo, so a configure helper the action's walk AND a seeded constructor
    // root's walk both reach is visited twice. Harvesting it twice would document every entry twice — and
    // diagnose every unresolvable one twice.
    $chain = "ListQueryBuilder::for(App\\Models\\User::class)->allowedFilters(['name', AllowedFilter::exact(\$dynamic)])";

    $visitor = traceQbSnippet($chain);
    traceQbSnippet($chain, visitor: $visitor);

    expect(entryPairs($visitor->facts->filters))->toBe([['name', 'default']])
        ->and($visitor->facts->unresolved)->toHaveCount(1);
});

it('recovers the subject model from for(Model::class)', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters(['name'])"
    )->facts;

    expect($facts->subjectModel)->toBe('App\\Models\\User');
});

it('leaves the subject model null when for() is not reached', function (): void {
    // A bare allowedFilters chain with no for() origin in the snippet.
    $facts = traceQbSnippet("\$builder->allowedFilters(['name'])")->facts;

    expect($facts->subjectModel)->toBeNull();
});

it('recovers the internal column name from the second factory argument', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status', 'status_code')])"
    )->facts;

    expect($facts->filters[0]->name)->toBe('status')
        ->and($facts->filters[0]->internal)->toBe('status_code')
        ->and($facts->filters[0]->column())->toBe('status_code');
});

it('recovers a constant ->default() modifier and a ->nullable() modifier', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status')->default('published')->nullable()])"
    )->facts;

    $filter = $facts->filters[0];
    expect($filter->name)->toBe('status')
        ->and($filter->kind)->toBe('exact')
        ->and($filter->hasDefault)->toBeTrue()
        ->and($filter->default)->toBe('published')
        ->and($filter->nullable)->toBeTrue();
});

it('reads an enum case default as the value its query binds, at the call site and in a helper\'s body', function (string $default, string|int $value): void {
    // Spatie filters on the default as if it had been sent, and the query binds a case through
    // `enum_value()`: a backed case is its backing value and a pure one its name. A backed case's NAME is
    // a value the column never holds, which no request could send to mean the same thing.
    $called = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status')->default({$default})])"
    );
    $folded = traceQbSnippet(
        'QueryBuilder::for(App\\Models\\User::class)->allowedFilters([$this->statusFilter()])',
        foldedReturns: ['statusFilter' => TraceScript::foldOf("AllowedFilter::exact('status')->default({$default})")],
    );

    foreach ([$called, $folded] as $visitor) {
        $filter = $visitor->facts->filters[0];
        $enum = substr($default, 1, (int) strrpos($default, '::') - 1);

        expect($filter->hasDefault)->toBeTrue()
            ->and($filter->default)->toBe($value)
            ->and($filter->default)->toBe(Illuminate\Support\enum_value(constant(substr($default, 1))))
            // The value is written in the enum's file, so editing it re-documents the filter.
            ->and($visitor->dependencyFiles())->toBe([(new ReflectionEnum($enum))->getFileName()]);
    }
})->with([
    'string-backed' => ['\\Workbench\\App\\Enums\\WidgetStatus::Published', 'published'],
    'int-backed' => ['\\Workbench\\App\\Enums\\WidgetPriority::High', 10],
    'pure' => ['\\Workbench\\App\\Enums\\FormChannel::Post', 'Post'],
]);

/**
 * Spatie applies a default as if it had been sent: a list is matched as `whereIn`, an empty one applies
 * nothing, and `->default(null)` makes the filter nullable too, so the `null` it applies is accepted. A
 * keyed array or one holding a `null` is not a value set any request could send, so it is no default.
 */
it('reads a list default, and a null one as making the filter nullable', function (string $default, bool $hasDefault, mixed $value, bool $nullable): void {
    $filter = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status')->default({$default})])"
    )->facts->filters[0];

    expect($filter->hasDefault)->toBe($hasDefault)
        ->and($filter->default)->toBe($value)
        ->and($filter->nullable)->toBe($nullable);
})->with([
    'a list of values' => ["['draft', 'published']", true, ['draft', 'published'], false],
    'a list of cases is the values they bind' => ['[\\Workbench\\App\\Enums\\WidgetStatus::Draft, \\Workbench\\App\\Enums\\WidgetStatus::Published]', true, ['draft', 'published'], false],
    'a list written with its own keys' => ["[0 => 'draft', 1 => 'published']", true, ['draft', 'published'], false],
    'null' => ['null', true, null, true],
    'an empty list applies nothing' => ['[]', false, null, false],
    'a keyed array' => ["['state' => 'draft']", false, null, false],
    'a list holding null' => ["['draft', null]", false, null, false],
    'a list holding a value that does not fold' => ["['draft', \$dynamic]", false, null, false],
]);

it('degrades a non-constant ->default() to no default without dropping the entry', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status')->default(\$dynamic)])"
    )->facts;

    expect($facts->filters)->toHaveCount(1)
        ->and($facts->filters[0]->name)->toBe('status')
        ->and($facts->filters[0]->hasDefault)->toBeFalse()
        ->and($facts->unresolved)->toBe([]);
});

/**
 * Spatie splits a filter's values on its own `->delimiter()` where it set one, so the separator is part of
 * the filter, read at the call site and in a helper's body alike — and written either side of a default,
 * which is still the filter's default. The empty separator turns splitting off and is a value too.
 */
it('reads a filter\'s own ->delimiter(), at the call site and in a helper\'s body', function (string $modifiers, ?string $delimiter, ?string $default): void {
    $called = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status'){$modifiers}])"
    );
    $folded = traceQbSnippet(
        'QueryBuilder::for(App\\Models\\User::class)->allowedFilters([$this->statusFilter()])',
        foldedReturns: ['statusFilter' => TraceScript::foldOf("AllowedFilter::exact('status'){$modifiers}")],
    );

    foreach ([$called, $folded] as $visitor) {
        expect($visitor->facts->filters)->toHaveCount(1)
            ->and($visitor->facts->filters[0]->delimiter)->toBe($delimiter)
            ->and($visitor->facts->filters[0]->default)->toBe($default);
    }
})->with([
    'none' => ['', null, null],
    'a pipe' => ["->delimiter('|')", '|', null],
    'no splitting' => ["->delimiter('')", '', null],
    'before a default' => ["->delimiter('|')->default('draft|published')", '|', 'draft|published'],
    'after a default' => ["->default('draft')->delimiter('|')", '|', 'draft'],
    'set twice, the last call standing' => ["->delimiter(';')->delimiter('|')", '|', null],
]);

it('records a first-class-callable modifier as unresolved rather than peeling past it', function (): void {
    // `->default(...)` makes the whole entry a closure, not a configured filter. Peeling it would document
    // a filter the code never registers — and php-parser asserts on getArgs() for a first-class callable,
    // an AssertionError the engine swallows into a silently truncated trace.
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::exact('status')->default(...)])"
    )->facts;

    expect($facts->filters)->toBe([])
        ->and($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toContain('allowedFilters entry at test.php:');
});

it('attributes a comment directly above an allow-list entry as its description', function (): void {
    $chain = "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([\n"
        ."    // The lifecycle status of the record.\n"
        ."    AllowedFilter::exact('status'),\n"
        ."    AllowedFilter::partial('email'),\n"
        .'])';

    $facts = traceQbSnippet($chain)->facts;

    expect($facts->filters[0]->comment)->toBe('The lifecycle status of the record.')
        ->and($facts->filters[1]->comment)->toBeNull();
});

it('marks a static operator filter to type off its internal column, and leaves a non-static one untyped', function (string $chain, ?string $typeColumn): void {
    $facts = traceQbSnippet($chain)->facts;

    expect($facts->filters[0]->kind)->toBe('operator')
        ->and($facts->filters[0]->typeColumn)->toBe($typeColumn);
})->with([
    'EQUAL is static → typed off the name' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::operator('score', \\Spatie\\QueryBuilder\\Enums\\FilterOperator::EQUAL)])", 'score'],
    // The operator is part of the value, and `>10` is no value of the column.
    'DYNAMIC reads the operator from the value → string' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::operator('score', \\Spatie\\QueryBuilder\\Enums\\FilterOperator::DYNAMIC)])", null],
    'GREATER_THAN is not static → string' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::operator('score', \\Spatie\\QueryBuilder\\Enums\\FilterOperator::GREATER_THAN)])", null],
]);

it('reads the operator internal-column name from the fourth factory argument', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::operator('score', \\Spatie\\QueryBuilder\\Enums\\FilterOperator::EQUAL, 'and', 'score_cents')])"
    )->facts;

    expect($facts->filters[0]->internal)->toBe('score_cents')
        ->and($facts->filters[0]->typeColumn)->toBe('score_cents');
});

it('recovers a callback filter\'s where column from its inline closure, and bails on a complex body', function (string $chain, string $kind, ?string $typeColumn): void {
    $facts = traceQbSnippet($chain)->facts;

    expect($facts->filters[0]->kind)->toBe($kind)
        ->and($facts->filters[0]->typeColumn)->toBe($typeColumn);
})->with([
    'closure where' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::callback('active', function (\$q, \$value) { \$q->where('is_active', \$value); })])", 'callback', 'is_active'],
    'arrow where' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::callback('active', fn (\$q, \$value) => \$q->where('is_active', \$value))])", 'callback', 'is_active'],
    'complex closure bails' => ["QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::callback('active', function (\$q, \$value) { \$q->where('a', \$value); \$q->orWhere('b', \$value); })])", 'callback', null],
]);

it('recovers a custom filter class FQCN from the F::class form', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::custom('flag', App\\Filters\\FlagFilter::class)])"
    )->facts;

    expect($facts->filters[0]->kind)->toBe('custom')
        ->and($facts->filters[0]->filterClass)->toBe('App\\Filters\\FlagFilter');
});

it('reads the custom internal-column name from the third factory argument', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::custom('from', App\\Filters\\DateFilter::class, 'starts_at')])"
    )->facts;

    expect($facts->filters[0]->internal)->toBe('starts_at')
        ->and($facts->filters[0]->column())->toBe('starts_at');
});

it('types a project-factory filter off its written column argument, else its own key', function (): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([ListFilters::date('from_date', 'created_at'), ListFilters::date('until')])"
    )->facts;

    expect($facts->filters[0]->typeColumn)->toBe('created_at')
        ->and($facts->filters[1]->typeColumn)->toBe('until');
});

it('recovers the trashed filter, defaulting its name when called with no argument', function (): void {
    $facts = traceQbSnippet(
        'QueryBuilder::for(App\\Models\\User::class)->allowedFilters([AllowedFilter::trashed()])'
    )->facts;

    expect($facts->filters[0]->name)->toBe('trashed')
        ->and($facts->filters[0]->kind)->toBe('trashed');
});

it('attributes a comment directly above a bare-string filter entry as its description', function (): void {
    $chain = "QueryBuilder::for(App\\Models\\User::class)->allowedFilters([\n"
        ."    // The applicant's full name.\n"
        ."    'name',\n"
        .'])';

    $facts = traceQbSnippet($chain)->facts;

    expect($facts->filters[0]->name)->toBe('name')
        ->and($facts->filters[0]->kind)->toBe('default')
        ->and($facts->filters[0]->comment)->toBe("The applicant's full name.");
});

it('recovers a full chain built through a helper (all allow-lists + pagination together)', function (): void {
    $facts = traceQbSnippet(
        'QueryBuilder::for(User::class)'
        ."->allowedFilters(['name'])"
        ."->allowedSorts(['name'])"
        ."->allowedIncludes(['author'])"
        ."->allowedFields(['articles.title'])"
        .'->paginate()'
    )->facts;

    expect($facts->isEmpty())->toBeFalse()
        ->and($facts->filters)->toHaveCount(1)
        ->and($facts->sorts)->toHaveCount(1)
        ->and($facts->includes)->toHaveCount(1)
        ->and($facts->fields)->toHaveCount(1)
        ->and($facts->paginates)->toBeTrue();
});

it('recovers an entry the call site cannot name from the value its method returns', function (): void {
    // Nothing about `$this->termFilter()` names a filter, so the visitor defers it and the engine answers
    // with what the method returns. A written-argument fold still wins where there is one: the
    // `ListFilters`-style wrapper below keeps its call-site descriptor rather than being deferred.
    $facts = traceQbSnippet(
        "ListQueryBuilder::for(User::class)->allowedFilters([\$this->termFilter(), ListFilters::enum('status')])",
        foldedReturns: ['termFilter' => TraceScript::foldOf("AllowedFilter::callback('q', function (\$q, \$v) { \$q->where('title', \$v); })")],
    )->facts;

    expect(entryPairs($facts->filters))->toBe([['q', 'callback'], ['status', 'enum']])
        // The written position is kept: the folded entry lands where it was written, not appended after
        // the entries the walk recovered outright.
        ->and($facts->filters[0]->typeColumn)->toBe('title')
        ->and($facts->unresolved)->toBe([]);
});

it('expands a folded array return into one entry per item, each with its own comment', function (): void {
    // `->allowedFilters(...$this->allowedFilters())`: one folded return carrying several entries, plus the
    // leading comments written next to them inside the helper.
    $helper = "[\n"
        ."    // The lifecycle status of the record.\n"
        ."    AllowedFilter::exact('status'),\n"
        ."    AllowedFilter::partial('email')->nullable(),\n"
        .']';

    $facts = traceQbSnippet(
        'ListQueryBuilder::for(User::class)->allowedFilters(...$this->allowedFilters())',
        foldedReturns: ['allowedFilters' => TraceScript::foldOf($helper)],
    )->facts;

    expect(entryPairs($facts->filters))->toBe([['status', 'exact'], ['email', 'partial']])
        ->and($facts->filters[0]->comment)->toBe('The lifecycle status of the record.')
        // A modifier applied inside the helper survives too — it arrives on the descriptor's chain.
        ->and($facts->filters[1]->nullable)->toBeTrue()
        ->and($facts->unresolved)->toBe([]);
});

it('takes a synchronous engine\'s fold answer, leaving no placeholder token in the allow-list', function (): void {
    // FoldsCallReturns only promises the answer arrives before the trace RETURNS — an engine may answer
    // inside deferReturnFold() itself. The slot has to be registered by then, or the answer is dropped and
    // the reserved placeholder token is documented as a filter name.
    $inner = new StubTraceScope(
        new ClassT('Spatie\\QueryBuilder\\QueryBuilder'),
        ['termFilter' => TraceScript::foldOf("AllowedFilter::exact('status')")],
    );

    $eager = new class($inner) implements FoldsCallReturns, TypeScope
    {
        public function __construct(private readonly StubTraceScope $inner) {}

        public function deferReturnFold(Node\Expr $call, callable $onFolded): bool
        {
            $queued = $this->inner->deferReturnFold($call, $onFolded);
            $this->inner->drainReturnFolds();

            return $queued;
        }

        public function typeOf(Node\Expr $expr): DType
        {
            return $this->inner->typeOf($expr);
        }

        public function constantValueOf(Node\Expr $expr): ?ConstValue
        {
            return $this->inner->constantValueOf($expr);
        }

        public function location(Node $node): SourceLocation
        {
            return $this->inner->location($node);
        }
    };

    $facts = traceQbSnippet(
        "ListQueryBuilder::for(User::class)->allowedFilters(['name', \$this->termFilter(), 'email'])",
        scope: $eager,
    )->facts;

    // The folded entry lands in the position it was written, and nothing internal survives into the names.
    expect(entryPairs($facts->filters))->toBe([['name', 'default'], ['status', 'exact'], ['email', 'default']])
        ->and($facts->unresolved)->toBe([]);
});

it('recovers a sort and a default sort built by a method', function (): void {
    $facts = traceQbSnippet(
        'ListQueryBuilder::for(User::class)->allowedSorts($this->createdAtSort())->defaultSort($this->createdAtSort())',
        foldedReturns: ['createdAtSort' => TraceScript::foldOf("AllowedSort::field('created_at')")],
    )->facts;

    expect(entryPairs($facts->sorts))->toBe([['created_at', 'field']])
        ->and($facts->defaultSorts)->toBe(['created_at']);
});

it('degrades a deferred entry the engine could not fold, leaving no placeholder behind', function (string $chain, array $foldedReturns): void {
    $facts = traceQbSnippet($chain, foldedReturns: $foldedReturns)->facts;

    expect($facts->filters)->toBe([])
        ->and($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toContain('allowedFilters entry at test.php:');
})->with([
    // Queued, then answered with nothing — a branching or dynamic body.
    'fold failed' => ['ListQueryBuilder::for(User::class)->allowedFilters($this->termFilter())', ['termFilter' => [null, null]]],
    // Never queued — vendor, magic or over-budget, which is what the engine says by declining.
    'fold declined' => ['ListQueryBuilder::for(User::class)->allowedFilters(...$this->allowedFilters())', []],
    // Folded, but to a descriptor no name can be read out of.
    'fold unusable' => ['ListQueryBuilder::for(User::class)->allowedFilters($this->termFilter())', ['termFilter' => TraceScript::foldOf('AllowedFilter::exact($dynamic)')]],
]);

it('diagnoses an unresolvable call site once, however many entries it answered with', function (): void {
    // One helper, one written call site: an array of ten unusable entries is one thing the trace could not
    // resolve, and repeating the identical note per item would just be noise in the report.
    $helper = '[AllowedFilter::exact($a), AllowedFilter::exact($b), AllowedFilter::exact($c)]';

    $facts = traceQbSnippet(
        'ListQueryBuilder::for(User::class)->allowedFilters(...$this->allowedFilters())',
        foldedReturns: ['allowedFilters' => TraceScript::foldOf($helper)],
    )->facts;

    expect($facts->filters)->toBe([])
        ->and($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toContain('allowedFilters entry at test.php:');
});

it('relativises an unresolvable entry\'s file through the provenance path resolver', function (): void {
    // The note is cached inside the fragment, so an absolute path would make the cache host-specific.
    $resolver = new class implements SourcePathResolver
    {
        public function relative(string $file): string
        {
            return str_replace('/Users/dev/shop/', '', $file);
        }
    };

    $facts = traceQbSnippet(
        'QueryBuilder::for(User::class)->allowedFilters([AllowedFilter::exact($dynamic)])',
        visitor: new QueryBuilderTraceVisitor(paths: $resolver),
        scope: new StubTraceScope(new ClassT('Spatie\\QueryBuilder\\QueryBuilder'), file: '/Users/dev/shop/app/Queries/UserQuery.php'),
    )->facts;

    expect($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toStartWith('allowedFilters entry at app/Queries/UserQuery.php:');
});

it('degrades an unresolvable entry\'s file to its basename when there is no path resolver', function (): void {
    $facts = traceQbSnippet(
        'QueryBuilder::for(User::class)->allowedFilters([AllowedFilter::exact($dynamic)])',
        scope: new StubTraceScope(new ClassT('Spatie\\QueryBuilder\\QueryBuilder'), file: '/Users/dev/shop/app/Queries/UserQuery.php'),
    )->facts;

    expect($facts->unresolved)->toHaveCount(1)
        ->and($facts->unresolved[0])->toStartWith('allowedFilters entry at UserQuery.php:');
});

it('upgrades a named factory entry with the custom filter class its body fold wraps', function (string $body): void {
    // `PublicIdFilter::allowed('position_id')` names the filter at the call site, so the entry records
    // outright — and the body fold then names the ONE fact only it holds: the wrapped filter class.
    // Both recoverable forms: the folded `new F(...)` instance (the engine resolves `self` to the
    // concrete FQCN before answering) and the `F::class` string.
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedFilters([\\Workbench\\App\\Filters\\PublicIdFilter::allowed('position_id')])",
        foldedReturns: ['allowed' => TraceScript::foldOf($body)],
    )->facts;

    expect(entryPairs($facts->filters))->toBe([['position_id', 'allowed']])
        ->and($facts->filters[0]->filterClass)->toBe('Workbench\\App\\Filters\\PublicIdFilter')
        // Call-site typing is kept beneath it — the extension's fallback when the class says nothing.
        ->and($facts->filters[0]->typeColumn)->toBe('position_id')
        ->and($facts->filters[0]->factoryClass)->toBe('Workbench\\App\\Filters\\PublicIdFilter')
        ->and($facts->unresolved)->toBe([]);
})->with([
    'new-instance form' => ["\\Spatie\\QueryBuilder\\AllowedFilter::custom('position_id', new \\Workbench\\App\\Filters\\PublicIdFilter, 'position_id')"],
    'class-string form' => ["\\Spatie\\QueryBuilder\\AllowedFilter::custom('position_id', \\Workbench\\App\\Filters\\PublicIdFilter::class)"],
]);

it('leaves a named factory entry untouched when its body fold answers with anything else', function (string $method, array $foldedReturns): void {
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedFilters([\\Workbench\\App\\Filters\\LegacyKeyFilter::{$method}('legacy_id')])",
        foldedReturns: $foldedReturns,
    )->facts;

    // No upgrade, no diagnostic: the call-site entry stands exactly as recorded.
    expect(entryPairs($facts->filters))->toBe([['legacy_id', $method]])
        ->and($facts->filters[0]->filterClass)->toBeNull()
        ->and($facts->unresolved)->toBe([]);
})->with([
    // A branching body the engine could not fold.
    'fold failed' => ['allowed', ['allowed' => [null, null]]],
    // Never queued — the engine declines a vendor or unresolvable callee.
    'fold declined' => ['allowed', []],
    // Folded to a non-custom factory — call-site typing already answers those.
    'fold non-custom' => ['allowed', ['allowed' => TraceScript::foldOf("\\Spatie\\QueryBuilder\\AllowedFilter::exact('legacy_id')")]],
    // A call on the `new` object may return something else, so the class it was built from names nothing.
    'fold chained instance' => ['allowed', ['allowed' => TraceScript::foldOf("\\Spatie\\QueryBuilder\\AllowedFilter::custom('legacy_id', (new \\Workbench\\App\\Filters\\PublicIdFilter)->decorated())")]],
]);

it('does not upgrade a factory entry that types off a backed-enum class-string argument', function (): void {
    // A call-site enum argument is the more specific fact; the wrapped-class fold never contests it.
    $facts = traceQbSnippet(
        "QueryBuilder::for(User::class)->allowedFilters([ListFilters::enum('status', \\Workbench\\App\\Enums\\WidgetStatus::class)])",
        foldedReturns: ['enum' => TraceScript::foldOf("\\Spatie\\QueryBuilder\\AllowedFilter::custom('status', new \\Workbench\\App\\Filters\\PublicIdFilter)")],
    )->facts;

    expect($facts->filters[0]->factoryEnum)->toBe('Workbench\\App\\Enums\\WidgetStatus')
        ->and($facts->filters[0]->filterClass)->toBeNull();
});

it('recovers the wrapped filter class of a name-less factory entry from the same fold that names it', function (): void {
    // `$this->sharedFilter()` writes nothing at the call site: the ONE fold answers for the name, the
    // kind, AND — through the folded instance value — the filter class the body wraps.
    $facts = traceQbSnippet(
        'QueryBuilder::for(User::class)->allowedFilters([$this->sharedFilter()])',
        foldedReturns: ['sharedFilter' => TraceScript::foldOf("\\Spatie\\QueryBuilder\\AllowedFilter::custom('q', new \\Workbench\\App\\Filters\\PublicIdFilter)")],
    )->facts;

    expect(entryPairs($facts->filters))->toBe([['q', 'custom']])
        ->and($facts->filters[0]->filterClass)->toBe('Workbench\\App\\Filters\\PublicIdFilter');
});

it('keeps every filter of a list where one names an enum that cannot be loaded', function (): void {
    // The server runs without loading the enum, so it takes all three.
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->allowedFilters('title', ListFilters::enum('grade', ".UninstalledGrade::class."::class), 'id')"
    )->facts;

    expect(array_map(static fn (QbEntry $e): string => $e->name, $facts->filters))->toBe(['title', 'grade', 'id'])
        ->and($facts->filters[1]->factoryEnum)->toBeNull();
});

it('keeps every filter a helper answers with where one names an enum that cannot be loaded', function (): void {
    $facts = traceQbSnippet('QueryBuilder::for(App\\Models\\User::class)->allowedFilters(...$this->filters())', foldedReturns: [
        'filters' => [ConstValue::array([
            ConstValue::scalar('title'),
            ConstValue::descriptor('ListFilters::enum', [ConstValue::scalar('grade'), ConstValue::scalar(UninstalledGrade::class)]),
            ConstValue::scalar('id'),
        ]), null],
    ])->facts;

    expect(array_map(static fn (QbEntry $e): string => $e->name, $facts->filters))->toBe(['title', 'grade', 'id']);
});

it('reports an entry that fails to be read and keeps the rest of its list', function (string $method, string $list, string $entry, bool $spread): void {
    // An entry gone without a word would publish an enum that refuses a value the server takes.
    $entries = $spread ? "...['title', {$entry}, 'id']" : "'title', {$entry}, 'id'";
    $facts = traceQbSnippet(
        "QueryBuilder::for(App\\Models\\User::class)->{$method}({$entries})",
        scope: new ThrowingTraceScope(new StubTraceScope(new ClassT('Spatie\\QueryBuilder\\QueryBuilder'))),
    )->facts;

    expect(array_map(static fn (QbEntry|string $e): string => is_string($e) ? $e : $e->name, $facts->{$list}))->toBe(['title', 'id'])
        ->and($facts->unresolvedLists)->toBe([$list => true])
        ->and($facts->unresolved)->toBe([$method.' entry at test.php:2']);
})->with([
    'filters' => ['allowedFilters', 'filters'],
    'sorts' => ['allowedSorts', 'sorts'],
    'includes' => ['allowedIncludes', 'includes'],
    'fields' => ['allowedFields', 'fields'],
    'default sorts' => ['defaultSorts', 'defaultSorts'],
])->with([
    'its value' => ["'boom'"],
    'the helper it comes from' => ['$this->boom()'],
])->with(['written out' => [false], 'in an array' => [true]]);

it('reads the rest of a method where one expression cannot be typed', function (): void {
    $facts = traceQbSnippet(
        "[\$boom->name, QueryBuilder::for(App\\Models\\User::class)->allowedFilters('title')]",
        scope: new ThrowingTraceScope(new StubTraceScope(new ClassT('Spatie\\QueryBuilder\\QueryBuilder'))),
    )->facts;

    expect(array_map(static fn (QbEntry $e): string => $e->name, $facts->filters))->toBe(['title']);
});

it('follows a method by what it says it returns', function (DType $returns, bool $followed): void {
    expect((new QueryBuilderTraceVisitor)->followsReturnType($returns))->toBe($followed);
})->with([
    'a query builder' => [new ClassT('Spatie\\QueryBuilder\\QueryBuilder'), true],
    'an allow-list entry' => [new ClassT('Spatie\\QueryBuilder\\AllowedFilter'), true],
    'a class that cannot be loaded' => [new ClassT(UninstalledGrade::class), false],
    'no class' => [new UnknownT('test'), false],
]);
