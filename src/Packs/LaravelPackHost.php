<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Packs;

use Closure;
use Docuccino\Attributes\RuleSchema;
use Docuccino\Core\Extensions\Contracts\RuleTransformer;
use Docuccino\Core\Packs\PackFile;
use Docuccino\Core\Packs\PackHost;
use Docuccino\Laravel\Integrations\Validation\UnreadRule;
use Docuccino\Laravel\Integrations\Validation\ValidationIntegration;
use Docuccino\Laravel\Registry\IntegrationDescriptor;
use Docuccino\Laravel\Registry\IntegrationToggles;
use ReflectionClass;
use ReflectionParameter;
use Throwable;

/**
 * Answers for the names in a pack from the application's own classes. Classes are loaded, never built.
 *
 * @internal
 */
final readonly class LaravelPackHost implements PackHost
{
    /**
     * @param  Closure(string): ?string  $installedVersion
     * @param  Closure(string, string): bool  $isPackageFile  asked of a class's file and the pack's
     */
    public function __construct(private Closure $installedVersion, private Closure $isPackageFile) {}

    public function installedVersion(string $package): ?string
    {
        return ($this->installedVersion)($package);
    }

    /** `Validator::extend()` cannot replace a rule of Laravel's, so a pack naming one is mistaken. */
    public function definesRule(string $rule): bool
    {
        /** @var list<string>|null $names */
        static $names = null;
        $names ??= array_merge(...array_map(
            static fn (RuleTransformer $transformer): array => $transformer->handledRuleNames(),
            ValidationIntegration::transformers(),
        ));

        return in_array($rule, $names, true) || stripos($rule, 'Illuminate\\Validation\\') === 0;
    }

    /** A class of the application, of Laravel, of the Symfony parts it is made of, of PHP itself, or a middleware an integration describes, enabled or not. */
    public function reserves(string $class, PackFile $pack): bool
    {
        return preg_match('/^(Illuminate|Laravel|Symfony)\\\\/i', $class) === 1
            || ((class_exists($class) || interface_exists($class)) && ! ($this->isPackageFile)((string) (new ReflectionClass($class))->getFileName(), $pack->path))
            || array_filter(IntegrationToggles::descriptors(), static fn (IntegrationDescriptor $integration): bool => isset($integration->authenticators()[$class])) !== [];
    }

    /** PHP finds a class in any case once it is loaded, or where the file system does, so the declaration answers. */
    public function definesClass(string $class): bool
    {
        return class_exists($class) && (new ReflectionClass($class))->getName() === $class;
    }

    public function unusableRule(string $class): ?string
    {
        if (class_exists($class) && (new ReflectionClass($class))->getAttributes(RuleSchema::class) !== []) {
            return 'its #[RuleSchema] attribute already says what it accepts';
        }

        return UnreadRule::objectNarrows($class) ? null : 'it is no rule that only checks a value: it stands for other rules, which are read where it is used';
    }

    public function unusableError(string $class): ?string
    {
        return is_a($class, Throwable::class, true) ? null : 'it is no exception';
    }

    public function parameters(string $class): array
    {
        $constructor = class_exists($class) ? (new ReflectionClass($class))->getConstructor() : null;

        return array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), $constructor?->getParameters() ?? []);
    }
}
