<?php

declare(strict_types=1);

namespace Redaxo\PsalmPlugin;

use Override;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\RegistrationInterface;
use Redaxo\PsalmPlugin\Provider\ExceptionMessageTaintProvider;
use Redaxo\PsalmPlugin\Provider\ExtensionPointSubjectTaintProvider;
use Redaxo\PsalmPlugin\Provider\RexTypeReturnProvider;
use Redaxo\PsalmPlugin\Provider\SqlWhereTaintProvider;
use SimpleXMLElement;

/**
 * @psalm-suppress UnusedClass
 */
final class Plugin implements PluginEntryPointInterface
{
    #[Override]
    public function __invoke(RegistrationInterface $registration, ?SimpleXMLElement $config = null): void
    {
        require_once __DIR__ . '/Provider/RexTypeReturnProvider.php';

        $registration->registerHooksFromClass(RexTypeReturnProvider::class);

        require_once __DIR__ . '/Provider/ExceptionMessageTaintProvider.php';

        $registration->registerHooksFromClass(ExceptionMessageTaintProvider::class);

        require_once __DIR__ . '/Provider/ExtensionPointSubjectTaintProvider.php';

        $registration->registerHooksFromClass(ExtensionPointSubjectTaintProvider::class);

        require_once __DIR__ . '/Provider/SqlWhereTaintProvider.php';

        $registration->registerHooksFromClass(SqlWhereTaintProvider::class);
    }
}
