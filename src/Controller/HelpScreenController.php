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

namespace Joomla\Help\Controller;

use Joomla\Controller\AbstractController;
use Joomla\Help\View\HelpScreenHtmlView;
use Joomla\Uri\Uri;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\HtmlResponse;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Controller to render Joomla! help screens
 *
 * @method         \Joomla\Application\WebApplication  getApplication()  Get the application object.
 * @property-read  \Joomla\Application\WebApplication  $app              Application object
 */
class HelpScreenController extends AbstractController
{
    /**
     * The cache item pool.
     *
     * @var  CacheItemPoolInterface
     */
    private $cache;

    /**
     * The view to render.
     *
     * @var  HelpScreenHtmlView
     */
    private $view;

    /**
     * Constructor.
     *
     * @param   HelpScreenHtmlView      $view   The view to render.
     * @param   CacheItemPoolInterface  $cache  The cache item pool.
     */
    public function __construct(HelpScreenHtmlView $view, CacheItemPoolInterface $cache)
    {
        $this->cache = $cache;
        $this->view  = $view;
    }

    /**
     * Execute the controller.
     *
     * @return  boolean
     */
    public function execute(): bool
    {
        // Enable browser caching
        $this->getApplication()->allowCache(true);

        // Set the layout for the view
        $this->view->setLayout('helpscreen/live.html.twig');

        // Store data into the model
        $state = $this->view->getModel()->getState();

        $input = $this->getInput();

        if (\is_array($input->get('keyref', null, 'raw')) || \is_array($input->get('lang', null, 'raw'))) {
            throw new \InvalidArgumentException('Invalid request parameters', 400);
        }

        $keyref = $input->getString('keyref', 'Main_Page');

        if ($keyref === '') {
            throw new \InvalidArgumentException('Invalid "keyref" argument', 400);
        }

        $state->set('page', $keyref);

        // If the language is part of the keyref, ignore the language parameter and extract it from the keyref.
        // Only the last part of the keyref can be a language code, other parts are subpages.
        $langPos = strrpos($keyref, '/');

        if ($langPos !== false && preg_match('/^[a-z]{2,3}(-[a-z0-9]+)*$/', substr($keyref, $langPos + 1))) {
            $lang   = substr($keyref, $langPos + 1);
            $keyref = substr($keyref, 0, $langPos);

            $state->set('page', $keyref);
        } else {
            $lang = $input->getString('lang', 'en');
        }

        // Fall back to English for an empty language
        if ($lang === '') {
            $lang = 'en';
        }

        $state->set('lang', $lang);

        $state->set('max_redirects', $this->getApplication()->get('help.wiki_max_redirects', 5));

        $this->view->getModel()->setCurrentUri(new Uri($this->getApplication()->get('uri.request')));
        $this->view->getModel()->setWikiUrl($this->getApplication()->get('help.wiki', 'https://docs.joomla.org'));

        $lifetime = (int) $this->getApplication()->get('cache.lifetime', 900);

        // Titles can contain characters which are not allowed in cache keys
        $this->view->setData($this->getPageData('wiki.page-' . hash('sha256', json_encode([$keyref, $lang])), $lifetime));

        $body = $this->view->render();

        // Let browsers and proxies cache the page and revalidate it with the ETag
        $etag    = '"' . hash('sha256', $body) . '"';
        $headers = [
            'Cache-Control' => sprintf('public, max-age=%1$d, stale-while-revalidate=%1$d', $lifetime),
            'ETag'          => $etag,
            'Expires'       => gmdate('D, d M Y H:i:s', time() + $lifetime) . ' GMT',
        ];

        if ($this->matchesETag($etag)) {
            $this->getApplication()->setResponse(new EmptyResponse(304, $headers));
        } else {
            $this->getApplication()->setResponse(new HtmlResponse($body, 200, $headers));
        }

        return true;
    }

    /**
     * Get the page data from the cache or the wiki.
     *
     * Cache entries are kept longer than their lifetime: if the wiki can't be reached when an entry is refreshed, the
     * stale copy is used. Pages which the wiki reports as missing are not served from a stale copy.
     *
     * @param   string   $key       The cache key
     * @param   integer  $lifetime  The time in seconds before the cached data is refreshed
     *
     * @return  array
     *
     * @throws  \RuntimeException
     */
    private function getPageData(string $key, int $lifetime): array
    {
        $item   = $this->cache->getItem($key);
        $cached = $item->isHit() ? $item->get() : null;

        // Entries from older versions contain the rendered page instead of the data
        if (!\is_array($cached) || !isset($cached['fresh_until'], $cached['data'])) {
            $cached = null;
        }

        if ($cached !== null && $cached['fresh_until'] > time()) {
            return $cached['data'];
        }

        try {
            $data = $this->view->fetchPageData();
        } catch (\RuntimeException $exception) {
            if ($cached !== null && $exception->getCode() !== 404) {
                return $cached['data'];
            }

            throw $exception;
        }

        $item->set(['fresh_until' => time() + $lifetime, 'data' => $data]);
        $item->expiresAfter($lifetime + (int) $this->getApplication()->get('cache.stale_lifetime', 86400));

        $this->cache->save($item);

        return $data;
    }

    /**
     * Check if the request's If-None-Match header matches an ETag.
     *
     * @param   string  $etag  The ETag of the response
     *
     * @return  boolean
     */
    private function matchesETag(string $etag): bool
    {
        $header = $this->getInput()->server->getString('HTTP_IF_NONE_MATCH', '');

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            // Weak comparison, as proxies may mark the ETag as weak (e.g. after compressing the response)
            if ($candidate === '*' || preg_replace('/^W\//', '', $candidate) === $etag) {
                return true;
            }
        }

        return false;
    }
}
