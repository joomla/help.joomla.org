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
        $lang = (string) $this->getState()->get('lang', '');

        $this->requestTranslatedPage($this->getState()->get('page'), $lang);

        $this->processResponse();

        // Follow wiki redirects
        $max = $this->getState()->get('max_redirects', 5);
        $i   = 0;

        while (($redirect = $this->isRedirect()) && $i < $max) {
            // The target is taken from a link: decode HTML entities and remove the section anchor
            $redirect = explode('#', html_entity_decode($redirect, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 2)[0];

            $this->requestTranslatedPage($redirect, $lang);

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
        return preg_replace('!^Help[0-9]+(\.[0-9x]+)?:!i', '', $this->title);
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
        $document = new \DOMDocument();

        // The wrapper declares the encoding, libxml would otherwise read the page as ISO-8859-1
        $loaded = $document->loadHTML(
            '<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
            . '<body><div>' . $this->page . '</div></body></html>',
            LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET | LIBXML_HTML_NODEFDTD
        );

        $body = $document->getElementsByTagName('body')->item(0);
        $root = $body ? $body->firstChild : null;

        if (!$loaded || !$root instanceof \DOMElement) {
            return;
        }

        $wikiImages   = $this->uriWiki->toString(['scheme', 'host', 'path']) . '/images/';
        $imagesPrefix = $this->uriWiki->getPath() . '/images/';
        $proxyUrl     = $this->currentUri->toString(['scheme', 'host', 'path']) . '?keyref=';
        $pageUrl      = $this->currentUri->toString();

        $makeAbsolute = static function (string $url) use ($imagesPrefix, $wikiImages): string {
            return str_starts_with($url, $imagesPrefix) ? $wikiImages . substr($url, \strlen($imagesPrefix)) : $url;
        };

        // Relative image URLs point to the wiki
        foreach ($this->findElements($root, './/*[@src or @srcset]') as $element) {
            if ($element->hasAttribute('src')) {
                $element->setAttribute('src', $makeAbsolute($element->getAttribute('src')));
            }

            if ($element->hasAttribute('srcset')) {
                $sources = array_map(
                    static function (string $source) use ($makeAbsolute): string {
                        return $makeAbsolute($source);
                    },
                    preg_split('/(,\s*)/', trim($element->getAttribute('srcset')), -1, PREG_SPLIT_DELIM_CAPTURE) ?: []
                );

                $element->setAttribute('srcset', implode('', $sources));
            }
        }

        foreach ($this->findElements($root, './/a') as $link) {
            $classes = preg_split('/\s+/', $link->getAttribute('class'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

            // Links to image description pages and to pages which don't exist yet ("red links") are replaced by their content
            if (array_intersect($classes, ['image', 'mw-file-description', 'new'])) {
                while ($link->firstChild) {
                    $link->parentNode->insertBefore($link->firstChild, $link);
                }

                $link->parentNode->removeChild($link);

                continue;
            }

            if (!$link->hasAttribute('href')) {
                continue;
            }

            $href = $link->getAttribute('href');

            if (str_starts_with($href, '#')) {
                // Anchors on the same page
                $link->setAttribute('href', $pageUrl . $href);
            } elseif (str_starts_with($href, $imagesPrefix)) {
                // Files are downloaded from the wiki, bypassing the proxy
                $link->setAttribute('href', $makeAbsolute($href));
            } elseif (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
                // Links to other wiki pages go to the proxy, without S:MyLanguage or Special:MyLanguage
                $link->setAttribute('href', $proxyUrl . preg_replace('!((S|Special):MyLanguage/(:)?)+!', '', substr($href, 1)));
            }
        }

        $page = '';

        foreach ($root->childNodes as $child) {
            $page .= $document->saveHTML($child);
        }

        $this->page = $page;
    }

    /**
     * Find elements below a node with an XPath expression.
     *
     * @param   \DOMElement  $node        The context node
     * @param   string       $expression  The XPath expression
     *
     * @return  \DOMElement[]
     */
    private function findElements(\DOMElement $node, string $expression): array
    {
        $result = (new \DOMXPath($node->ownerDocument))->query($expression, $node);

        if ($result === false) {
            return [];
        }

        // Copy the result, the document is changed while iterating
        return array_values(array_filter(iterator_to_array($result), static function ($element): bool {
            return $element instanceof \DOMElement;
        }));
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

        // The display title is HTML; reduce it to plain text, it is escaped when the template renders it
        $title = html_entity_decode(strip_tags($this->responseBody['parse']['displaytitle']), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Store the title to be used later
        $this->title = $title;

        // Store the URL slug to be used later
        $this->setPageUrlSlug($this->responseBody['parse']['title']);

        // Store the rendered page reference
        $this->page = $this->responseBody['parse']['text']['*'];
    }

    /**
     * Request a page in the given language from the MediaWiki API, falling back to English if there is no translation.
     *
     * @param   string  $keyref  Key reference of help page to retrieve.
     * @param   string  $lang    An optional language code for requesting a translated page.
     *
     * @return  void
     */
    private function requestTranslatedPage(string $keyref, string $lang): void
    {
        $this->requestPage($keyref, $lang);

        // If a language coded page was not found, try to fall back to English.
        if ($lang !== '' && isset($this->responseBody['error']) && $this->responseBody['error']['code'] === 'missingtitle') {
            $this->requestPage($keyref);
        }
    }

    /**
     * Request a page from the MediaWiki API.
     *
     * @param   string  $keyref  Key reference of help page to retrieve.
     * @param   string  $lang    An optional language code for requesting a translated page.
     *
     * @return  void
     */
    private function requestPage(string $keyref, string $lang = ''): void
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
    }
}
