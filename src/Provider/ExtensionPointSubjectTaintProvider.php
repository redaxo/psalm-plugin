<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin\Provider;

use Override;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ClosureUse;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\CodeLocation;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\StatementsSource;
use Psalm\Type;
use Psalm\Type\TaintKind;
use Throwable;

use function array_filter;
use function array_key_exists;
use function array_values;
use function count;
use function explode;
use function in_array;
use function is_string;
use function strtolower;

/**
 * The subject returned by `rex_extension::registerPoint()` (REDAXO 5) and `Extension::dispatch()` (REDAXO 6) is held by
 * a property of the extension point, which shares its taints among all extension points. For a call creating the
 * extension point in its argument, the call returns the taints of the subject given to that constructor instead.
 */
final class ExtensionPointSubjectTaintProvider implements BeforeExpressionAnalysisInterface, AfterExpressionAnalysisInterface, RemoveCallTaintsInterface
{
    /** The dispatching methods (lowercase) and the base classes of their extension points */
    private const DISPATCHERS = [
        'rex_extension::registerpoint' => 'rex_extension_point',
        'redaxo\core\extensionpoint\extension::dispatch' => 'Redaxo\Core\ExtensionPoint\ExtensionPoint',
    ];

    /** @var array<string, Expr|null> subject arguments (null if none is given) by the location of their call */
    private static array $calls = [];

    /**
     * The constructor parameters of extension point classes passed on as subject, by lowercase class name.
     *
     * @var array<string, array{int, string, bool}|false|null>
     */
    private static array $subjectParams = [];

    #[Override]
    public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
    {
        $call = $event->getExpr();
        if (!$call instanceof StaticCall) {
            return null;
        }

        $source = $event->getStatementsSource();
        $subject = self::getSubjectArgument($event->getCodebase(), $source, $call);
        if (false !== $subject) {
            self::$calls[self::getKey($source, $call)] = $subject;
        }

        return null;
    }

    #[Override]
    public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
    {
        if (null !== $event->getArgumentOffset() || !isset(self::DISPATCHERS[strtolower($event->getFunctionId())])) {
            return 0;
        }

        return array_key_exists($event->getCodeLocation()->getHash(), self::$calls) ? TaintKind::ALL_INPUT : 0;
    }

    #[Override]
    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): ?bool
    {
        $call = $event->getExpr();
        if (!$call instanceof StaticCall) {
            return null;
        }

        $source = $event->getStatementsSource();
        $key = self::getKey($source, $call);
        if (!array_key_exists($key, self::$calls)) {
            return null;
        }
        $subject = self::$calls[$key];
        unset(self::$calls[$key]);
        if (null === $subject) {
            return null;
        }

        $codebase = $event->getCodebase();
        $nodeTypes = $source->getNodeTypeProvider();
        $subjectType = $nodeTypes->getType($subject);
        $callType = $nodeTypes->getType($call);
        if (null === $subjectType || null === $callType || !$codebase->tracksTaintFlow($source)) {
            return null;
        }

        $location = new CodeLocation($source, $call);
        $node = $codebase->getTaintNode($source, 'extension point subject', $location, $subjectType);
        $nodeTypes->setType($call, $callType->addParentNodes([$node]));

        return null;
    }

    private static function getKey(StatementsSource $source, StaticCall $call): string
    {
        return (new CodeLocation($source, $call))->getHash();
    }

    /**
     * The subject given to the constructor of the extension point in a call like
     * `rex_extension::registerPoint(new ...(...))` or `rex_extension::registerPoint($ep = new ...(...))`, null if none is
     * given, false for other expressions.
     */
    private static function getSubjectArgument(Codebase $codebase, StatementsSource $source, StaticCall $call): Expr|false|null
    {
        if (!$call->class instanceof Name || !$call->name instanceof Identifier) {
            return false;
        }

        $dispatcher = self::resolveName($source, $call->class);
        $baseClass = null === $dispatcher ? null : self::DISPATCHERS[strtolower($dispatcher . '::' . $call->name->toString())] ?? null;
        if (null === $baseClass) {
            return false;
        }

        $new = $call->getArgs()[0]->value ?? null;
        if ($new instanceof Assign) {
            $new = $new->expr;
        }
        if (!$new instanceof New_ || !$new->class instanceof Name) {
            return false;
        }

        $class = self::resolveName($source, $new->class);
        if (null === $class || strtolower($class) !== strtolower($baseClass) && !$codebase->classExtends($class, $baseClass)) {
            return false;
        }

        $param = self::getSubjectParam($codebase, $class, $baseClass);
        if (!$param) {
            return $param;
        }

        $arg = self::getArgument($new->getArgs(), $param[0], $param[1]);
        if (false === $arg) {
            return false;
        }
        if (null === $arg) {
            return $param[2] ? null : false;
        }

        return $arg;
    }

    /**
     * The offset and the name of the constructor parameter passed on as subject, and whether its default value is
     * free of taints; null if the constructor passes on no subject, false if that is not known.
     *
     * @return array{int, string, bool}|false|null
     */
    private static function getSubjectParam(Codebase $codebase, string $class, string $baseClass): array|false|null
    {
        $key = strtolower($class);
        if (!array_key_exists($key, self::$subjectParams)) {
            self::$subjectParams[$key] = false;
            try {
                self::$subjectParams[$key] = self::resolveSubjectParam($codebase, $class, $baseClass);
            } catch (Throwable) {
            }
        }

        return self::$subjectParams[$key];
    }

    /** @return array{int, string, bool}|false|null */
    private static function resolveSubjectParam(Codebase $codebase, string $class, string $baseClass): array|false|null
    {
        $declaringId = $codebase->getDeclaringMethodId($class . '::__construct');
        if (null === $declaringId) {
            return false;
        }

        $declaringClass = explode('::', $declaringId)[0];
        if (strtolower($declaringClass) === strtolower($baseClass)) {
            foreach ($codebase->getMethodParams($declaringId) as $offset => $param) {
                if ('subject' === $param->name) {
                    return [$offset, $param->name, true];
                }
            }

            return false;
        }

        /** @psalm-suppress InternalMethod */
        $storage = $codebase->classlike_storage_provider->get($declaringClass);
        if (null === $storage->parent_class || null === $storage->location) {
            return false;
        }

        $constructor = self::findConstructor($codebase, $storage->location->file_path, $storage->name);
        if (null === $constructor) {
            return false;
        }

        $parentParam = self::getSubjectParam($codebase, $storage->parent_class, $baseClass);
        if (!$parentParam) {
            return $parentParam;
        }

        $finder = new NodeFinder();
        $parentCalls = $finder->find((array) $constructor->stmts, static fn (Node $node): bool => $node instanceof StaticCall
            && $node->class instanceof Name && 'parent' === $node->class->toLowerString()
            && $node->name instanceof Identifier && '__construct' === $node->name->toLowerString());
        if (1 !== count($parentCalls) || !$parentCalls[0] instanceof StaticCall) {
            return false;
        }

        $arg = self::getArgument($parentCalls[0]->getArgs(), $parentParam[0], $parentParam[1]);
        if (false === $arg) {
            return false;
        }
        if (null === $arg) {
            return $parentParam[2] ? null : false;
        }
        if (self::isLiteral($arg)) {
            return null;
        }
        if (!$arg instanceof Variable || !is_string($arg->name) || self::isPossiblyChanged($constructor, $parentCalls[0], $arg->name)) {
            return false;
        }

        foreach (array_values($constructor->params) as $offset => $param) {
            if ($param->var instanceof Variable && $param->var->name === $arg->name) {
                return $param->variadic ? false : [$offset, $arg->name, self::hasLiteralDefault($param)];
            }
        }

        return false;
    }

    private static function findConstructor(Codebase $codebase, string $filePath, string $class): ?ClassMethod
    {
        $parts = explode('\\', $class);
        $shortName = strtolower($parts[count($parts) - 1]);

        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($codebase->getStatementsForFile($filePath), Class_::class) as $node) {
            if (null !== $node->name && $shortName === $node->name->toLowerString()) {
                return $node->getMethod('__construct');
            }
        }

        return null;
    }

    /**
     * Whether the variable may be changed in the constructor. Arguments of other calls count as well, as they could be
     * passed by reference.
     */
    private static function isPossiblyChanged(ClassMethod $constructor, StaticCall $parentCall, string $name): bool
    {
        $finder = new NodeFinder();
        $isVariable = static fn (Node $node): bool => $node instanceof Variable && $node->name === $name;

        return null !== $finder->findFirst((array) $constructor->stmts, static function (Node $node) use ($finder, $isVariable, $parentCall): bool {
            $targets = match (true) {
                $node instanceof Assign, $node instanceof AssignOp => [$node->var],
                $node instanceof AssignRef => [$node->var, $node->expr],
                $node instanceof Foreach_ => [$node->keyVar, $node->valueVar, $node->byRef ? $node->expr : null],
                $node instanceof ClosureUse => [$node->byRef ? $node->var : null],
                $node instanceof Catch_, $node instanceof StaticVar => [$node->var],
                $node instanceof Global_ => $node->vars,
                $node instanceof Arg => [in_array($node, $parentCall->args, true) ? null : $node->value],
                default => [],
            };

            return null !== $finder->findFirst(array_filter($targets), $isVariable);
        });
    }

    private static function hasLiteralDefault(Param $param): bool
    {
        return null === $param->default || self::isLiteral($param->default);
    }

    private static function isLiteral(Expr $expr): bool
    {
        if ($expr instanceof InterpolatedString) {
            return false;
        }
        if ($expr instanceof Scalar || $expr instanceof ConstFetch || $expr instanceof ClassConstFetch) {
            return true;
        }

        return $expr instanceof Array_ && [] === $expr->items;
    }

    /**
     * The argument for the parameter, null if not given, false if not known.
     *
     * @param array<Arg|Node\VariadicPlaceholder> $args
     */
    private static function getArgument(array $args, int $offset, string $name): Expr|false|null
    {
        foreach ($args as $argOffset => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                return false;
            }
            if (null !== $arg->name ? $name === $arg->name->toString() : $argOffset === $offset) {
                return $arg->value;
            }
        }

        return null;
    }

    private static function resolveName(StatementsSource $source, Name $name): ?string
    {
        /** @var mixed $resolved */
        $resolved = $name->getAttribute('resolvedName');
        if (is_string($resolved)) {
            return $resolved;
        }
        if ($name instanceof FullyQualified) {
            return $name->toString();
        }
        if (in_array($name->toLowerString(), ['self', 'static', 'parent'], true)) {
            return null;
        }

        return Type::getFQCLNFromString($name->toString(), $source->getAliases());
    }
}
