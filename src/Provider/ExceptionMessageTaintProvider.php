<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin\Provider;

use Override;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Type\TaintKind;

use function count;
use function explode;
use function strtolower;

/**
 * The message of an exception whose constructor declares `@psalm-taint-sink html $message` is checked when the
 * exception is created, so `getMessage()` is no html source for it.
 *
 * @internal
 */
final class ExceptionMessageTaintProvider implements RemoveCallTaintsInterface
{
    #[Override]
    public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
    {
        if (null !== $event->getArgumentOffset()) {
            return 0;
        }

        $parts = explode('::', $event->getFunctionId());
        if (2 !== count($parts) || 'getmessage' !== strtolower($parts[1])) {
            return 0;
        }

        $codebase = $event->getCodebase();
        $constructorId = $parts[0] . '::__construct';
        if (!$codebase->methodExists($constructorId)) {
            return 0;
        }

        $param = $codebase->getMethodParams($constructorId)[0] ?? null;
        if (null === $param || 'message' !== $param->name || 0 === ($param->sinks & TaintKind::INPUT_HTML)) {
            return 0;
        }

        return TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES;
    }
}
