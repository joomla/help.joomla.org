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

        // Titles can contain characters which are not allowed in cache keys
        $item = $this->cache->getItem('wiki.page-' . hash('sha256', json_encode([$keyref, $lang])));

        // Make sure we got a hit on the item, otherwise we'll have to re-cache
        if ($item->isHit()) {
            $body = $item->get();
        } else {
            $body = $this->view->render();

            $item->set($body);
            $item->expiresAfter(null);

            $this->cache->save($item);
        }

        $this->getApplication()->setResponse(new HtmlResponse($body));

        return true;
    }
}
