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

namespace Joomla\Help\EventListener;

use Joomla\Application\ApplicationEvents;
use Joomla\Application\Event\ApplicationErrorEvent;
use Joomla\Application\WebApplication;
use Joomla\Event\SubscriberInterface;
use Joomla\Router\Exception\MethodNotAllowedException;
use Joomla\Router\Exception\RouteNotFoundException;
use Laminas\Diactoros\Response\HtmlResponse;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Twig\Environment;

/**
 * Error handling event subscriber
 */
class ErrorSubscriber implements SubscriberInterface, LoggerAwareInterface
{
    use LoggerAwareTrait;

    /**
     * The Twig environment
     *
     * @var  Environment
     */
    private $twig;

    /**
     * Event subscriber constructor.
     *
     * @param   Environment  $twig  The Twig environment
     */
    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    /**
     * Returns an array of events this subscriber will listen to.
     *
     * @return  array
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ApplicationEvents::ERROR => 'handleError',
        ];
    }

    /**
     * Handle application errors.
     *
     * @param   ApplicationErrorEvent  $event  Event object
     *
     * @return  void
     */
    public function handleError(ApplicationErrorEvent $event): void
    {
        /** @var WebApplication $app */
        $app   = $event->getApplication();
        $error = $event->getError();

        if ($error instanceof MethodNotAllowedException) {
            // Log the error for reference
            $this->logger->error(
                sprintf('Route `%s` not supported by method `%s`', $app->get('uri.route'), $app->getInput()->getMethod()),
                ['exception' => $error]
            );

            $this->prepareResponse($event);

            $app->setHeader('Allow', implode(', ', $error->getAllowedMethods()));
        } elseif ($error instanceof RouteNotFoundException) {
            // Log the error for reference
            $this->logger->error(
                sprintf('Route `%s` not found', $app->get('uri.route')),
                ['exception' => $error]
            );

            $this->prepareResponse($event);
        } else {
            $this->logError($error);

            $this->prepareResponse($event);
        }
    }

    /**
     * Log the error.
     *
     * @param   \Throwable  $throwable  The error being processed
     *
     * @return  void
     */
    private function logError(\Throwable $throwable): void
    {
        $this->logger->error(
            sprintf('Uncaught Throwable of type %s caught.', get_class($throwable)),
            ['exception' => $throwable]
        );
    }

    /**
     * Prepare the response for the event
     *
     * @param   ApplicationErrorEvent  $event  Event object
     *
     * @return  void
     */
    private function prepareResponse(ApplicationErrorEvent $event): void
    {
        /** @var WebApplication $app */
        $app = $event->getApplication();

        $app->allowCache(false);

        $isProxy = $app->getInput()->getBool('_proxy', false);

        $template = $isProxy ? 'helpscreen/exception.html.twig' : 'exception.html.twig';

        $response = new HtmlResponse(
            $this->twig->render($template, ['exception' => $event->getError()])
        );

        switch ($event->getError()->getCode()) {
            case 400:
                $response = $response->withStatus(400);

                break;

            case 404:
                $response = $response->withStatus(404);

                break;

            case 405:
                $response = $response->withStatus(405);

                break;

            case 500:
            default:
                $response = $response->withStatus(500);

                break;
        }

        $app->setResponse($response);
    }
}
