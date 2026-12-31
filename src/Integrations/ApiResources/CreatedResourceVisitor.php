<?php

declare(strict_types=1);

namespace Docuccino\Laravel\Integrations\ApiResources;

use Docuccino\Core\Inference\ArgumentSlots;
use Docuccino\Core\Inference\DType\ClassT;
use Docuccino\Core\Inference\DType\DType;
use Docuccino\Core\Inference\DType\IntersectionT;
use Docuccino\Core\Inference\DType\UnionT;
use Docuccino\Core\Inference\DType\UnknownT;
use Docuccino\Core\Inference\FollowsReturnType;
use Docuccino\Core\Inference\LocalWrites;
use Docuccino\Core\Inference\TraceVisitor;
use Docuccino\Core\Inference\TypeScope;
use Docuccino\Laravel\Integrations\Eloquent\EloquentModelReflector;
use Docuccino\Laravel\Support\FrameworkClasses;
use PhpParser\Node;
use PhpParser\NodeFinder;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionParameter;
use Throwable;

/**
 * Whether the model an action answers with is one it just stored, which is what Laravel sends 201 for.
 * Certain only where all an action returns, or each arm of it, is a plain form: a resource made there around
 * `create()`, around the variable that is assigned to once, or around `new` followed by `save()`, with no
 * condition on the way and nothing that could put another model in the variable. Everything else is a
 * question of whether the code the walk reaches stores a model of that class at all; which one it is, is
 * not followed.
 */
final class CreatedResourceVisitor implements FollowsReturnType, TraceVisitor
{
    private const MODEL = 'Illuminate\\Database\\Eloquent\\Model';

    private const QUERIES = ['Illuminate\\Contracts\\Database\\Eloquent\\Builder', 'Illuminate\\Database\\Eloquent\\Relations\\Relation'];

    private const CREATES = ['create', 'createquietly', 'forcecreate', 'forcecreatequietly'];

    private const MAY_CREATE = ['firstorcreate', 'updateorcreate', 'createorfirst', 'incrementorcreate', 'createorrestore', 'restoreorcreate', 'createone'];

    private const MAKES = ['make', 'makeone', 'newinstance', 'newmodelinstance', 'replicate', 'replicatequietly', 'firstornew', 'findornew'];

    private const SAVES = ['save', 'savequietly', 'saveorfail', 'savemany', 'savemanyquietly', 'push', 'pushquietly'];

    /** What hands back the model it is called on. */
    private const FLUENT = ['fill', 'forcefill', 'load', 'loadmissing', 'loadcount'];

    /** What hands back the resource it is called on, or the response made of it. */
    private const DRESSING = ['additional', 'response', 'toresponse', 'header', 'withheaders', 'cookie', 'withcookie'];

    /** @var array<string, list<list<string>>> resource or model → the models each value it is answered with may be */
    private array $answers = [];

    /** @var array<string, array{string, ?Node\Expr}> each resource made in the action, by where it is written: its class, and what it is around */
    private array $built = [];

    /** @var list<Node\Arg> what is handed to a call that may put something else in it */
    private array $replaced = [];

    /** @var list<array{Node\Expr, list<string>}> what the action itself returns, with the classes that may be */
    private array $returns = [];

    /** @var list<string> the models something may have stored */
    private array $stored = [];

    /** @var list<string> the models handed over by code the walk cannot enter */
    private array $unread = [];

    /** @var array<string, true> each call to a `create()` of the framework's, by where it ends */
    private array $creates = [];

    /** @var list<string> the declarations that say what is not entered */
    private array $abstract = [];

    private bool $saves = false;

    private bool $flagged = false;

    private bool $broken = false;

    /**
     * @param  array<Node>  $body  the action's own statements
     * @param  ?string  $file  where they are written
     * @param  list<string>  $made  the models made without being stored: at first those the container hands the action
     */
    public function __construct(private readonly array $body, private readonly ?string $file, private array $made = []) {}

    public function enterNode(Node $node, TypeScope $scope): bool
    {
        try {
            $this->entered($node, $scope);
        } catch (Throwable) {
            // A class PHP cannot load: the rest of the walk still counts, and nothing is certain.
            $this->broken = true;
        }

        return $node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall;
    }

    private function entered(Node $node, TypeScope $scope): void
    {
        if ($node instanceof Node\Expr\CallLike && ! $node->isFirstClassCallable() && $scope->location($node)->file === $this->file && self::mayReplace($node, $scope)) {
            array_push($this->replaced, ...$node->getArgs());
        }
        if ($node instanceof Node\Stmt\Return_ && $node->expr !== null) {
            $type = $scope->typeOf($node->expr);
            foreach (self::models($type) as $model) {
                $this->answered($model, $node->expr, $scope);
            }
            if ($scope->location($node)->file === $this->file) {
                $this->returns[] = [$node->expr, self::classes(FrameworkClasses::selfRendered($type))];
            }
        } elseif ($node instanceof Node\Expr\New_) {
            foreach ($node->class instanceof Node\Name ? [$node->class->toString()] : self::classes($scope->typeOf($node)) as $class) {
                if (ResourceReflector::isResource($class)) {
                    $this->answered($class, ArgumentSlots::of($node->getArgs(), ['resource'])->at(0), $scope, $node);
                }
                array_push($this->made, ...(EloquentModelReflector::isModel($class) ? [$class] : self::models($scope->typeOf($node))));
            }
        } elseif ($node instanceof Node\Expr\Assign && $node->var instanceof Node\Expr\PropertyFetch && $node->var->name instanceof Node\Identifier) {
            $this->flagged = $this->flagged || in_array($node->var->name->toString(), ['wasRecentlyCreated', 'exists'], true);
        } elseif (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall || $node instanceof Node\Expr\FuncCall) && ! $node->isFirstClassCallable()) {
            $this->called($node, $scope);
        }
    }

    /** A service in a module of its own is as much the application's as one under `app/`. */
    public function followsReturnType(DType $type): bool
    {
        return self::models($type) !== [];
    }

    /** Whether everything returned where the resource or model may be is certainly around one just stored. */
    public function certain(string $answer): bool
    {
        $returned = [];
        foreach ($this->returns as [$value, $classes]) {
            $arms = self::arms($value);
            if (in_array($answer, $classes, true) || array_filter($arms, fn (Node\Expr $arm): bool => ($this->madeAt($arm)[0] ?? null) === $answer) !== []) {
                array_push($returned, ...$arms);
            }
        }

        return $returned !== [] && ! $this->flagged && ! $this->broken && array_filter($returned, function (Node\Expr $arm): bool {
            $made = $this->madeAt($arm);
            $model = $made === null ? $arm : $made[1];

            return $model === null || ! $this->isPlain($model);
        }) === [];
    }

    /** Whether one of them may be: something stores a model of its class, or, for a request that `$writes`, may. */
    public function possible(string $answer, bool $writes): bool
    {
        $stored = [...$this->stored, ...($this->saves ? $this->made : []), ...($writes ? $this->unread : [])];
        foreach ($this->answers[$answer] ?? [[self::MODEL]] as $models) {
            foreach ($models as $model) {
                if ($this->flagged || array_filter($stored, static fn (string $other): bool => is_a($other, $model, true) || is_a($model, $other, true)) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> every class whose declaration the answer rests on */
    public function consulted(): array
    {
        return array_values(array_unique([...$this->stored, ...$this->made, ...$this->unread, ...$this->abstract]));
    }

    /** @return ?array{string, ?Node\Expr} */
    private function madeAt(Node\Expr $value): ?array
    {
        $value = self::receiver($value, self::DRESSING);

        return $this->built[$value->getStartFilePos().'-'.$value->getEndFilePos()] ?? null;
    }

    /** @return list<Node\Expr> what the expression may come to; an arm that throws comes to nothing */
    private static function arms(Node\Expr $value): array
    {
        return match (true) {
            $value instanceof Node\Expr\Ternary => [...self::arms($value->if ?? $value->cond), ...self::arms($value->else)],
            $value instanceof Node\Expr\BinaryOp\Coalesce => [...self::arms($value->left), ...self::arms($value->right)],
            $value instanceof Node\Expr\Match_ => array_merge(...array_map(static fn (Node\MatchArm $arm): array => self::arms($arm->body), array_values($value->arms))),
            $value instanceof Node\Expr\Throw_ => [],
            default => [$value],
        };
    }

    /** Whether a call takes something by reference, or can't be found to tell. */
    private static function mayReplace(Node\Expr\CallLike $call, TypeScope $scope): bool
    {
        $named = $call instanceof Node\Expr\New_ ? new Node\Identifier('__construct') : ($call->name ?? null);
        $name = $named instanceof Node\Name || $named instanceof Node\Identifier ? $named->toString() : '';
        $on = (string) self::calledOn($call, $scope);
        $callee = match (true) {
            $call instanceof Node\Expr\FuncCall => function_exists($name) ? new ReflectionFunction($name) : null,
            default => method_exists($on, $name) ? new ReflectionMethod($on, $name) : null,
        };

        // A facade's `__callStatic()` takes values.
        return $callee === null ? ! $call instanceof Node\Expr\StaticCall || $name === '' || ! class_exists($on)
            : array_filter($callee->getParameters(), static fn (ReflectionParameter $parameter): bool => $parameter->isPassedByReference()) !== [];
    }

    private static function calledOn(Node\Expr\CallLike $call, TypeScope $scope): ?string
    {
        return match (true) {
            $call instanceof Node\Expr\StaticCall, $call instanceof Node\Expr\New_ => $call->class instanceof Node\Name ? $call->class->toString() : null,
            $call instanceof Node\Expr\MethodCall, $call instanceof Node\Expr\NullsafeMethodCall => ($type = $scope->typeOf($call->var)) instanceof ClassT ? $type->fqcn : null,
            default => null,
        };
    }

    /** @param  ?Node\Expr  $made  the resource, where it is certainly made around the value */
    private function answered(string $answer, ?Node\Expr $value, TypeScope $scope, ?Node\Expr $made = null): void
    {
        if ($made !== null && $scope->location($made)->file === $this->file) {
            $this->built[$made->getStartFilePos().'-'.$made->getEndFilePos()] = [$answer, $value];
        }
        if ($value !== null) {
            $type = $scope->typeOf($value);
            $this->answers[$answer][] = $type instanceof UnknownT ? [self::MODEL] : self::models($type);
        }
    }

    private function called(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall|Node\Expr\FuncCall $call, TypeScope $scope): void
    {
        $name = $call->name instanceof Node\Identifier ? $call->name->toLowerString() : '';
        $on = self::calledOn($call, $scope);
        $given = self::models($scope->typeOf($call));
        // Where nothing declares it, `__callStatic()` hands it to the query.
        $isFrameworks = str_starts_with(($on === null ? null : ResourceReflector::declaringClass($on, $name)) ?? 'Illuminate\\', 'Illuminate\\');

        if ($name === 'toresource' && $on !== null && ! $call instanceof Node\Expr\FuncCall && ! $call instanceof Node\Expr\StaticCall) {
            $resource = $scope->typeOf($call);
            $this->answered($resource instanceof ClassT ? $resource->fqcn : '', $call->var, $scope, $isFrameworks ? $call : null);
        } elseif ($name === 'make' && $on !== null && ResourceReflector::isResource($on)) {
            $this->answered($on, ArgumentSlots::of($call->getArgs(), ['resource'])->at(0), $scope, $isFrameworks ? $call : null);
        } elseif (in_array($name, [...self::CREATES, ...self::MAY_CREATE], true)) {
            $isModel = $on !== null && EloquentModelReflector::isModel($on);
            $queries = $isModel || ($on !== null && array_filter(self::QUERIES, static fn (string $query): bool => is_a($on, $query, true)) !== []);
            array_push($this->stored, ...($isModel ? [$on] : ($queries && $given === [] ? [self::MODEL] : $given)));
            if ($queries && $isFrameworks && in_array($name, self::CREATES, true) && ! $call instanceof Node\Expr\NullsafeMethodCall) {
                $this->creates[$scope->location($call)->file.':'.$call->getEndFilePos()] = true;
            }
        } elseif (in_array($name, self::MAKES, true)) {
            array_push($this->made, ...$given);
        } elseif (($call instanceof Node\Expr\FuncCall && ! self::isLibrarys($call)) || ($on !== null && ! $isFrameworks && (new ReflectionMethod($on, $name))->isAbstract())) {
            array_push($this->unread, ...$given);
            array_push($this->abstract, ...($on === null ? [] : [$on]));
        }
        $this->saves = $this->saves || in_array($name, self::SAVES, true);
    }

    private function isPlain(Node\Expr $value): bool
    {
        $value = self::receiver($value);
        if (! $value instanceof Node\Expr\Variable) {
            return $this->isCreate($value);
        }

        $name = $value->name;
        $writes = (new NodeFinder)->find($this->body, static fn (Node $node): bool => LocalWrites::retiresEveryLocal($node)
            || (LocalWrites::assignment($node)[0] ?? null) === $name || in_array($name, LocalWrites::retires($node), true)
            || ($node instanceof Node\ClosureUse && $node->byRef && $node->var->name === $name)
            || ($node instanceof Node\ArrayItem && $node->byRef && $node->value instanceof Node\Expr\Variable && $node->value->name === $name)
            || ($node instanceof Node\Param && $node->var instanceof Node\Expr\Variable && $node->var->name === $name));
        $ran = array_map(static fn (Node $statement): ?Node => $statement instanceof Node\Stmt\Expression ? $statement->expr : null, self::ranBefore($this->body, $value));
        $write = $writes[0] ?? null;
        if (array_filter($this->replaced, static fn (Node\Arg $given): bool => $given->value instanceof Node\Expr\Variable && $given->value->name === $name) !== []
            || count($writes) !== 1 || ! $write instanceof Node\Expr\Assign || ! in_array($write, $ran, true)) {
            return false;
        }
        if (! $write->expr instanceof Node\Expr\New_) {
            return $this->isCreate($write->expr);
        }

        return $write->expr->class instanceof Node\Name && EloquentModelReflector::isModel($write->expr->class->toString())
            && array_filter($ran, static fn (?Node $call): bool => $call instanceof Node\Expr\MethodCall
                && $call->name instanceof Node\Identifier && in_array($call->name->toLowerString(), self::SAVES, true)
                && ($saved = self::receiver($call->var)) instanceof Node\Expr\Variable && $saved->name === $name) !== [];
    }

    private function isCreate(Node\Expr $value): bool
    {
        return ($value instanceof Node\Expr\MethodCall || $value instanceof Node\Expr\StaticCall) && isset($this->creates[$this->file.':'.$value->getEndFilePos()]);
    }

    /**
     * `$ticket` in `$ticket->fill([…])->load('customer')`.
     *
     * @param  list<string>  $fluent
     */
    private static function receiver(Node\Expr $value, array $fluent = self::FLUENT): Node\Expr
    {
        while ($value instanceof Node\Expr\MethodCall && $value->name instanceof Node\Identifier && in_array($value->name->toLowerString(), $fluent, true)) {
            $value = $value->var;
        }

        return $value;
    }

    /**
     * The statements that have certainly run once `$at` is reached: those before it in its own block and in
     * each block around that.
     *
     * @param  array<Node>  $statements
     * @return list<Node>
     */
    private static function ranBefore(array $statements, Node $at): array
    {
        $ran = [];
        foreach ($statements as $statement) {
            if ($statement->getEndFilePos() < $at->getStartFilePos()) {
                $ran[] = $statement;

                continue;
            }
            $block = (new NodeFinder)->findFirst($statement, static fn (Node $node): bool => ($inner = self::block($node)) !== []
                && $inner[0]->getStartFilePos() <= $at->getStartFilePos() && $inner[count($inner) - 1]->getEndFilePos() >= $at->getEndFilePos());

            return $block === null ? $ran : [...$ran, ...self::ranBefore(self::block($block), $at)];
        }

        return $ran;
    }

    /** @return list<Node> */
    private static function block(Node $node): array
    {
        $statements = $node->stmts ?? null;

        return is_array($statements) ? array_values(array_filter($statements, static fn (mixed $statement): bool => $statement instanceof Node)) : [];
    }

    /** A function the walk does not enter and that is no application's: `tap()`, `value()`. */
    private static function isLibrarys(Node\Expr\FuncCall $call): bool
    {
        $name = $call->name instanceof Node\Name ? $call->name->toString() : '';
        $file = function_exists($name) ? (new ReflectionFunction($name))->getFileName() : '';

        return $name !== '' && ($file === false || str_contains(str_replace('\\', '/', $file), '/vendor/'));
    }

    /** @return list<string> the models a value of the type may be */
    private static function models(DType $type): array
    {
        return array_values(array_filter(self::classes($type), static fn (string $class): bool => is_a($class, self::MODEL, true)));
    }

    /** @return list<string> */
    private static function classes(?DType $type): array
    {
        return match (true) {
            $type instanceof ClassT => [$type->fqcn],
            $type instanceof UnionT, $type instanceof IntersectionT => array_merge(...array_map(self::classes(...), $type->members)),
            default => [],
        };
    }
}
