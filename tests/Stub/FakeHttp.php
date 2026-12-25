<?php

/**
 * Joomla! Help Site
 *
 * @copyright  Copyright (C) 2016 - 2017 Open Source Matters, Inc. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 */

namespace Joomla\Help\Tests\Stub;

use Joomla\Http\Http;
use Joomla\Http\Response;

/**
 * HTTP client which answers requests to the MediaWiki API with prepared responses
 */
class FakeHttp extends Http
{
    /**
     * The responses, keyed by the requested page title
     *
     * @var  array<string, string>
     */
    private $responses;

    /**
     * The requested URLs
     *
     * @var  string[]
     */
    public $requests = [];

    /**
     * Constructor.
     *
     * @param   array<string, string|array>  $responses  The responses (JSON or data to encode), keyed by the page title
     */
    public function __construct(array $responses)
    {
        parent::__construct();

        $this->responses = array_map(
            static function ($response): string {
                return \is_string($response) ? $response : json_encode($response);
            },
            $responses
        );
    }

    /**
     * Method to send the GET command to the server.
     *
     * @param   string|\Psr\Http\Message\UriInterface  $url      The URI to the resource to request.
     * @param   array                                   $headers  An array of request headers to send with the request.
     * @param   integer                                 $timeout  Read timeout in seconds.
     *
     * @return  Response
     */
    public function get($url, array $headers = [], $timeout = null)
    {
        $url              = (string) $url;
        $this->requests[] = $url;

        // cURL rejects URLs with spaces, control characters or raw non-ASCII bytes
        if (preg_match('/[\x00-\x20\x7f-\xff]/', $url)) {
            throw new \RuntimeException(sprintf('Malformed URL "%s"', $url));
        }

        $page = $this->getRequestedPage($url);

        $response = new Response('php://memory', 200, ['Content-Type' => 'application/json']);
        $response->getBody()->write(
            $this->responses[$page] ?? json_encode(['error' => ['code' => 'missingtitle', 'info' => "The page you specified doesn't exist."]])
        );
        $response->getBody()->rewind();

        return $response;
    }

    /**
     * Get the page title of a request to the MediaWiki API.
     *
     * @param   string  $url  The requested URL
     *
     * @return  string
     */
    public function getRequestedPage(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return \is_string($query['page'] ?? null) ? $query['page'] : '';
    }

    /**
     * Get the page titles of all requests.
     *
     * @return  string[]
     */
    public function getRequestedPages(): array
    {
        return array_map([$this, 'getRequestedPage'], $this->requests);
    }
}
