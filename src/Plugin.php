<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin;

use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use Redaxo\PsalmPlugin\Provider\ExceptionMessageTaintProvider;
use Redaxo\PsalmPlugin\Provider\RexTypeReturnProvider;
use SimpleXMLElement;

use function interface_exists;

/**
 * @psalm-suppress UnusedClass
 */
class Plugin implements PluginEntryPointInterface
{
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
    {
        require_once __DIR__ . '/Provider/RexTypeReturnProvider.php';

        $registration->registerHooksFromClass(RexTypeReturnProvider::class);

        // Psalm 7+: Throwable::getMessage() is a taint source
        if (interface_exists(RemoveCallTaintsInterface::class)) {
            require_once __DIR__ . '/Provider/ExceptionMessageTaintProvider.php';

            $registration->registerHooksFromClass(ExceptionMessageTaintProvider::class);
        }
    }
}
