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

namespace Joomla\Help\View;

use Joomla\Help\Model\HelpScreenModel;
use Joomla\View\AbstractView;
use Twig\Environment;

/**
 * View to render Joomla! help screens
 */
class HelpScreenHtmlView extends AbstractView
{
    /**
     * The view layout (Twig template).
     *
     * @var  string
     */
    protected $layout = 'helpscreen/live.html.twig';

    /**
     * The model object.
     *
     * @var  HelpScreenModel
     */
    protected $model;

    /**
     * The Twig environment.
     *
     * @var  Environment
     */
    private $twig;

    /**
     * Instantiate the view.
     *
     * @param   HelpScreenModel  $model  The model object.
     * @param   Environment      $twig   The Twig environment.
     */
    public function __construct(HelpScreenModel $model, Environment $twig)
    {
        $this->model = $model;
        $this->twig  = $twig;
    }

    /**
     * Method to get the view layout.
     *
     * @return  string  The layout name.
     */
    public function getLayout(): string
    {
        return $this->layout;
    }

    /**
     * Method to set the view layout.
     *
     * @param   string  $layout  The layout name.
     *
     * @return  $this
     */
    public function setLayout(string $layout): self
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * Get the view's model
     *
     * @return  HelpScreenModel
     */
    public function getModel(): HelpScreenModel
    {
        return $this->model;
    }

    /**
     * Fetch the page data from the model.
     *
     * @return  array  The template data for the page
     *
     * @throws  \RuntimeException
     */
    public function fetchPageData(): array
    {
        return [
            'page'      => $this->getModel()->getPage(),
            'page_name' => $this->getModel()->getPageUrlSlug(),
            'title'     => $this->getModel()->getTitle(),
            'wiki_url'  => $this->getModel()->getWikiUrl(),
        ];
    }

    /**
     * Method to render the view.
     *
     * If no data has been set, the page data is fetched from the model.
     *
     * @return  string  The rendered view.
     */
    public function render(): string
    {
        if (!$this->getData()) {
            $this->setData($this->fetchPageData());
        }

        return $this->twig->render($this->getLayout(), $this->getData());
    }
}
