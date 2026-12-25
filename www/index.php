<?php

/**
 * Joomla! Help Site
 *
 * @copyright  Copyright (C) 2016 - 2017 Open Source Matters, Inc. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 *
 * Portions of this code are derived from the previous help screen proxy component,
 * please see https://github.com/joomla-projects/help-proxy for attribution
 */

use DebugBar\DebugBar;
use DebugBar\HttpDriverInterface;
use Joomla\Application\AbstractApplication;
use Joomla\Application\AbstractWebApplication;
use Joomla\DI\Container;
use Joomla\Help\Service as Services;
use Joomla\Preload\Service\PreloadProvider;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

\define('APP_START', microtime(true));
\define('JPATH_ROOT', \dirname(__DIR__));

if (!file_exists(JPATH_ROOT . '/vendor/autoload.php')) {
    header('HTTP/1.1 500 Internal Server Error', true, 500);
    header('Content-Type: text/html; charset=utf-8');
    echo 'ERROR: This installation is not properly set up!';

    exit(1);
}

require JPATH_ROOT . '/vendor/autoload.php';

/**
 * Log an error which stops the application and show an error message.
 *
 * @param   \Throwable      $error      The error
 * @param   string          $stage      What the application was doing, e.g. "booting the application"
 * @param   Container|null  $container  The DI container, if it was already built
 */
$fatalError = static function (\Throwable $error, string $stage, ?Container $container = null): never {
    $logged = false;

    // Try to write to the application log
    if ($container !== null) {
        try {
            $container->get(LoggerInterface::class)->critical(
                sprintf('Exception of type %1$s thrown while %2$s', get_class($error), $stage),
                ['exception' => $error]
            );

            $logged = true;
        } catch (\Throwable $nestedException) {
            // Fall back to the PHP error log
        }
    }

    // Log to the PHP error log so we at least have something
    if (!$logged) {
        error_log((string) $error);
    }

    if (!headers_sent()) {
        header('HTTP/1.1 500 Internal Server Error', true, 500);
        header('Content-Type: text/html; charset=utf-8');
    }

    echo 'An error occurred while ' . $stage . ': ' . htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8');

    exit(1);
};

// Wrap in a try/catch so we can display an error if need be
try {
    $container = (new Container())
        ->registerServiceProvider(new Services\ApplicationProvider())
        ->registerServiceProvider(new Services\AssetProvider())
        ->registerServiceProvider(new Services\CacheProvider())
        ->registerServiceProvider(new Services\ConfigProvider(JPATH_ROOT . '/etc/config.json'))
        ->registerServiceProvider(new Services\ConsoleProvider())
        ->registerServiceProvider(new Services\EventProvider())
        ->registerServiceProvider(new Services\HttpProvider())
        ->registerServiceProvider(new Services\LoggingProvider())
        ->registerServiceProvider(new Services\TemplatingProvider())
        ->registerServiceProvider(new PreloadProvider())
    ;

    // Conditionally include the DebugBar service provider based on the app being in debug mode
    if ((bool) $container->get('config')->get('system.debug', false)) {
        $container->registerServiceProvider(new Services\DebugBarProvider());
    }

    // Alias the web application to Joomla's base application class and the `app` shortcut as this is the primary application for the environment
    $container->alias(AbstractApplication::class, AbstractWebApplication::class);

    // Alias the `monolog.logger.application` service to the Monolog Logger class and PSR-3 interface as this is the primary logger for the environment
    $container->alias(Logger::class, 'monolog.logger.application')
        ->alias(LoggerInterface::class, 'monolog.logger.application');

    // Set error reporting based on config
    $errorReporting = (int) $container->get('config')->get('system.error_reporting', 0);
    error_reporting($errorReporting);
} catch (\Throwable $e) {
    $fatalError($e, 'booting the application', $container ?? null);
}

if ($container->has(DebugBar::class)) {
    try {
        // There is a circular dependency in building the HTTP driver while the application is being resolved, so it'll need to be set here for now
        /** @var DebugBar $debugBar */
        $debugBar = $container->get(DebugBar::class);
        $debugBar->setHttpDriver($container->get(HttpDriverInterface::class));

        /** @var \DebugBar\DataCollector\TimeDataCollector $collector */
        $collector = $debugBar['time'];
        $collector->addMeasure('initialisation', APP_START, microtime(true));
    } catch (\Throwable $e) {
        $fatalError($e, 'configuring the debug bar', $container);
    }
}

// Execute the application
try {
    $container->get(AbstractApplication::class)->execute();
} catch (\Throwable $e) {
    $fatalError($e, 'executing the application', $container);
}
