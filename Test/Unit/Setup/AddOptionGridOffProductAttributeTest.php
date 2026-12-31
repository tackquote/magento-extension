<?php
/**
 * The per-product switch that keeps the size and color grid off.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Setup;

use Magento\Catalog\Model\Product;
use Magento\Eav\Setup\EavSetup;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;
use TackQuote\Quotes\Setup\Patch\Data\AddOptionGridOffProductAttribute as Patch;

class AddOptionGridOffProductAttributeTest extends TestCase
{
    public function testItIsAYesNoOnConfigurablesThatChangesNothingByItself(): void
    {
        $definition = Patch::definition();

        self::assertSame(['int', 'boolean', '0', 'configurable', false, false], [
            $definition['type'],
            $definition['input'],
            $definition['default'],
            $definition['apply_to'],
            $definition['required'],
            $definition['visible_on_front'],
        ]);
    }

    public function testItIsAddedAndRemovedUnderTheNameTheGridReads(): void
    {
        $setup = $this->createMock(ModuleDataSetupInterface::class);
        $setup->method('getConnection')->willReturn($this->createMock(AdapterInterface::class));
        $eav = $this->createMock(EavSetup::class);
        $eav->expects(self::once())->method('addAttribute')
            ->with(Product::ENTITY, GridConfig::PRODUCT_ATTRIBUTE, Patch::definition());
        $eav->expects(self::once())->method('removeAttribute')
            ->with(Product::ENTITY, GridConfig::PRODUCT_ATTRIBUTE);
        $factory = $this->createMock(EavSetupFactory::class);
        $factory->method('create')->willReturn($eav);

        $patch = new Patch($setup, $factory);
        $patch->apply();
        $patch->revert();
    }
}
