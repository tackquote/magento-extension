<?php
/**
 * Which products may show the size and color grid.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Catalog\Model\Product\Option;
use TackQuote\Quotes\Model\Config;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;

class GridConfigTest extends GridTestCase
{
    private function config(bool $list = true): GridConfig
    {
        $config = $this->createMock(Config::class);
        $config->method('isAddToQuoteEnabled')->willReturn($list);

        return new GridConfig($this->scopeConfig(), $config);
    }

    public function testTheGridNeedsItsSwitchAndTheQuoteList(): void
    {
        self::assertFalse($this->config()->isEnabled(1), 'off until the merchant turns it on');
        $this->config = ['tackquote_quotes/option_grid/enabled' => '1'];
        self::assertTrue($this->config()->isEnabled(1));
        self::assertFalse($this->config(false)->isEnabled(1), 'its quote button fills the quote list');
    }

    public function testOnlyAnEnabledConfigurableMayHaveOne(): void
    {
        self::assertTrue($this->config()->possible($this->hoodie()));
        self::assertFalse($this->config()->possible($this->hoodie(['type' => 'simple'])));
        self::assertFalse($this->config()->possible($this->hoodie(['type' => 'bundle'])));
        self::assertFalse($this->config()->possible($this->hoodie(['status' => 2])));
        self::assertFalse($this->config()->possible(null));
    }

    public function testTheProductsOwnSwitchKeepsItOff(): void
    {
        self::assertFalse($this->config()->possible($this->hoodie(['tackquote_no_option_grid' => '1'])));
        self::assertTrue($this->config()->possible($this->hoodie(['tackquote_no_option_grid' => '0'])));
    }

    public function testARequiredCustomOptionKeepsTheUsualForm(): void
    {
        $engraving = function (bool $required): Option {
            $option = $this->createMock(Option::class);
            $option->method('getIsRequire')->willReturn($required);

            return $option;
        };

        self::assertFalse($this->config()->possible(
            $this->hoodie(['options' => [$engraving(false), $engraving(true)]])
        ));
        self::assertTrue($this->config()->possible($this->hoodie(['options' => [$engraving(false)]])));
    }
}
