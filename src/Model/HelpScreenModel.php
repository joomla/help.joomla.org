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

namespace Joomla\Help\Model;

use Joomla\Http\Http;
use Joomla\Model\StatefulModelInterface;
use Joomla\Model\StatefulModelTrait;
use Joomla\Registry\Registry;
use Joomla\Uri\Uri;

/**
 * Model to process Joomla! help screens
 */
class HelpScreenModel implements StatefulModelInterface
{
    use StatefulModelTrait;

    /**
     * The HTTP connector.
     *
     * @var  Http
     */
    private $connector;

    /**
     * Uri object for the current request
     *
     * @var  Uri
     */
    private $currentUri;

    /**
     * Current page for rendering.
     *
     * @var  string
     */
    private $page;

    /**
     * URL slug for the rendered page.
     *
     * @var  string
     */
    private $pageUrlSlug;

    /**
     * The decoded response body
     *
     * @var  array|null
     */
    private $responseBody;

    /**
     * Title of the returned page.
     *
     * @var  string
     */
    private $title;

    /**
     * URL of the request to the wiki's API
     *
     * @var  string
     */
    private $uriApi;

    /**
     * Uri object for the wiki's base URL
     *
     * @var  Uri
     */
    private $uriWiki;

    /**
     * The base wiki URL.
     *
     * @var  string
     */
    private $wikiUrl;

    /**
     * Constructor.
     *
     * @param   Registry  $state  The model state.
     * @param   Http      $http   The HTTP connector.
     */
    public function __construct(Registry $state, Http $http)
    {
        $this->setState($state);

        $this->connector = $http;
    }

    /**
     * Get a rendered page from the remote wiki.
     *
     * @return  string
     *
     * @throws  \RuntimeException
     */
    public function getPage(): string
    {
        $this->requestPage($this->getState()->get('page'), $this->getState()->get('lang'));

        // If a language coded page was not found, try to fall back to English.
        if (isset($this->responseBody['error']) && $this->responseBody['error']['code'] === 'missingtitle') {
            if ($this->getState()->get('lang') !== null) {
                $this->requestPage($this->getState()->get('page'));
            }
        }

        $this->processResponse();

        // Follow wiki redirects
        $max = $this->getState()->get('max_redirects', 5);
        $i   = 0;

        while (($redirect = $this->isRedirect()) && $i < $max) {
            $this->requestPage($redirect);

            $this->processResponse();
        }

        // Amend or remove links from wiki page.
        $this->amendLinks();

        return $this->page;
    }

    /**
     * Get the URL slug for the rendered page.
     *
     * @return  string
     */
    public function getPageUrlSlug(): string
    {
        return $this->pageUrlSlug;
    }

    /**
     * Get the title of the rendered page.
     *
     * @return  string
     */
    public function getTitle(): string
    {
        // Removes the help version prefix at the start of the title, e.g. "Help40:", "Help310:" or "Help4.x:"
        $this->title = preg_replace('!^Help[0-9]+(\.[0-9x]+)?:!i', '', $this->title);

        return $this->title;
    }

    /**
     * Get the base wiki URL.
     *
     * @return  string
     */
    public function getWikiUrl(): string
    {
        return $this->wikiUrl;
    }

    /**
     * Set a Uri object representing the current request URL
     *
     * @param   Uri  $uri  The Uri instance
     *
     * @return  $this
     */
    public function setCurrentUri(Uri $uri): self
    {
        $this->currentUri = $uri;

        return $this;
    }

    /**
     * Set the URL slug for the rendered page.
     *
     * @param   string  $slug  The URL slug
     *
     * @return  $this
     */
    private function setPageUrlSlug(string $slug): self
    {
        // MediaWiki URLs only replace spaces with underscores
        $this->pageUrlSlug = str_replace(' ', '_', $slug);

        return $this;
    }

    /**
     * Set the base wiki URL.
     *
     * @param   string  $url  The URL
     *
     * @return  $this
     */
    public function setWikiUrl(string $url): self
    {
        $this->wikiUrl = $url;

        return $this;
    }

    /**
     * Amend or remove links from a wiki page.
     *
     * @return  void
     */
    public function amendLinks(): void
    {
        // The link content may contain any markup except other links; possessive quantifiers prevent backtracking
        $linkContent = '((?:[^<]++|<(?!/?a[\\s>]))*+)';

        // Remove links to wiki image information pages.
        $this->replaceInPage('~<a href="/([^>]+)" class="image"([^>]*)>' . $linkContent . '</a>~', '$3');

        // Remove links for new image uploads
        $this->replaceInPage('~<a href="/([^>]+)" class="new"([^>]*)>' . $linkContent . '</a>~', '$3');

        // Remove S:MyLanguage or Special:MyLanguage from page links.
        $this->replaceInPage('!((S|Special):MyLanguage\/(:)?)+!', '');

        // Replace relative links to images and files with absolute links to the wiki that bypass the proxy.
        $wikiImages   = $this->uriWiki->toString(['scheme', 'host', 'path']) . '/images/';
        $imagesPrefix = preg_quote($this->uriWiki->getPath() . '/images/', '!');

        $this->page = preg_replace('!\b(src|href)="' . $imagesPrefix . '!', '$1="' . $wikiImages, $this->page);
        $this->page = preg_replace_callback(
            '!\bsrcset="([^"]*)"!',
            static function (array $matches) use ($imagesPrefix, $wikiImages): string {
                return 'srcset="' . preg_replace('!(^|,\s*)' . $imagesPrefix . '!', '$1' . $wikiImages, $matches[1]) . '"';
            },
            $this->page
        );

        // Replace links to other wiki pages with links to the proxy.
        $this->page = str_replace('<a href="/', '<a href="' . $this->currentUri->toString(['scheme', 'host', 'path']) . '?keyref=', $this->page);

        // Replace any anchor based links
        $this->page = str_replace('<a href="#', '<a href="' . $this->currentUri->toString() . '#', $this->page);

        // Remove links to unwritten articles.
        if ($this->getState()->get('remove_redlinks', true)) {
            $this->removeRedLinks();
        }
    }

    /**
     * Replace a regular expression in the page, keeping the page unchanged if the expression fails.
     *
     * @param   string  $pattern      The regular expression
     * @param   string  $replacement  The replacement
     *
     * @return  void
     */
    private function replaceInPage(string $pattern, string $replacement): void
    {
        $page = preg_replace($pattern, $replacement, $this->page);

        // preg_replace() returns null on errors, e.g. when the backtrack limit is reached
        if ($page !== null) {
            $this->page = $page;
        }
    }

    /**
     * Create the Uri objects for the request.
     *
     * @return  void
     */
    private function createUriObjects(): void
    {
        $this->uriWiki = new Uri($this->wikiUrl);
    }

    /**
     * Do a HTTP request for the configured Uri instance.
     *
     * @return  string
     */
    private function doHttpRequest(): string
    {
        $this->connector->setOption('userAgent', 'HelpProxy/3.0');
        $this->connector->setOption('follow_location', 'false');

        try {
            $response = $this->connector->get($this->uriApi);
        } catch (\Exception $e) {
            return '';
        }

        return (string) $response->getBody();
    }

    /**
     * Check if current page contains a REDIRECT.
     *
     * If a REDIRECT is present, returns the wiki page name to redirect to.
     *
     * @return  string|null  Page name to redirect to; null otherwise
     */
    private function isRedirect(): ?string
    {
        // The page names are taken from links, which are URL encoded
        $pattern = '!<li>REDIRECT <a href="' . $this->uriWiki->getPath() . '/([^"]+)"!';

        if (preg_match($pattern, $this->page, $matches)) {
            return rawurldecode($matches[1]);
        }

        $pattern = '!<ul class="redirectText"><li><a href="' . $this->uriWiki->getPath() . '/([^"]+)"!';

        if (preg_match($pattern, $this->page, $matches)) {
            return rawurldecode($matches[1]);
        }

        return null;
    }

    /**
     * Remove links to pages that have not yet been written (replace with just the text instead).
     *
     * @return  void
     *
     * @throws  \RuntimeException
     */
    private function processResponse(): void
    {
        if (isset($this->responseBody['error'])) {
            $code = $this->responseBody['error']['code'] === 'missingtitle' ? 404 : 0;

            throw new \RuntimeException(sprintf('Error fetching page from MediaWiki API: %s', $this->responseBody['error']['info']), $code);
        }

        if (is_null($this->responseBody)) {
            throw new \RuntimeException('Error fetching page from MediaWiki API.');
        }

        $title = $this->responseBody['parse']['displaytitle'];
        // Fix the extra rendering in the displaytitle, when a page is not language specific
        $title = str_replace([
            '<span class="mw-page-title-namespace">',
            '<span class="mw-page-title-separator">',
            '<span class="mw-page-title-main">',
            '</span>'
        ], '', $title);

        // Store the title to be used later
        $this->title = $title;

        // Store the URL slug to be used later
        $this->setPageUrlSlug($this->responseBody['parse']['title']);

        // Store the rendered page reference
        $this->page = $this->responseBody['parse']['text']['*'];
    }

    /**
     * Remove links to pages that have not yet been written (replace with just the text instead).
     *
     * @return  void
     */
    private function removeRedLinks(): void
    {
        $this->page = preg_replace(
            '!<a href="' . $this->uriWiki->getPath() . '/index.php\?title=([^&]+)\&amp;action=edit&amp;redlink=1" class="new" title="([^"]+) \(([^)]+)\)">([^<]+)</a>!',
            '$4',
            $this->page
        );
    }

    /**
     * Request a page from the MediaWiki API.
     *
     * @param   string  $keyref  Key reference of help page to retrieve.
     * @param   string  $lang    An optional language code for requesting a translated page.
     *
     * @return  boolean
     */
    private function requestPage(string $keyref, string $lang = ''): bool
    {
        $this->createUriObjects();

        $query = [
            'action'             => 'parse',
            'format'             => 'json',
            'disablelimitreport' => '1',
            'disableeditsection' => '1',
        ];

        // Remove table of contents.
        if ($this->getState()->get('remove_toc', false)) {
            $query['disabletoc'] = '1';
        }

        // Build the lookup title
        $title = $keyref;

        // Append the language code if present
        if (!empty($lang)) {
            $title .= "/$lang";
        }

        $query['page'] = $title;

        // Uri::setVar() can't be used here, Uri::buildQuery() decodes the encoded values again
        $this->uriApi = $this->wikiUrl . '/api.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        // This has to decode to an array because of the parsed text's property name
        $this->responseBody = json_decode($this->doHttpRequest(), true);

        return true;
    }
}
