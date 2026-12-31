<?php
/**
 * The chosen size and color of a configurable product, in words: "Black, S".
 *
 * A cart line of a configurable product carries the product's name for every option, so an order
 * limit on one option has to name it (OrderLimitChecker). The labels are the ones the product
 * page and the size grid show (Model\OptionGrid\VariantReader).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Enforce;

use Magento\Catalog\Model\Product;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Quote\Model\Quote\Item;

class ChosenOption
{
    /**
     * The option of a cart line, or '' for a product without options.
     *
     * @param Item $item
     * @return string
     */
    public function ofItem(Item $item): string
    {
        $product = $item->getProduct();

        return $product instanceof Product && $product->getTypeId() === Configurable::TYPE_CODE
            ? $this->label($product, $item->getBuyRequest()->getData('super_attribute'))
            : '';
    }

    /**
     * The option an add-to-cart form chose, or ''.
     *
     * @param Product $product
     * @param mixed $choice `super_attribute`: attribute id => option id.
     * @return string
     */
    public function label(Product $product, $choice): string
    {
        $type = $product->getTypeId() === Configurable::TYPE_CODE ? $product->getTypeInstance() : null;
        if (!$type instanceof Configurable || !is_array($choice)) {
            return '';
        }
        $labels = [];
        foreach ($type->getConfigurableAttributesAsArray($product) as $attribute) {
            $chosen = (string) ($choice[$attribute['attribute_id']] ?? '');
            foreach ((array) ($attribute['options'] ?? []) as $option) {
                if ($chosen !== '' && (string) ($option['value'] ?? '') === $chosen) {
                    $labels[] = trim((string) ($option['label'] ?? ''));
                }
            }
        }

        return implode(', ', array_filter($labels, 'strlen'));
    }
}
