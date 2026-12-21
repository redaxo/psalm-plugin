<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin\Provider;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use Psalm\Codebase;
use Psalm\CodeLocation;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\BeforeExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeExpressionAnalysisEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\StatementsSource;
use Psalm\Type\TaintKind;

use function array_key_exists;
use function strtolower;

/**
 * The subject returned by `rex_extension::registerPoint()` is held by a property of the extension point, which shares
 * its taints among all extension points. For a call creating the extension point in its argument, the call returns
 * the taints of the subject given to that constructor instead.
 */
final class ExtensionPointSubjectTaintProvider implements BeforeExpressionAnalysisInterface, AfterExpressionAnalysisInterface, RemoveCallTaintsInterface
{
    private const REGISTER_POINT = 'rex_extension::registerpoint';

    /** @var array<string, Expr|null> subject arguments (null if not given) by the location of their call */
    private static $calls = [];

    public static function beforeExpressionAnalysis(BeforeExpressionAnalysisEvent $event): ?bool
    {
        $call = $event->getExpr();
        $source = $event->getStatementsSource();
        $subject = self::getSubjectArgument($event->getCodebase(), $call);
        if (false !== $subject && $call instanceof StaticCall) {
            self::$calls[self::getKey($source, $call)] = $subject;
        }

        return null;
    }

    public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
    {
        if (null !== $event->getArgumentOffset() || self::REGISTER_POINT !== strtolower($event->getFunctionId())) {
            return 0;
        }

        return array_key_exists($event->getCodeLocation()->getHash(), self::$calls) ? TaintKind::ALL_INPUT : 0;
    }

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
        $node = $codebase->getTaintNode($source, 'rex_extension_point subject', $location, $subjectType);
        $nodeTypes->setType($call, $callType->addParentNodes([$node]));

        return null;
    }

    private static function getKey(StatementsSource $source, StaticCall $call): string
    {
        return (new CodeLocation($source, $call))->getHash();
    }

    /**
     * The subject given to the constructor of the extension point in `rex_extension::registerPoint(new ...(...))`,
     * null if none is given, false for other expressions.
     *
     * @return Expr|false|null
     */
    private static function getSubjectArgument(Codebase $codebase, Expr $call)
    {
        if (!$call instanceof StaticCall || !$call->class instanceof Name || !$call->name instanceof Identifier) {
            return false;
        }
        if (self::REGISTER_POINT !== strtolower($call->class->toString() . '::' . $call->name->toString())) {
            return false;
        }

        $new = $call->getArgs()[0]->value ?? null;
        if (!$new instanceof New_ || !$new->class instanceof Name) {
            return false;
        }

        $class = $new->class->toString();
        if ('rex_extension_point' !== strtolower($class) && !$codebase->classExtends($class, 'rex_extension_point')) {
            return false;
        }

        $constructorId = $class . '::__construct';
        if (!$codebase->methodExists($constructorId)) {
            return false;
        }

        foreach ($codebase->getMethodParams($constructorId) as $offset => $param) {
            if ('subject' !== $param->name) {
                continue;
            }

            foreach ($new->getArgs() as $argOffset => $arg) {
                if (null !== $arg->name ? 'subject' === $arg->name->toString() : $argOffset === $offset) {
                    return $arg->value;
                }
            }
        }

        return null;
    }
}
