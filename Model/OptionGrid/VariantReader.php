<?php
/**
 * A configurable product's options as TackQuote takes them.
 *
 * Options and values come in the order the merchant gave them: getConfigurableAttributesAsArray()
 * lists the attributes by their position and each attribute's options by their sort order
 * (Magento\ConfigurableProduct\Model\Product\Type\Configurable). A child is left out where the
 * theme's own form leaves it out: disabled, or not for sale while "Display Out of Stock
 * Products" is off (Magento\ConfigurableProduct\Helper\Data::getOptions()).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class VariantReader
{
    /** Fewest and most options one grid can have (the server's own bounds). */
    public const MIN_VARIANTS = 2;
    public const MAX_VARIANTS = 500;

    private const SHOW_OUT_OF_STOCK = 'cataloginventory/options/show_out_of_stock';

    /**
     * @var Configurable
     */
    private $configurableType;

    /**
     * @var ScopeConfigInterface
     */
    private $scopeConfig;

    /**
     * @param Configurable $configurableType
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(Configurable $configurableType, ScopeConfigInterface $scopeConfig)
    {
        $this->configurableType = $configurableType;
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * The options, or null when they cannot be one grid.
     *
     * `products` holds the children by id, `choices` what the add-to-cart form would post
     * for each (`super_attribute`: attribute id => option id), `labels` what each option id reads.
     *
     * @param Product $product
     * @return array{options: array, variants: array, products: array<int, Product>, choices: array, labels: array}|null
     */
    public function read(Product $product): ?array
    {
        $attributes = [];
        foreach ($this->configurableType->getConfigurableAttributesAsArray($product) as $attribute) {
            $labels = [];
            foreach ((array) ($attribute['options'] ?? []) as $option) {
                $labels[(string) ($option['value'] ?? '')] = $this->text($option['label'] ?? '', 255);
            }
            $attributes[] = [
                'id' => (int) $attribute['attribute_id'],
                'code' => (string) $attribute['attribute_code'],
                'name' => $this->text(($attribute['store_label'] ?? '') ?: ($attribute['label'] ?? ''), 255),
                'labels' => $labels,
            ];
        }
        if ($attributes === []) {
            return null;
        }

        $variants = [];
        $products = [];
        $choices = [];
        $used = [];
        $soldOutShown = $this->scopeConfig->isSetFlag(
            self::SHOW_OUT_OF_STOCK,
            ScopeInterface::SCOPE_STORE,
            $product->getStoreId()
        );
        foreach ((array) $this->configurableType->getUsedProducts($product) as $child) {
            if (!$child instanceof Product) {
                continue;
            }
            $values = [];
            $choice = [];
            foreach ($attributes as $position => $attribute) {
                $value = (string) $child->getData($attribute['code']);
                $label = $attribute['labels'][$value] ?? '';
                if ($value === '' || $label === '') {
                    // It names no box, and the form could not choose it either.
                    continue 2;
                }
                $values[] = $label;
                $choice[$attribute['id']] = $value;
            }
            $id = (int) $child->getId();
            $variant = ['id' => (string) $id, 'name' => $this->text(implode(' / ', $values), 500), 'values' => $values];
            $sku = (string) $child->getSku();
            if ($sku !== '' && mb_strlen($sku) <= 128) {
                $variant['sku'] = $sku;
            }
            // The children the theme's own form offers. Another one that is in the cart: beside().
            if ((int) $child->getStatus() !== Status::STATUS_ENABLED || (!$soldOutShown && !$child->isSalable())) {
                continue;
            }
            foreach (array_values($choice) as $position => $value) {
                $used[$position][$value] = true;
            }
            $variants[] = $variant;
            $products[$id] = $child;
            $choices[$id] = $choice;
        }
        if (count($variants) < self::MIN_VARIANTS || count($variants) > self::MAX_VARIANTS) {
            return null;
        }

        $options = [];
        foreach ($attributes as $position => $attribute) {
            $values = array_intersect_key($attribute['labels'], $used[$position] ?? []);
            $options[] = ['name' => $attribute['name'], 'values' => array_values(array_unique($values))];
        }

        return [
            'options' => $options,
            'variants' => $variants,
            'products' => $products,
            'choices' => $choices,
            'labels' => array_column($attributes, 'labels', 'id'),
        ];
    }

    /**
     * The options in the cart that the page no longer offers (sold out, or disabled).
     *
     * The grid does not draw them, but the cart counts them toward a quantity discount, so the
     * price shown must too. Magento's collection leaves a sold out child away before this class
     * sees it, so they are read from the cart lines.
     *
     * @param array $options read().
     * @param array $chosen CartUnits::of()['chosen'], by child id.
     * @return array[] Variants in the shape of read().
     */
    public function beside(array $options, array $chosen): array
    {
        $variants = [];
        foreach (array_diff_key($chosen, $options['products']) as $id => $line) {
            $values = [];
            foreach ($options['labels'] as $attributeId => $labels) {
                $values[] = $labels[(string) ($line['choice'][$attributeId] ?? '')] ?? '';
            }
            $sku = $line['sku'];
            // Priced by its SKU; an option value the seller deleted names no box.
            if ($sku === '' || mb_strlen($sku) > 128 || in_array('', $values, true)) {
                continue;
            }
            $variants[] = [
                'id' => (string) $id,
                'name' => $this->text(implode(' / ', $values), 500),
                'values' => $values,
                'sku' => $sku,
            ];
        }

        return $variants;
    }

    /**
     * At most `$max` characters of plain text.
     *
     * @param mixed $text
     * @param int $max
     * @return string
     */
    private function text($text, int $max): string
    {
        return mb_substr(trim((string) $text), 0, $max);
    }
}
