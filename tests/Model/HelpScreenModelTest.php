<?php

/**
 * Joomla! Help Site
 *
 * @copyright  Copyright (C) 2016 - 2017 Open Source Matters, Inc. All rights reserved.
 * @license    GNU General Public License version 2 or later; see LICENSE
 */

namespace Joomla\Help\Tests\Model;

use Joomla\Help\Model\HelpScreenModel;
use Joomla\Help\Tests\Stub\FakeHttp;
use Joomla\Registry\Registry;
use Joomla\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the help screen model
 */
class HelpScreenModelTest extends TestCase
{
    /**
     * URL of the requested help screen
     */
    private const CURRENT_URL = 'https://help.joomla.org/proxy?keyref=Help4.x:Articles';

    /**
     * Create a model for a request.
     *
     * @param   FakeHttp     $http  The HTTP client
     * @param   string       $page  The requested page
     * @param   string|null  $lang  The requested language
     *
     * @return  HelpScreenModel
     */
    private function createModel(FakeHttp $http, string $page, ?string $lang = 'en'): HelpScreenModel
    {
        $state = new Registry(['page' => $page, 'max_redirects' => 5]);

        if ($lang !== null) {
            $state->set('lang', $lang);
        }

        $model = new HelpScreenModel($state, $http);
        $model->setCurrentUri(new Uri(self::CURRENT_URL));
        $model->setWikiUrl('https://docs.joomla.org');

        return $model;
    }

    /**
     * Build a MediaWiki API response for a parsed page.
     *
     * @param   string       $title         The page title
     * @param   string       $html          The page HTML
     * @param   string|null  $displayTitle  The display title (HTML), defaults to the title
     *
     * @return  array
     */
    private static function parseResponse(string $title, string $html, ?string $displayTitle = null): array
    {
        return [
            'parse' => [
                'title'        => $title,
                'displaytitle' => $displayTitle ?? $title,
                'text'         => ['*' => $html],
            ],
        ];
    }

    public function testRequestsTheTranslatedPage(): void
    {
        $http  = new FakeHttp(['Help4.x:Articles/de' => self::parseResponse('Help4.x:Articles/de', 'German')]);
        $model = $this->createModel($http, 'Help4.x:Articles', 'de');

        $this->assertSame('German', $model->getPage());
        $this->assertSame(['Help4.x:Articles/de'], $http->getRequestedPages());

        parse_str((string) parse_url($http->requests[0], PHP_URL_QUERY), $query);

        $this->assertSame('parse', $query['action']);
        $this->assertSame('json', $query['format']);
        $this->assertStringStartsWith('https://docs.joomla.org/api.php?', $http->requests[0]);
    }

    public function testFallsBackToEnglishIfThereIsNoTranslation(): void
    {
        $http  = new FakeHttp(['Help4.x:Articles' => self::parseResponse('Help4.x:Articles', 'English')]);
        $model = $this->createModel($http, 'Help4.x:Articles', 'de');

        $this->assertSame('English', $model->getPage());
        $this->assertSame(['Help4.x:Articles/de', 'Help4.x:Articles'], $http->getRequestedPages());
    }

    public function testMissingPagesThrowA404Error(): void
    {
        $model = $this->createModel(new FakeHttp([]), 'Help4.x:Missing', 'de');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(404);

        $model->getPage();
    }

    public function testInvalidApiResponsesThrowAnError(): void
    {
        $model = $this->createModel(new FakeHttp(['Broken/en' => '<html>Bad Gateway</html>']), 'Broken');

        $this->expectException(\RuntimeException::class);

        $model->getPage();
    }

    #[DataProvider('titleProvider')]
    public function testTitlesAreSentUnchanged(string $title): void
    {
        $http  = new FakeHttp(["$title/en" => self::parseResponse($title, 'Body')]);
        $model = $this->createModel($http, $title);

        $this->assertSame('Body', $model->getPage());
        $this->assertSame(["$title/en"], $http->getRequestedPages());
    }

    public static function titleProvider(): array
    {
        return [
            'space'       => ['Main Page'],
            'umlaut'      => ['Help:Über'],
            'plus'        => ['A+B'],
            'percent'     => ['50% off'],
            'parentheses' => ['Foo (bar)'],
        ];
    }

    public function testFollowsRedirectsInTheRequestedLanguage(): void
    {
        $http = new FakeHttp([
            'Old/de'      => self::parseResponse('Old/de', '<div class="redirectMsg"><ul class="redirectText"><li><a href="/New_Page#Section" title="New Page">New Page</a></li></ul></div>'),
            'New_Page/de' => self::parseResponse('New_Page/de', 'German target'),
        ]);
        $model = $this->createModel($http, 'Old', 'de');

        $this->assertSame('German target', $model->getPage());
        $this->assertSame(['Old/de', 'New_Page/de'], $http->getRequestedPages());
    }

    public function testFollowsPercentEncodedRedirectTargets(): void
    {
        $http = new FakeHttp([
            'Old/en'           => self::parseResponse('Old/en', '<ul class="redirectText"><li><a href="/Help:%C3%9Cber_uns">Help:Über uns</a></li></ul>'),
            'Help:Über_uns/en' => self::parseResponse('Help:Über_uns/en', 'Target'),
        ]);
        $model = $this->createModel($http, 'Old');

        $this->assertSame('Target', $model->getPage());
        $this->assertSame(['Old/en', 'Help:Über_uns/en'], $http->getRequestedPages());
    }

    #[DataProvider('displayTitleProvider')]
    public function testTheTitleIsPlainTextWithoutTheHelpVersion(string $displayTitle, string $expected): void
    {
        $model = $this->createModel(new FakeHttp(['P/en' => self::parseResponse('P', 'Body', $displayTitle)]), 'P');
        $model->getPage();

        $this->assertSame($expected, $model->getTitle());
    }

    public static function displayTitleProvider(): array
    {
        return [
            'version 40'          => ['Help40:Articles', 'Articles'],
            'version 4.x'         => ['Help4.x:Articles', 'Articles'],
            'version 310'         => ['Help310:Articles', 'Articles'],
            'version 5.x'         => ['Help5.x:Menus: Edit', 'Menus: Edit'],
            'not at the start'    => ['Using HelpAB: tips', 'Using HelpAB: tips'],
            'help namespace only' => ['Help:Main', 'Help:Main'],
            'HTML'                => ['T &amp; <i>Foo</i>', 'T & Foo'],
            'namespace spans'     => ['<span class="mw-page-title-namespace">Help4.x</span><span class="mw-page-title-separator">:</span><span class="mw-page-title-main">Articles: Options</span>', 'Articles: Options'],
        ];
    }

    #[DataProvider('slugProvider')]
    public function testTheSourcePageSlugOnlyReplacesSpaces(string $title, string $expected): void
    {
        $model = $this->createModel(new FakeHttp(['P/en' => self::parseResponse($title, 'Body')]), 'P');
        $model->getPage();

        $this->assertSame($expected, $model->getPageUrlSlug());
    }

    public static function slugProvider(): array
    {
        return [
            'spaces'      => ['Help4.x:Articles Options', 'Help4.x:Articles_Options'],
            'dashes'      => ['Help:My-dashed-Page', 'Help:My-dashed-Page'],
            'underscores' => ['A__B', 'A__B'],
        ];
    }

    public function testRewritesTheLinksOfThePage(): void
    {
        $html  = (string) file_get_contents(__DIR__ . '/../fixtures/articles.html');
        $model = $this->createModel(new FakeHttp(['Help4.x:Articles/de' => self::parseResponse('Help4.x:Articles', $html)]), 'Help4.x:Articles', 'de');
        $page  = $model->getPage();

        // Links to wiki pages go to the proxy, without Special:MyLanguage
        $this->assertStringContainsString('href="https://help.joomla.org/proxy?keyref=Help4.x:Articles:_Options"', $page);
        $this->assertStringContainsString('href="https://help.joomla.org/proxy?keyref=J4.x:Glossary"', $page);
        $this->assertStringContainsString('href="https://help.joomla.org/proxy?keyref=Help4.x:Articles#Toolbar"', $page);
        $this->assertStringNotContainsString('MyLanguage', $page);

        // Anchors point to the current page
        $this->assertStringContainsString('href="' . self::CURRENT_URL . '#Description"', $page);

        // Relative image and file URLs point to the wiki, absolute ones are unchanged
        $this->assertStringContainsString('src="https://docs.joomla.org/images/thumb/7/7b/Help-4x-Articles-toolbar-en.png/800px-Help-4x-Articles-toolbar-en.png"', $page);
        $this->assertStringContainsString('srcset="https://docs.joomla.org/images/thumb/7/7b/Help-4x-Articles-toolbar-en.png/1200px-Help-4x-Articles-toolbar-en.png 1.5x, https://docs.joomla.org/images/7/7b/Help-4x-Articles-toolbar-en.png 2x"', $page);
        $this->assertStringContainsString('src="https://docs.joomla.org/images/a/a4/Joomla-logo.png"', $page);
        $this->assertStringContainsString('href="https://docs.joomla.org/images/9/9a/Sample-data.zip"', $page);
        $this->assertStringNotContainsString('https://docs.joomla.orghttps://', $page);

        // Links to image description pages and to missing pages are replaced by their content
        $this->assertStringNotContainsString('File:Help-4x-Articles-toolbar-en.png', $page);
        $this->assertStringNotContainsString('redlink=1', $page);
        $this->assertStringContainsString('Some pages don\'t exist yet: Batch and Versions.', $page);

        // External links and the content are unchanged
        $this->assertStringContainsString('href="https://www.joomla.org/"', $page);
        $this->assertStringContainsString('Über die <b>Artikel</b>', $page);
        $this->assertStringContainsString('&lt;?php echo "x"; ?&gt;', $page);
    }
}
