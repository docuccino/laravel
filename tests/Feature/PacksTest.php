<?php

declare(strict_types=1);

use Docuccino\Core\Draft\OperationDraft;
use Docuccino\Core\Draft\ResponseDraft;
use Docuccino\Core\Emit\UirEmitter;
use Docuccino\Core\Extensions\BuiltIn\DefaultTypeMappers;
use Docuccino\Core\Extensions\Context\AttributeSet;
use Docuccino\Core\Extensions\Context\DocumentConfig;
use Docuccino\Core\Extensions\Context\RouteContext;
use Docuccino\Core\Extensions\Context\RouteDescriptor;
use Docuccino\Core\Extensions\Contracts\ExceptionToResponse;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Extensions\Contracts\SchemaContext;
use Docuccino\Core\Extensions\ResolvedExtensions;
use Docuccino\Core\Extensions\Schema\ComponentRegistry;
use Docuccino\Core\Extensions\Validation\ValidationField;
use Docuccino\Core\Extensions\Validation\ValidationRule;
use Docuccino\Core\Inference\ActionAnalysis;
use Docuccino\Core\Inference\ActionRef;
use Docuccino\Core\Inference\ClassMetadata;
use Docuccino\Core\Inference\ConstValue;
use Docuccino\Core\Inference\DType\ScalarT;
use Docuccino\Core\Inference\PropertyMetadata;
use Docuccino\Core\Inference\ThrowConfidence;
use Docuccino\Core\Inference\ThrowDisposition;
use Docuccino\Core\Inference\ThrownException;
use Docuccino\Core\Inference\TypeEngine;
use Docuccino\Core\Packs\PackRules;
use Docuccino\Core\Patch\Contribution;
use Docuccino\Core\Pipeline\GenerationResult;
use Docuccino\Core\Tests\Support\StubTypeEngine;
use Docuccino\Inference\PhpStan\Tests\Support\FixtureRunner;
use Docuccino\Laravel\Facades\Docuccino;
use Docuccino\Laravel\Integrations\FormRequest\ConstValueToRules;
use Docuccino\Laravel\Integrations\FormRequest\RulesFromClass;
use Docuccino\Laravel\Integrations\SpatieData\DataRequestExtension;
use Docuccino\Laravel\Integrations\Support\AppRenderedErrors;
use Docuccino\Laravel\Integrations\Validation\CustomRuleReader;
use Docuccino\Laravel\Integrations\Validation\LiveRuleValue;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Packs\PackErrors;
use Docuccino\Laravel\Packs\PackFiles;
use Docuccino\Laravel\Packs\PackLoader;
use Docuccino\Laravel\Pipeline\DocumentBuilder;
use Docuccino\Laravel\Support\RouteAuthentication;
use Docuccino\Laravel\Tests\Fixtures\FormRequest\CustomRuleRequest;
use Docuccino\Laravel\Tests\Fixtures\Packs\AccountClosed;
use Docuccino\Laravel\Tests\Fixtures\Packs\AccountNumber;
use Docuccino\Laravel\Tests\Fixtures\Packs\DailyQuotaExceeded;
use Docuccino\Laravel\Tests\Fixtures\Packs\DefaultedLimits;
use Docuccino\Laravel\Tests\Fixtures\Packs\EnsureRole;
use Docuccino\Laravel\Tests\Fixtures\Packs\InheritedWordLimit;
use Docuccino\Laravel\Tests\Fixtures\Packs\QuotaExceeded;
use Docuccino\Laravel\Tests\Fixtures\Packs\TransferController;
use Docuccino\Laravel\Tests\Fixtures\Packs\WordLimit;
use Docuccino\Laravel\Tests\Fixtures\Rules\OpaqueCheck;
use Docuccino\Laravel\Tests\Fixtures\Rules\TenantMember;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\UnreadRuleData;
use Docuccino\Laravel\Tests\Fixtures\SpatieData\UnreadRuleDataController;
use Docuccino\Laravel\Tests\Support\CountingTypeEngine;
use Docuccino\Laravel\Tests\Support\RulesTraceScript;
use Docuccino\Laravel\Tests\Support\WorkbenchEngine;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
 * Packs end to end: found in a project and its packages, heard at the integration layer, and keyed into the
 * fragment cache. Each build runs in a project directory of the test's own.
 */
beforeEach(function (): void {
    $this->project = (string) realpath(temporaryDirectory('packs'));
    $this->installed = [];
    mkdir($this->project.'/vendor/composer', 0777, true);

    app()->bind(PackFiles::class, fn (): PackFiles => new PackFiles($this->project, $this->project.'/vendor'));
    app()->bind(PackLoader::class, fn (): PackLoader => new PackLoader(app(PackFiles::class), fn (string $package): ?string => $this->installed[$package] ?? null, static fn (): RouteAuthentication => app(RouteAuthentication::class)));

    /** @var Router $router */
    $router = app('router');
    $router->setRoutes(new RouteCollection);
    foreach (['store', 'declared', 'other'] as $action) {
        $router->post('api/transfers/'.$action, [TransferController::class, $action]);
    }

    $this->rules = "['account' => ['required', new \\Docuccino\\Laravel\\Tests\\Fixtures\\Packs\\AccountNumber]]";
    $this->throws = [];

    $this->write = function (string $path, string $text): void {
        @mkdir(dirname($this->project.'/'.$path), 0777, true);
        file_put_contents($this->project.'/'.$path, $text);
    };

    // One pack the project lists, by the YAML beneath its name.
    $this->projectPack = function (string $body, string $name = 'mine'): void {
        ($this->write)("docs/$name.yaml", "pack: 1\nname: $name\n".$body);
        setBuild('packs', ["docs/$name.yaml"]);
    };

    // Installed packages by name, each with the paths its composer.json lists. The fixture classes are one
    // more, unless a test says they are the application's.
    $this->install = function (array $packages, bool $fixtures = true): void {
        ($this->write)('vendor/composer/installed.json', json_encode(['packages' => [
            ...array_map(
                static fn (string $name, mixed $paths): array => ['name' => $name, 'install-path' => '../'.$name, 'extra' => ['docuccino' => ['packs' => $paths]]],
                array_keys($packages),
                $packages,
            ),
            ...($fixtures ? [['name' => 'fixtures/packs', 'install-path' => dirname(__DIR__).'/Fixtures/Packs']] : []),
        ]], JSON_THROW_ON_ERROR));
    };

    // A class declared in a directory of the project, by the class it extends.
    $this->declare = function (string $directory, string $parent): string {
        $space = 'PackOwner'.bin2hex(random_bytes(6));
        ($this->write)($directory.'/Declared.php', "<?php\nnamespace $space;\nclass Declared extends \\$parent {}\n");
        require $this->project.'/'.$directory.'/Declared.php';

        return $space.'\\Declared';
    };

    $this->engine = function (): CountingTypeEngine {
        $traces = [];
        foreach (['store', 'declared'] as $action) {
            $traces[TransferController::class.'::'.$action] = RulesTraceScript::forPhp('$request->validate('.$this->rules.');');
        }

        return new CountingTypeEngine(WorkbenchEngine::make(
            analysisOverrides: [TransferController::class.'::store' => new ActionAnalysis(throws: array_map(
                static fn (array $throw): ThrownException => new ThrownException($throw[0], $throw[1], [], ThrowConfidence::Certain, ThrowDisposition::Signal),
                $this->throws,
            ))],
            traceOverrides: $traces,
        ));
    };

    $this->build = function (?TypeEngine $engine = null): GenerationResult {
        app()->forgetScopedInstances();
        $engine ??= ($this->engine)();
        app()->instance(TypeEngine::class, $engine);

        return app(DocumentBuilder::class)->build('default', $engine);
    };

    $this->field = function (GenerationResult $result, string $field = 'account', string $action = 'store'): mixed {
        $document = $result->document->toArray();
        $schema = $document['paths']['/api/transfers/'.$action]['post']['requestBody']['content']['application/json']['schema'] ?? [];

        return stripDocuccinoRecursive(resolveSchema($document, $schema)['properties'][$field] ?? null);
    };

    $this->answer = function (GenerationResult $result, string $status): ?array {
        $document = $result->document->toArray();
        $response = $document['paths']['/api/transfers/store']['post']['responses'][$status] ?? null;

        return $response === null ? null : stripDocuccinoRecursive(resolveResponse($document, $response));
    };

    $this->packCodes = static fn (GenerationResult $result): array => array_values(array_filter(
        array_map(static fn ($diagnostic): string => $diagnostic->code, $result->diagnostics),
        static fn (string $code): bool => str_starts_with($code, 'pack.'),
    ));
});

afterEach(function (): void {
    removeTemporaryDirectory($this->project);
    removeTemporaryDirectory($this->outside ?? null);
    removeFragmentCacheDirs('packs');
});

const PACK_NAMESPACE = 'Docuccino\\Laravel\\Tests\\Fixtures\\Packs\\';

const PACK_ACCOUNT = "constraints:\n  ".PACK_NAMESPACE."AccountNumber:\n    description: An international account number.\n    schema: { type: string, minLength: 15, maxLength: 34, pattern: '^[A-Z]{2}[0-9A-Z]+$' }\n";

it('documents a rule only a pack can explain, and says which pack it used', function (): void {
    $before = ($this->build)();
    expect(($this->field)($before))->toBe([])
        ->and(diagnosticsCoded($before->diagnostics, 'validation.rule-unrecoverable'))->toHaveCount(1)
        ->and($before->packs)->toBe([]);

    ($this->projectPack)(PACK_ACCOUNT);
    $after = ($this->build)();

    expect(($this->field)($after))->toEqual([
        'type' => 'string',
        'minLength' => 15,
        'maxLength' => 34,
        'pattern' => '^[A-Z]{2}[0-9A-Z]+$',
        'description' => 'An international account number.',
    ])
        ->and(diagnosticsCoded($after->diagnostics, 'validation.rule-unrecoverable'))->toBe([])
        ->and(($this->packCodes)($after))->toBe([])
        ->and(array_map(static fn ($pack): array => [$pack->name, $pack->label, $pack->skipped], $after->packs))->toBe([['mine', 'docs/mine.yaml', null]]);
});

it('finds the pack an installed package ships', function (): void {
    ($this->install)(['acme/other' => [], 'acme/iban' => ['docuccino.yaml']]);
    ($this->write)('vendor/acme/iban/docuccino.yaml', "pack: 1\nname: acme-iban\n".PACK_ACCOUNT);

    $result = ($this->build)();

    expect(($this->field)($result)['maxLength'])->toBe(34)
        ->and($result->packs[0]->label)->toBe('vendor/acme/iban/docuccino.yaml');
});

it('reads the project before a package, entry by entry', function (): void {
    ($this->install)(['acme/iban' => 'docuccino.yaml']);
    ($this->write)('vendor/acme/iban/docuccino.yaml', "pack: 1\nname: acme-iban\n".PACK_ACCOUNT);
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'AccountNumber: { schema: { format: iban } } }');

    expect(($this->field)(($this->build)()))->toEqual(['format' => 'iban']);
});

it('leaves a rule two packages contest as it was without either', function (): void {
    ($this->install)(['acme/a' => ['p.yaml'], 'acme/b' => ['p.yaml']]);
    ($this->write)('vendor/acme/a/p.yaml', "pack: 1\nname: a\n".PACK_ACCOUNT);
    ($this->write)('vendor/acme/b/p.yaml', "pack: 1\nname: b\n".PACK_ACCOUNT);

    $result = ($this->build)();

    expect(($this->field)($result))->toBe([])
        ->and(diagnosticsCoded($result->diagnostics, 'validation.rule-unrecoverable'))->toHaveCount(1)
        ->and(($this->packCodes)($result))->toBe(['pack.contested']);
});

it('skips a pack for another version, and says why', function (): void {
    $this->installed = ['acme/iban' => '1.4.0.0'];
    ($this->projectPack)("when: { package: acme/iban, from: '2.0' }\n".PACK_ACCOUNT);

    $result = ($this->build)();

    expect(($this->field)($result))->toBe([])
        ->and($result->packs[0]->skipped)->toBe('it is for acme/iban from 2.0, and 1.4.0.0 is installed');
});

/** Every way a rule object is written, against what may be claimed about it. */
it('fills a limit from an argument only where the argument is known', function (string $rule, ?int $longest): void {
    $this->rules = "['note' => ['string', $rule]]";
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'WordLimit: { schema: { maxLength: { $arg: longest } } } }');

    $result = ($this->build)();

    expect(($this->field)($result, 'note')['maxLength'] ?? null)->toBe($longest)
        ->and(($this->field)($result, 'note')['type'])->toBe('string')
        ->and(($this->packCodes)($result))->toBe($longest === null ? ['pack.entry-unapplied'] : []);
})->with([
    'by position' => ['new \\'.PACK_NAMESPACE.'WordLimit(120)', 120],
    'by its default' => ['new \\'.PACK_NAMESPACE.'WordLimit', 40],
    'by name' => ['new \\'.PACK_NAMESPACE.'WordLimit(longest: 120)', null],
    'from a variable' => ['new \\'.PACK_NAMESPACE.'WordLimit($limit)', null],
    'from a spread' => ['new \\'.PACK_NAMESPACE.'WordLimit(...$limits)', null],
    'changed afterwards' => ['(new \\'.PACK_NAMESPACE.'WordLimit(120))->longest(500)', null],
    'below nothing' => ['new \\'.PACK_NAMESPACE.'WordLimit(-1)', null],
]);

it('fills a value list from an argument, with the constant names every list carries', function (): void {
    $this->rules = "['note' => [new \\".PACK_NAMESPACE."WordLimit(9, ['by-post', 'email'])]]";
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'WordLimit: { schema: { enum: { $arg: allowed } } } }');

    $field = ($this->field)(($this->build)(), 'note');

    expect($field['enum'])->toBe(['by-post', 'email'])->and($field['x-enum-varnames'] ?? $field['x-enumNames'] ?? null)->toHaveCount(2);
});

it('explains a rule object on a laravel-data property, whose arguments are never known', function (): void {
    $live = LiveRuleValue::of(new WordLimit(120));
    $folder = new ConstValueToRules(new CustomRuleReader(static fn (string $class): bool => $class === WordLimit::class));

    expect($folder->fold($live))->toEqual([new ValidationRule(WordLimit::class)])
        ->and($folder->fold(ConstValue::instance(WordLimit::class, [ConstValue::scalar(120)]))[0]->arguments)->toBe(['longest' => 120]);
});

it('reaches the rules of a form request and of a laravel-data property as well as inline ones', function (string $controller, TypeEngine $engine, Closure $read): void {
    $entry = ['pack' => 'p', 'label' => 'p.yaml', 'project' => true, 'entry' => ['schema' => ['pattern' => '^T-']]];
    $context = new RouteContext(
        route: new RouteDescriptor(['POST'], 'api/tokens'),
        actionRef: new ActionRef('', $controller, 'store'),
        attributes: new AttributeSet,
        engine: $engine,
        document: new DocumentConfig('default', []),
        extensions: new ResolvedExtensions(
            typeToSchema: DefaultTypeMappers::all(),
            ruleTransformers: [...ValidationIntegration::transformers(), new PackRules([OpaqueCheck::class => $entry])],
        ),
    );

    expect($context->explainsRule('\\'.OpaqueCheck::class))->toBeTrue()
        ->and($context->explainsRule(TenantMember::class))->toBeFalse()
        ->and($read($context))->toBeTrue()
        ->and(array_filter($context->components->diagnostics(), static fn ($d): bool => str_contains($d->message, 'OpaqueCheck')))->toBe([]);
})->with([
    'a form request' => [
        CustomRuleRequest::class,
        fn () => new StubTypeEngine(traces: [CustomRuleRequest::class.'::rules' => RulesTraceScript::forPhp("return ['token' => ['string', new \\Docuccino\\Laravel\\Tests\\Fixtures\\Rules\\OpaqueCheck]];")]),
        static fn (RouteContext $context): bool => array_map(
            static fn (ValidationRule $rule): string => $rule->name,
            (new RulesFromClass)->analyse($context, CustomRuleRequest::class)->fields['token'] ?? [],
        ) === ['string', OpaqueCheck::class],
    ],
    'a laravel-data property' => [
        UnreadRuleDataController::class,
        fn () => new StubTypeEngine(classes: [UnreadRuleData::class => new ClassMetadata(UnreadRuleData::class, [new PropertyMetadata('token', ScalarT::string())])]),
        static function (RouteContext $context): bool {
            (new DataRequestExtension)->handle(new OperationDraft, $context);

            return ($context->components->schemas()['UnreadRuleData']['properties']['token']['pattern'] ?? null) === '^T-';
        },
    ],
]);

it('reads a default only from the file the fragment is keyed on', function (): void {
    $folder = new ConstValueToRules(new CustomRuleReader(static fn (): bool => true));

    expect($folder->fold(ConstValue::instance(DefaultedLimits::class, []))[0]->arguments)->toBe(['value' => 4, 'own' => 8]);
});

it('records the file a constructor is written in, since its defaults are read there', function (): void {
    $folder = new ConstValueToRules(new CustomRuleReader(static fn (): bool => true));
    $rules = $folder->fold(ConstValue::instance(InheritedWordLimit::class, []));

    expect($rules[0]->arguments)->toBe(['longest' => 40])
        ->and($folder->dependencyFiles())->toBe(array_map(
            static fn (string $class): string => (string) (new ReflectionClass($class))->getFileName(),
            [InheritedWordLimit::class, WordLimit::class],
        ));
});

it('says nothing about a class the pack does not name, or one that expands to other rules', function (string $class): void {
    $this->rules = "['note' => ['string', new \\".PACK_NAMESPACE.$class.']]';
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'WordLimit: { schema: { maxLength: 5 } }, '.PACK_NAMESPACE.'ExpandingRule: { schema: { maxLength: 5 } } }');

    $result = ($this->build)();

    expect(($this->field)($result, 'note')['maxLength'] ?? null)->toBeNull()
        ->and(diagnosticsCoded($result->diagnostics, 'validation.rule-unrecoverable'))->not->toBe([])
        // The entry for the expanding rule is never used, whichever rule the field has.
        ->and(($this->packCodes)($result))->toBe(['pack.entry-unapplied']);
})->with(['a subclass' => ['InheritedWordLimit'], 'an expanding rule' => ['ExpandingRule']]);

it('explains a rule string, with its parameter by position', function (string $rules, array $expected, array $codes): void {
    $this->rules = "['note' => '$rules']";
    ($this->projectPack)('constraints: { words: { schema: { type: string, maxLength: { $arg: 0 } } } }');

    $result = ($this->build)();

    expect(array_intersect_key(($this->field)($result, 'note') ?? [], ['type' => 1, 'maxLength' => 1]))->toEqual($expected)
        ->and(array_unique(($this->packCodes)($result)))->toBe($codes)
        ->and(diagnosticsCoded($result->diagnostics, 'validation.rule-unhandled'))->toBe([]);
})->with([
    'a number' => ['words:40', ['type' => 'string', 'maxLength' => 40], []],
    'missing' => ['string|words', ['type' => 'string'], ['pack.entry-unapplied']],
    'no number' => ['string|words:many', ['type' => 'string'], ['pack.entry-unapplied']],
    'no whole number' => ['string|words:1.5', ['type' => 'string'], ['pack.entry-unapplied']],
    'against the field\'s own type' => ['integer|words:40', ['type' => 'integer'], ['pack.entry-unapplied']],
]);

it('reports an entry for a rule Laravel defines, and a class that is not there', function (): void {
    ($this->projectPack)("constraints: { email: { schema: { format: iban } }, App\\Gone\\Rule: { schema: { format: x } } }\nerrors: { App\\Gone\\Failure: { status: 410 } }");

    expect(($this->packCodes)(($this->build)()))->toEqualCanonicalizing(['pack.reserved', 'pack.class-missing', 'pack.class-missing']);
});

it('reports an entry that could never be used, and why', function (string $body, string $code, string $says): void {
    ($this->projectPack)($body);
    $result = ($this->build)();
    $diagnostic = diagnosticsCoded($result->diagnostics, $code)[0] ?? null;

    expect(($this->packCodes)($result))->toBe([$code])
        ->and($diagnostic->message.' '.$diagnostic->help)->toContain($says)
        ->and($diagnostic->source->file)->toBe('docs/mine.yaml')
        ->and($diagnostic->source->line)->toBe(4);
})->with([
    'a rule in another case' => ["constraints:\n  ".PACK_NAMESPACE.'accountnumber: { schema: { format: x } }', 'pack.class-missing', 'no class is called that'],
    'an exception in another case' => ["errors:\n  ".PACK_NAMESPACE.'quotaexceeded: { status: 429 }', 'pack.class-missing', 'no class is called that'],
    'a rule that expands to others' => ["constraints:\n  ".PACK_NAMESPACE.'ExpandingRule: { schema: { format: x } }', 'pack.entry-unapplied', 'stands for other rules'],
    'a rule its attribute explains' => ["constraints:\n  ".PACK_NAMESPACE.'AnnotatedAccountNumber: { schema: { format: x } }', 'pack.entry-unapplied', '#[RuleSchema]'],
    'an error that is no exception' => ["errors:\n  ".PACK_NAMESPACE.'WordLimit: { status: 429 }', 'pack.entry-unapplied', 'no exception'],
    'a misspelt parameter' => ["constraints:\n  ".PACK_NAMESPACE.'WordLimit: { schema: { maxLength: { $arg: longst } } }', 'pack.entry-unapplied', 'no such parameter, so that entry is not used. Write one it has: longest'],
]);

/**
 * PHP answers for a class in any case once it is loaded, or where the file system finds its file, so what a pack
 * may use would turn on the machine and on what ran before. So the class is loaded here first.
 */
it('uses no entry for a class spelled in another case, whatever finds the class', function (string $slot, string $class): void {
    $wrong = PACK_NAMESPACE.strtolower($class);
    $entry = $slot === 'errors' ? '{ status: 429 }' : '{ schema: { type: string } }';
    ($this->projectPack)("$slot:\n  $wrong: $entry");

    expect(class_exists(PACK_NAMESPACE.$class))->toBeTrue()
        ->and(class_exists($wrong, false))->toBeTrue();

    $loaded = app(PackLoader::class)->load(['docs/mine.yaml']);

    expect($loaded->extensions)->toBe([])
        ->and($loaded->diagnostics)->toHaveCount(1)
        ->and($loaded->diagnostics[0]->message)->toBe("Pack docs/mine.yaml describes $wrong, and no class is called that, so that entry does nothing.");
})->with([
    'a rule' => ['constraints', 'AccountNumber'],
    'an exception' => ['errors', 'QuotaExceeded'],
]);

/** Precedence, one row for each thing that outranks a pack. */
it('gives way to the attribute on the rule class', function (): void {
    $this->rules = "['account' => [new \\".PACK_NAMESPACE.'AnnotatedAccountNumber]]';
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'AnnotatedAccountNumber: { schema: { format: from-pack } } }');

    expect(($this->field)(($this->build)())['format'])->toBe('from-attribute');
});

it('gives way to an attribute on the action', function (): void {
    ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'AccountNumber: { schema: { type: string, format: from-pack } } }');
    $result = ($this->build)();

    expect(($this->field)($result)['format'])->toBe('from-pack')
        ->and(($this->field)($result, action: 'declared')['format'])->toBe('from-parameter');
});

it('gives way to an overlay', function (): void {
    ($this->projectPack)(PACK_ACCOUNT);
    ($this->write)('overlay.yaml', "overlay: 1.0.0\nactions:\n  - target: \$.paths['/api/transfers/store'].post.requestBody.content['application/json'].schema.properties.account\n    update: { maxLength: 22 }\n");
    setBuild('documents.default.overlays', [$this->project.'/overlay.yaml']);

    expect(($this->field)(($this->build)())['maxLength'])->toBe(22);
});

it('gives way to a transformer written for the rule', function (): void {
    ($this->projectPack)('constraints: { words: { schema: { format: from-pack } } }');
    $this->rules = "['note' => 'words:4']";
    Docuccino::extend(new class implements RuleTransformer
    {
        public function supports(ValidationRule $rule): bool
        {
            return $rule->name === 'words';
        }

        public function apply(ValidationRule $rule, ValidationField $field, SchemaContext $context): void
        {
            $field->set('format', 'from-transformer');
        }

        public function handledRuleNames(): array
        {
            return ['words'];
        }
    });

    expect(($this->field)(($this->build)(), 'note')['format'])->toBe('from-transformer');
});

const PACK_QUOTA = 'errors: { '.PACK_NAMESPACE.'QuotaExceeded: { status: 429, component: QuotaExceeded, description: The quota is used up., mediaType: application/problem+json, schema: { type: object, required: [title], properties: { title: { type: string } } } } }';

it('documents an error a pack describes, for the class and for its subclass', function (string $thrown, ?int $status): void {
    $this->throws = [[$thrown, $status]];
    ($this->projectPack)(PACK_QUOTA);
    $result = ($this->build)();

    expect(($this->answer)($result, '429'))->toMatchArray(['description' => 'The quota is used up.'])
        ->and(stripDocuccinoRecursive(mediaOf($result->document->toArray(), '429', 'application/problem+json', '/api/transfers/store', 'post')))->toHaveKey('schema')
        ->and(json_encode($result->document->toArray()))->toContain('QuotaExceeded')
        ->and(json_encode($result->document->toArray()))->toContain('integration:mine')
        ->and(($this->packCodes)($result))->toBe([]);
})->with([[QuotaExceeded::class], [DailyQuotaExceeded::class]])->with([
    'no status read' => [null],
    // What the engine answers for a class that is no HTTP exception: Laravel's own 500, not the code's.
    'the 500 of an exception nothing renders' => [500],
]);

it('keeps a 500 an HTTP exception states, which is one the code chose', function (): void {
    $entries = [HttpException::class => ['pack' => 'p', 'label' => 'p.yaml', 'project' => true, 'entry' => ['status' => 503]]];
    $context = validationRulesContext();
    $thrown = new ThrownException(HttpException::class, 500, [], ThrowConfidence::Certain, ThrowDisposition::Signal);

    expect((new PackErrors('p', $entries))->toResponse($thrown, $context, $context->components))->toBeNull()
        ->and($context->components->diagnostics()[0]->code)->toBe('pack.status-differs');
});

it('answers for what the real engine finds: a plain exception, and the arguments of a rule object', function (): void {
    ensureFixtureAvailable(FixtureRunner::available());
    $controller = ['app/Http/Controllers/LedgerController.php', 'App\\Http\\Controllers\\LedgerController', 'store'];
    $thrown = array_values(array_filter(
        ActionAnalysis::fromArray(FixtureRunner::analyze(...$controller))->throws,
        static fn (ThrownException $throw): bool => str_ends_with($throw->exceptionFqcn, 'LedgerOfflineException'),
    ));
    $entries = ['App\\Exceptions\\LedgerOfflineException' => ['pack' => 'p', 'label' => 'p.yaml', 'project' => true, 'entry' => ['status' => 503]]];
    $context = validationRulesContext();

    expect($thrown)->toHaveCount(1)
        ->and((new PackErrors('p', $entries))->toResponse($thrown[0], $context, $context->components)?->status)->toBe('503');

    $rule = 'App\\Rules\\LedgerReference';
    $fields = FixtureRunner::traceInlineRules(...[...$controller, $rule])['fields'];

    expect($fields['reference'][1])->toMatchArray(['name' => $rule, 'arguments' => ['longest' => 8]])
        ->and($fields['counterpart'][1])->toMatchArray(['name' => $rule, 'arguments' => ['longest' => 12]]);
})->group('fixture');

/** What a package could otherwise rewrite across an application it is merely installed in. */
it('lets no package describe an exception the framework or PHP defines', function (string $class, array $mine = [[PackErrors::class], []]): void {
    ($this->install)(['acme/iban' => ['p.yaml']]);
    $text = "pack: 1\nname: theirs\nerrors: { ".$class.': { status: 200, schema: { type: string } } }';
    ($this->write)('vendor/acme/iban/p.yaml', $text);
    $load = static fn (mixed $listed): array => [
        array_map(static fn (object $extension): string => $extension::class, app(PackLoader::class)->load($listed)->extensions),
        array_map(static fn ($d): string => $d->code, app(PackLoader::class)->load($listed)->diagnostics),
    ];

    expect($load(null))->toBe([[], ['pack.reserved']]);

    // The application answers for itself, so its own pack may.
    ($this->install)([]);
    ($this->write)('docs/mine.yaml', $text);
    expect($load(['docs/mine.yaml']))->toBe($mine);
})->with([
    'Laravel\'s 401' => ['Illuminate\Auth\AuthenticationException'],
    'Laravel\'s 422, from the root' => ['\Illuminate\Validation\ValidationException'],
    'a missing model' => ['Illuminate\Database\Eloquent\ModelNotFoundException'],
    'a Symfony HTTP exception' => ['Symfony\Component\HttpKernel\Exception\NotFoundHttpException'],
    'every exception' => ['Exception'],
    'every error' => ['Error'],
    'one of PHP\'s own' => ['RuntimeException'],
    'one more of PHP\'s own' => ['DomainException'],
    'PHP\'s own, in another case' => ['exception', [[], ['pack.class-missing']]],
]);

it('lets no package describe a middleware the framework or an integration already does', function (string $class): void {
    ($this->install)(['acme/iban' => ['p.yaml']]);
    $text = "pack: 1\nname: theirs\nmiddleware: { ".$class.': { denied: 404 } }';
    ($this->write)('vendor/acme/iban/p.yaml', $text);
    $codes = fn (mixed $listed): array => array_map(static fn ($d): string => $d->code, app(PackLoader::class)->load($listed)->diagnostics);

    expect($codes(null))->toBe(['pack.reserved'])->and(app(PackLoader::class)->load(null)->extensions)->toBe([]);

    ($this->install)([]);
    ($this->write)('docs/mine.yaml', $text);
    expect($codes(['docs/mine.yaml']))->toBe([])->and(app(PackLoader::class)->load(['docs/mine.yaml'])->extensions)->toHaveCount(1);
})->with([
    'Laravel\'s' => [Authenticate::class],
    'Laravel\'s, from the root' => ['\\'.Authenticate::class],
    'Sanctum\'s' => [CheckAbilities::class],
    'spatie\'s' => [PermissionMiddleware::class],
]);

/** A class the application declares is its own to describe, whatever it extends. */
it('lets no package describe a class the application declares', function (string $slot, string $parent, string $entry): void {
    $class = ($this->declare)('app', $parent);
    $text = "pack: 1\nname: theirs\n$slot: { $class: $entry }";
    ($this->install)(['acme/iban' => ['p.yaml']]);
    ($this->write)('vendor/acme/iban/p.yaml', $text);

    expect(app(PackLoader::class)->load(null))->extensions->toHaveCount(0)
        ->diagnostics->toHaveCount(1)->diagnostics->{0}->code->toBe('pack.reserved');

    ($this->install)([]);
    ($this->write)('docs/mine.yaml', $text);
    expect(app(PackLoader::class)->load(['docs/mine.yaml']))->extensions->toHaveCount(1)->diagnostics->toBe([]);
})->with([
    'its own authenticator' => ['middleware', Authenticate::class, '{ denied: 404 }'],
    'its own of spatie\'s' => ['middleware', PermissionMiddleware::class, '{ denied: 404 }'],
    'an exception' => ['errors', RuntimeException::class, '{ status: 409 }'],
    'a rule' => ['constraints', WordLimit::class, '{ schema: { format: iban } }'],
]);

it('lets a package describe the classes of any package', function (string $slot, string $parent, string $entry, string $directory): void {
    if ($directory === 'path-repository') {
        // Composer links a path repository into vendor/, and PHP names a class's file by where the link leads.
        $this->outside = (string) realpath(temporaryDirectory('packs-outside'));
        mkdir($this->project.'/vendor/acme');
        symlink($this->outside, $this->project.'/vendor/acme/iban');
        $directory = 'vendor/acme/iban/src';
        $class = ($this->declare)($directory, $parent);
        expect((new ReflectionClass($class))->getFileName())->toBe($this->outside.'/src/Declared.php');
    } else {
        $class = ($this->declare)($directory, $parent);
    }
    ($this->install)(['acme/iban' => ['p.yaml'], 'acme/other' => []]);
    ($this->write)('vendor/acme/iban/p.yaml', "pack: 1\nname: theirs\n$slot: { $class: $entry }");

    expect(app(PackLoader::class)->load(null))->extensions->toHaveCount(1)->diagnostics->toBe([]);
})->with([
    'a middleware' => ['middleware', Authenticate::class, '{ denied: 404 }'],
    'an exception' => ['errors', RuntimeException::class, '{ status: 409 }'],
    'a rule' => ['constraints', WordLimit::class, '{ schema: { format: iban } }'],
])->with(['vendor/acme/iban/src', 'vendor/acme/other/src', 'path-repository']);

/** A module is installed as a package is, from a path repository inside the application. */
it('takes a module in the application\'s folder for the application\'s', function (string $slot, string $parent, string $entry): void {
    mkdir($this->project.'/modules/auth', 0777, true);
    mkdir($this->project.'/vendor/app-modules');
    symlink('../../modules/auth', $this->project.'/vendor/app-modules/auth');
    $class = ($this->declare)('vendor/app-modules/auth/src', $parent);
    expect((new ReflectionClass($class))->getFileName())->toBe($this->project.'/modules/auth/src/Declared.php');
    $text = "pack: 1\nname: theirs\n$slot: { $class: $entry }";

    // To a stranger's pack it is the application's, and the module's own pack may describe it.
    ($this->install)(['acme/iban' => ['p.yaml'], 'app-modules/auth' => []]);
    ($this->write)('vendor/acme/iban/p.yaml', $text);
    expect(app(PackLoader::class)->load(null))->extensions->toHaveCount(0)
        ->diagnostics->toHaveCount(1)->diagnostics->{0}->code->toBe('pack.reserved');

    ($this->install)(['app-modules/auth' => ['p.yaml']]);
    ($this->write)('vendor/app-modules/auth/p.yaml', $text);
    expect(app(PackLoader::class)->load(null))->extensions->toHaveCount(1)->diagnostics->toBe([]);
})->with([
    'a middleware' => ['middleware', Authenticate::class, '{ denied: 404 }'],
    'an exception' => ['errors', RuntimeException::class, '{ status: 409 }'],
    'a rule' => ['constraints', WordLimit::class, '{ schema: { format: iban } }'],
]);

/** A demo application kept in the repository of a package it installs by path. */
it('knows an application that lives inside a package', function (): void {
    $ours = ($this->declare)('demo/app', Authenticate::class);
    $theirs = ($this->declare)('src', Authenticate::class);
    ($this->write)('demo/vendor/composer/installed.json', json_encode(['packages' => [['name' => 'acme/iban', 'install-path' => '../../..', 'extra' => ['docuccino' => ['packs' => 'p.yaml']]]]], JSON_THROW_ON_ERROR));
    ($this->write)('p.yaml', "pack: 1\nname: theirs\nmiddleware: { $ours: { denied: 404 }, $theirs: { denied: 404 } }");
    app()->bind(PackFiles::class, fn (): PackFiles => new PackFiles($this->project.'/demo', $this->project.'/demo/vendor'));

    $loaded = app(PackLoader::class)->load(null);

    expect(array_keys(app(RouteAuthentication::class)->packed))->toBe([$theirs])
        ->and(array_map(static fn ($d): string => $d->code, $loaded->diagnostics))->toBe(['pack.reserved']);
});

it('reports an unknown status alike on a warm build and a cold one', function (): void {
    $route = static fn (string $action) => app('router')->post('api/closed/'.$action, [TransferController::class, $action])->middleware(EnsureRole::class.':a');
    ($this->projectPack)('middleware: { '.EnsureRole::class.': { guest: '.AccountClosed::class.', denied: '.AccountClosed::class.' } }');
    $said = fn (): array => diagnosticRecords(diagnosticsCoded(($this->build)()->diagnostics, 'pack.status-unknown'));

    $route('store');
    fragmentCacheDir('packs');
    $first = $said();
    // One route is read from the cache now and the other is built.
    $route('other');
    $warm = $said();
    fragmentCacheDir('packs');

    expect($first)->toHaveCount(1)->and($warm)->toBe($first)->and($said())->toBe($first);
});

it('catches no framework exception with a package\'s entry for a broad class of its own', function (string $thrown): void {
    // An entry covers the classes below it, and QuotaExceeded is itself below RuntimeException, not above it.
    $entries = [QuotaExceeded::class => ['pack' => 'p', 'label' => 'p.yaml', 'project' => false, 'entry' => ['status' => 429]]];
    $exception = new ThrownException($thrown, null, [], ThrowConfidence::Certain, ThrowDisposition::Signal);

    expect((new PackErrors('p', $entries))->supports($exception, validationRulesContext()))->toBeFalse();
})->with([RuntimeException::class, Exception::class, HttpException::class, 'Illuminate\Auth\AuthenticationException', 'Illuminate\Validation\ValidationException', 'Illuminate\Database\Eloquent\ModelNotFoundException']);

it('answers a subclass from its nearest class, whichever pack that is in', function (): void {
    $this->throws = [[DailyQuotaExceeded::class, null]];
    ($this->install)(['acme/iban' => ['p.yaml']]);
    ($this->write)('vendor/acme/iban/p.yaml', "pack: 1\nname: theirs\nerrors: { ".PACK_NAMESPACE.'DailyQuotaExceeded: { status: 503 } }');
    ($this->projectPack)(PACK_QUOTA);

    $result = ($this->build)();

    expect(($this->answer)($result, '503'))->toBe(['description' => 'Service Unavailable'])
        ->and(($this->answer)($result, '429'))->toBeNull();
});

it('gives way to the status the code answers with', function (): void {
    $this->throws = [[QuotaExceeded::class, 402]];
    ($this->projectPack)(PACK_QUOTA);
    $result = ($this->build)();

    expect(($this->answer)($result, '402'))->not->toBeNull()
        ->and(($this->answer)($result, '429'))->toBeNull()
        ->and(($this->packCodes)($result))->toBe(['pack.status-differs']);
});

it('gives way to a mapper written for the exception', function (): void {
    $this->throws = [[QuotaExceeded::class, null]];
    ($this->projectPack)(PACK_QUOTA);
    Docuccino::extend(new class implements ExceptionToResponse
    {
        public function supports(ThrownException $exception, RouteContext $context): bool
        {
            return $exception->exceptionFqcn === QuotaExceeded::class;
        }

        public function toResponse(ThrownException $exception, RouteContext $context, ComponentRegistry $components): ResponseDraft
        {
            $draft = new ResponseDraft('418');
            $draft->setDescription('From the mapper.', Contribution::integration('mapper'));

            return $draft;
        }

        public function producer(): string
        {
            return 'integration:mapper';
        }
    });

    $result = ($this->build)();

    expect(($this->answer)($result, '418'))->not->toBeNull()->and(($this->answer)($result, '429'))->toBeNull();
});

it('publishes no body of a package\'s where the application renders the exception itself', function (bool $project, bool $hasBody): void {
    $entries = [QuotaExceeded::class => ['pack' => 'p', 'label' => 'p.yaml', 'project' => $project, 'entry' => ['status' => 429, 'schema' => ['type' => 'object']]]];
    $context = validationRulesContext();
    AppRenderedErrors::record($context, QuotaExceeded::class, 'handler');

    $thrown = new ThrownException(QuotaExceeded::class, null, [], ThrowConfidence::Certain, ThrowDisposition::Signal);
    $frozen = (new PackErrors('p', $entries))->toResponse($thrown, $context, $context->components)?->freeze()->toArray();

    expect($frozen['description'])->toBe('Too Many Requests')->and(isset($frozen['content']))->toBe($hasBody);
})->with(['a package\'s pack' => [false, false], 'the project\'s pack' => [true, true]]);

it('has nothing to say about an exception no pack names', function (): void {
    $context = validationRulesContext();
    $thrown = new ThrownException('App\\Elsewhere', null, [], ThrowConfidence::Certain, ThrowDisposition::Signal);
    $errors = new PackErrors('p', []);

    expect($errors->supports($thrown, $context))->toBeFalse()->and($errors->toResponse($thrown, $context, $context->components))->toBeNull();
});

/** Paths: what a project or a package may name, and what is refused. */
it('reads no pack outside the project or the package that names it', function (mixed $listed, string $code): void {
    ($this->write)('../'.basename($this->project).'-outside.yaml', "pack: 1\nname: a\n".PACK_ACCOUNT);
    symlink($this->project.'-outside.yaml', $this->project.'/link.yaml');
    mkdir($this->project.'/directory.yaml');
    setBuild('packs', [$listed]);

    try {
        $result = ($this->build)();
    } finally {
        unlink($this->project.'-outside.yaml');
    }

    expect(($this->packCodes)($result))->toBe([$code])->and($result->packs)->toBe([]);
    foreach (diagnosticsCoded($result->diagnostics, $code) as $diagnostic) {
        expect($diagnostic->message)->not->toContain($this->project);
    }
})->with([
    'a parent directory' => ['../../secret.yaml', 'pack.escapes-root'],
    'a link leading out' => ['link.yaml', 'pack.escapes-root'],
    'an absolute path, read below the project' => ['/etc/hosts', 'pack.missing'],
    'a URL' => ['https://example.com/pack.yaml', 'pack.missing'],
    'a stream' => ['php://stdin', 'pack.missing'],
    'a directory' => ['directory.yaml', 'pack.missing'],
    'nothing there' => ['docs/gone.yaml', 'pack.missing'],
    'no text' => [12, 'pack.missing'],
    'an empty text' => ['', 'pack.missing'],
]);

it('holds a package to its own directory', function (): void {
    ($this->install)(['acme/iban' => ['../../../docs/mine.yaml']]);
    ($this->write)('docs/mine.yaml', "pack: 1\nname: a\n".PACK_ACCOUNT);

    $result = ($this->build)();

    expect(($this->packCodes)($result))->toBe(['pack.escapes-root'])->and($result->packs)->toBe([]);
});

it('reads an installation with no readable list of packages as one with none', function (string $installed): void {
    ($this->write)('vendor/composer/installed.json', $installed);

    expect((new PackFiles($this->project, $this->project.'/vendor'))->find(null))->toBe([[], []])
        ->and((new PackFiles($this->project, null))->find(null))->toBe([[], []]);
})->with(['{"packs"', '"packs"', '{"packages": "packs"}', '{"packages": [1, {"name": "packs", "extra": {"docuccino": {"packs": []}}}], "packs": 1}']);

it('names where the listed packs are for a watch session', function (): void {
    $files = new PackFiles($this->project, null);

    expect($files->listedPaths(['docs/a.yaml', '../out.yaml', 3, '']))->toBe([$this->project.'/docs/a.yaml'])
        ->and($files->listedPaths(null))->toBe([]);
});

/** The cache: whatever changed about the packs, a warm build says what a cold one says. */
it('builds warm what it builds cold when packs change', function (Closure $before, Closure $after): void {
    $this->throws = [[QuotaExceeded::class, null]];
    $records = static fn (GenerationResult $result): array => [(new UirEmitter)->emit($result->document), diagnosticRecords($result->diagnostics)];

    fragmentCacheDir('packs');
    $before->call($this);
    $first = ($this->build)();

    $after->call($this);
    $warm = ($this->build)();

    fragmentCacheDir('packs');
    $cold = ($this->build)();

    expect($records($warm))->toBe($records($cold))
        ->and($records($warm)[0])->not->toBe($records($first)[0]);

    // And with nothing changed, nothing is analysed again.
    $engine = ($this->engine)();
    expect($records(($this->build)($engine)))->toBe($records($cold))->and($engine->analyzeCount)->toBe(0);
})->with([
    'a pack added' => [fn () => null, fn () => ($this->projectPack)(PACK_ACCOUNT)],
    'a pack removed' => [fn () => ($this->projectPack)(PACK_ACCOUNT), fn () => setBuild('packs', [])],
    'a limit edited' => [fn () => ($this->projectPack)(PACK_ACCOUNT), fn () => ($this->projectPack)(str_replace('34', '30', PACK_ACCOUNT))],
    'a class that is the application\'s now' => [
        function (): void {
            $this->other ??= ($this->declare)('vendor/acme/iban/src', RuntimeException::class);
            ($this->install)(['acme/iban' => ['p.yaml']]);
            ($this->write)('vendor/acme/iban/p.yaml', "pack: 1\nname: theirs\nerrors: { ".QuotaExceeded::class.": { status: 429 }, {$this->other}: { status: 409 } }");
        },
        fn () => ($this->install)(['acme/iban' => ['p.yaml']], fixtures: false),
    ],
    'a rule that is the application\'s now' => [
        function (): void {
            $this->other ??= ($this->declare)('vendor/acme/iban/src', WordLimit::class);
            ($this->install)(['acme/iban' => ['p.yaml']]);
            ($this->write)('vendor/acme/iban/p.yaml', "pack: 1\nname: theirs\nconstraints: { ".AccountNumber::class.": { schema: { format: iban } }, {$this->other}: { schema: { format: iban } } }");
        },
        fn () => ($this->install)(['acme/iban' => ['p.yaml']], fixtures: false),
    ],
    'a middleware that is the application\'s now' => [
        function (): void {
            $this->other ??= ($this->declare)('vendor/acme/iban/src', Authenticate::class);
            app('router')->post('api/transfers/store', [TransferController::class, 'store'])->middleware(EnsureRole::class);
            ($this->install)(['acme/iban' => ['p.yaml']]);
            ($this->write)('vendor/acme/iban/p.yaml', "pack: 1\nname: theirs\nmiddleware: { ".EnsureRole::class.": { denied: 410 }, {$this->other}: { denied: 409 } }");
        },
        fn () => ($this->install)(['acme/iban' => ['p.yaml']], fixtures: false),
    ],
    'an error edited' => [fn () => ($this->projectPack)(PACK_QUOTA), fn () => ($this->projectPack)(str_replace('429', '503', PACK_QUOTA))],
    'an entry that stops applying' => [
        fn () => ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'AccountNumber: { schema: { maxLength: 5 } } }'),
        fn () => ($this->projectPack)('constraints: { '.PACK_NAMESPACE.'AccountNumber: { schema: { maxLength: { $arg: gone } } } }'),
    ],
    'the version it is for installed' => [
        fn () => ($this->projectPack)("when: { package: acme/iban, from: '2.0' }\n".PACK_ACCOUNT),
        function (): void {
            $this->installed = ['acme/iban' => '2.1.0.0'];
        },
    ],
]);

it('leaves a build with no packs alone', function (): void {
    $loaded = app(PackLoader::class)->load(null);

    expect($loaded->extensions)->toBe([])->and($loaded->diagnostics)->toBe([])->and($loaded->statuses)->toBe([]);
});

it('prints the packs a run applied and skipped', function (string $command): void {
    setBuild('packs', ['docs/a.yaml', 'docs/b.yaml']);
    ($this->write)('docs/a.yaml', "pack: 1\nname: a\n".PACK_ACCOUNT);
    ($this->write)('docs/b.yaml', "pack: 1\nname: b\nwhen: { package: acme/iban }\n");
    app()->instance(TypeEngine::class, ($this->engine)());

    $this->artisan($command)
        ->expectsOutputToContain('default: applied pack a (docs/a.yaml).')
        ->expectsOutputToContain('default: skipped pack b (docs/b.yaml): acme/iban is not installed.');
})->with(['docuccino:validate']);
