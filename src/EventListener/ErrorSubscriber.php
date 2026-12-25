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
            $message = sprintf('Route `%s` not supported by method `%s`', $app->get('uri.route'), $app->getInput()->getMethod());
        } elseif ($error instanceof RouteNotFoundException) {
            $message = sprintf('Route `%s` not found', $app->get('uri.route'));
        } else {
            $message = sprintf('Uncaught Throwable of type %s caught.', get_class($error));
        }

        // Log the error for reference
        $this->logger->error($message, ['exception' => $error]);

        $this->prepareResponse($event);

        if ($error instanceof MethodNotAllowedException) {
            $app->setHeader('Allow', implode(', ', $error->getAllowedMethods()));
        }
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

        // Use the error code if it is an HTTP error status, everything else is an internal error
        $code = $event->getError()->getCode();

        $response = $response->withStatus(\is_int($code) && $code >= 400 && $code <= 599 ? $code : 500);

        $app->setResponse($response);
    }
}
