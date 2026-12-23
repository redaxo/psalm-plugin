<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin\Provider;

use Override;
use Psalm\Codebase;
use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Type\TaintKind;

use function count;
use function explode;
use function strtolower;

/**
 * `setWhere()` binds the values of an array as parameters, only a string condition becomes part of the query.
 *
 * @internal
 */
final class SqlWhereTaintProvider implements RemoveCallTaintsInterface
{
    private const SQL_CLASSES = ['rex_sql', 'Redaxo\Core\Database\Sql'];

    #[Override]
    public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
    {
        if (0 !== $event->getArgumentOffset() || !$event->getArgumentType()?->isArray()) {
            return 0;
        }

        $parts = explode('::', $event->getFunctionId());
        if (2 !== count($parts) || 'setwhere' !== strtolower($parts[1])) {
            return 0;
        }

        return self::isSqlClass($event->getCodebase(), $parts[0]) ? TaintKind::INPUT_SQL | TaintKind::INPUT_SQL_UNQUOTED : 0;
    }

    private static function isSqlClass(Codebase $codebase, string $class): bool
    {
        foreach (self::SQL_CLASSES as $sqlClass) {
            if (strtolower($class) === strtolower($sqlClass)) {
                return true;
            }
            if ($codebase->classOrInterfaceExists($class) && $codebase->classExtends($class, $sqlClass)) {
                return true;
            }
        }

        return false;
    }
}
