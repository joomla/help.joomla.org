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

namespace Joomla\Help\DebugBar;

use DebugBar\HttpDriverInterface;
use Joomla\Application\WebApplicationInterface;

/**
 * HTTP Driver for the DebugBar integrating into the Joomla API
 */
class JoomlaHttpDriver implements HttpDriverInterface
{
    /**
     * Web application
     *
     * @var  WebApplicationInterface
     */
    private $application;

    /**
     * Constructor.
     *
     * @param   WebApplicationInterface  $application  Web application
     */
    public function __construct(WebApplicationInterface $application)
    {
        $this->application = $application;
    }

    /**
     * Sets HTTP headers
     *
     * @param   array  $headers  Headers to add to the request
     *
     * @return  void
     */
    public function setHeaders(array $headers): void
    {
        foreach ($headers as $name => $value) {
            $this->application->setHeader($name, $value);
        }
    }

    /**
     * Outputs content directly
     *
     * @param   string  $content  The content to output
     *
     * @return  void
     */
    public function output(string $content): void
    {
        echo $content;
    }

    /**
     * Checks if the session is started
     *
     * The application has no session support, so the debug bar can't store data between requests.
     *
     * @return  boolean
     */
    public function isSessionStarted(): bool
    {
        return false;
    }

    /**
     * Sets a value in the session
     *
     * @param   string  $name   Name of a variable.
     * @param   mixed   $value  Value of a variable.
     *
     * @return  void
     */
    public function setSessionValue(string $name, mixed $value): void
    {
    }

    /**
     * Checks if a value is in the session
     *
     * @param   string  $name  Name of variable
     *
     * @return  boolean
     */
    public function hasSessionValue(string $name): bool
    {
        return false;
    }

    /**
     * Returns a value from the session
     *
     * @param   string  $name  Name of variable
     *
     * @return  mixed
     */
    public function getSessionValue(string $name): mixed
    {
        return null;
    }

    /**
     * Deletes a value from the session
     *
     * @param   string  $name  Name of variable
     *
     * @return  void
     */
    public function deleteSessionValue(string $name): void
    {
    }
}
