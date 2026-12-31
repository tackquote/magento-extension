<?php
/**
 * Adds the "No size grid" flag to products.
 *
 * Yes keeps the size and color grid (Model\OptionGrid) off one configurable product while it
 * is on for the store. Modelled on AddQuoteOnlyProductAttribute.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Setup\Patch\Data;

use Magento\Catalog\Model\Product;
use Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface;
use Magento\Eav\Model\Entity\Attribute\Source\Boolean;
use Magento\Eav\Setup\EavSetupFactory;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use TackQuote\Quotes\Model\OptionGrid\GridConfig;

class AddOptionGridOffProductAttribute implements DataPatchInterface, PatchRevertableInterface
{
    /**
     * @var ModuleDataSetupInterface
     */
    private $moduleDataSetup;

    /**
     * @var EavSetupFactory
     */
    private $eavSetupFactory;

    /**
     * @param ModuleDataSetupInterface $moduleDataSetup
     * @param EavSetupFactory $eavSetupFactory
     */
    public function __construct(ModuleDataSetupInterface $moduleDataSetup, EavSetupFactory $eavSetupFactory)
    {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->eavSetupFactory = $eavSetupFactory;
    }

    /**
     * The attribute definition, public so the unit suite can pin it.
     *
     * `apply_to` keeps the field off products that cannot have a grid.
     *
     * @return array<string, mixed>
     */
    public static function definition(): array
    {
        return [
            'type' => 'int',
            'label' => 'No size grid (TackQuote)',
            'input' => 'boolean',
            'source' => Boolean::class,
            'default' => '0',
            'global' => ScopedAttributeInterface::SCOPE_GLOBAL,
            'group' => AddQuoteOnlyProductAttribute::GROUP,
            'sort_order' => 210,
            'visible' => true,
            'required' => false,
            'user_defined' => true,
            'searchable' => false,
            'filterable' => false,
            'comparable' => false,
            'visible_on_front' => false,
            'used_in_product_listing' => false,
            'unique' => false,
            'apply_to' => 'configurable',
            'note' => 'Yes does not show the TackQuote size and color grid for this product.',
        ];
    }

    /**
     * Add the attribute.
     *
     * @return $this
     */
    public function apply()
    {
        $this->moduleDataSetup->getConnection()->startSetup();

        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $eavSetup->addAttribute(Product::ENTITY, GridConfig::PRODUCT_ATTRIBUTE, self::definition());

        $this->moduleDataSetup->getConnection()->endSetup();

        return $this;
    }

    /**
     * Remove the attribute.
     *
     * @return void
     */
    public function revert()
    {
        $this->moduleDataSetup->getConnection()->startSetup();

        $eavSetup = $this->eavSetupFactory->create(['setup' => $this->moduleDataSetup]);
        $eavSetup->removeAttribute(Product::ENTITY, GridConfig::PRODUCT_ATTRIBUTE);

        $this->moduleDataSetup->getConnection()->endSetup();
    }

    /**
     * Patches this patch depends on.
     *
     * @return string[]
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * Other names this patch was known by.
     *
     * @return string[]
     */
    public function getAliases()
    {
        return [];
    }
}
