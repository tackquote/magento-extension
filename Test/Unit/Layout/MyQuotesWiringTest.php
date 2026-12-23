<?php
/**
 * How the "My Quotes" tab is wired: hidden and 404 while switched off, never in the
 * full-page cache, nothing per-customer kept in a Magento cache, and no value printed
 * unescaped. These are read from the files Magento loads, so they hold without a store.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Layout;

use PHPUnit\Framework\TestCase;

class MyQuotesWiringTest extends TestCase
{
    /** @var string */
    private $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
    }

    private function read(string $relative): string
    {
        $source = file_get_contents($this->root . '/' . $relative);
        self::assertIsString($source, $relative . ' is missing');

        return $source;
    }

    /**
     * PHP source with comments removed, so a scan reads code only.
     */
    private function code(string $relative): string
    {
        $out = '';
        foreach (token_get_all($this->read($relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    public function testTheNavigationLinkShowsOnlyWhileTheTabIsOn(): void
    {
        $xml = simplexml_load_string($this->read('view/frontend/layout/customer_account.xml'));
        $links = $xml->xpath("//block[@name='tackquote-account-navigation-my-quotes-link']");

        self::assertCount(1, $links);
        self::assertSame('tackquote_quotes/forms/enable_my_quotes_tab', (string) $links[0]['ifconfig']);
        $path = $links[0]->xpath("arguments/argument[@name='path']");
        self::assertSame('tackquote/account/quotes', (string) $path[0]);
    }

    public function testThePageIsNeverFullPageCached(): void
    {
        $xml = simplexml_load_string($this->read('view/frontend/layout/tackquote_account_quotes.xml'));
        $blocks = $xml->xpath("//block[@name='tackquote.account.quotes']");

        self::assertCount(1, $blocks);
        self::assertSame('false', (string) $blocks[0]['cacheable']);
        self::assertSame('TackQuote\\Quotes\\Block\\Account\\MyQuotes', (string) $blocks[0]['class']);
        self::assertCount(1, $xml->xpath("//update[@handle='customer_account']"));
    }

    public function testTheControllerRequiresSignInAndAnswers404WhileOff(): void
    {
        $code = $this->code('Controller/Account/Quotes.php');

        self::assertStringContainsString('extends AbstractAccount', $code);
        self::assertStringContainsString('implements HttpGetActionInterface', $code);
        self::assertMatchesRegularExpression(
            "/if \\(!\\\$this->config->isMyQuotesTabEnabled\\([^;]+\\)\\) \\{"
                . "\\s*return [^;]*->forward\\('noroute'\\);/",
            $code
        );
    }

    public function testTheBlockKeepsNothingInACacheAndNamesTheCustomerFromTheSession(): void
    {
        $code = $this->code('Block/Account/MyQuotes.php');

        self::assertSame(0, preg_match('/->save\(|CacheInterface|_cache\b|getCache\(/', $code));
        self::assertStringContainsString('$this->customerSession->getCustomerId()', $code);
        self::assertStringContainsString('$this->client->getMyQuotes(', $code);
        // The request supplies only the cursor, and only through the shape check.
        self::assertSame(1, substr_count($code, 'getRequest()'));
        self::assertStringContainsString(
            '$this->view->cleanCursor($this->getRequest()->getParam(self::CURSOR_PARAM))',
            $code
        );
    }

    public function testEveryPrintedValueInTheTemplateIsEscaped(): void
    {
        $template = $this->read('view/frontend/templates/account/my-quotes.phtml');
        preg_match_all('/<\?=\s*(.*?)\s*\?>/s', $template, $m);

        self::assertGreaterThan(15, count($m[1]), 'too few echoes found: the reader is broken');
        foreach ($m[1] as $echo) {
            self::assertMatchesRegularExpression('/^\$escaper->escape(Html|HtmlAttr|Url)\(/', $echo, $echo);
        }
        self::assertStringContainsString('target="_blank" rel="noopener noreferrer"', $template);
    }
}
