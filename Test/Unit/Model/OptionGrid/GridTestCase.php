<?php
/**
 * A Hoodie in S and M, Red and Blue, for the size and color grid's tests.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Type\Price;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Item;
use Magento\Quote\Model\Quote\Item\Option;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

abstract class GridTestCase extends TestCase
{
    protected const HOODIE = 9;

    /** @var array<string, mixed> Store configuration by path. */
    protected $config = [];

    /**
     * An option product. `$data`: id, sku, size, color, price, salable, status, thumbnail.
     *
     * @param array $data
     * @return Product&MockObject
     */
    protected function child(array $data): Product
    {
        $data += ['salable' => true, 'status' => 1, 'price' => 10.0, 'thumbnail' => null];
        $child = $this->getMockBuilder(Product::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getSku', 'getStatus', 'isSalable', 'getPrice', 'getPriceModel', 'getData'])
            ->addMethods(['setCustomerGroupId'])
            ->getMock();
        $child->method('getId')->willReturn((string) $data['id']);
        $child->method('getSku')->willReturn($data['sku'] ?? 'SKU-' . $data['id']);
        $child->method('getStatus')->willReturn($data['status']);
        $child->method('isSalable')->willReturn($data['salable']);
        $child->method('getPrice')->willReturn($data['price']);
        $child->method('getData')->willReturnCallback(static function ($key = '') use ($data) {
            return $data[$key] ?? null;
        });
        $model = $this->createMock(Price::class);
        $model->method('getFinalPrice')->willReturnCallback(static function ($qty) use ($data) {
            // A store tier price: 10 or more on one line cost 1 less each.
            return $data['price'] - ($qty >= 10 ? 1 : 0);
        });
        $child->method('getPriceModel')->willReturn($model);

        return $child;
    }

    /**
     * @return Product[] S Red 11, S Blue 12, M Red 13, M Blue 14.
     */
    protected function children(): array
    {
        return [
            $this->child(['id' => 11, 'size' => '1', 'color' => '7']),
            $this->child(['id' => 12, 'size' => '1', 'color' => '8']),
            $this->child(['id' => 13, 'size' => '2', 'color' => '7', 'price' => 12.0]),
            $this->child(['id' => 14, 'size' => '2', 'color' => '8', 'price' => 12.0]),
        ];
    }

    /**
     * @param Product[] $children
     * @return Configurable&MockObject
     */
    protected function type(array $children): Configurable
    {
        $type = $this->createMock(Configurable::class);
        $type->method('getUsedProducts')->willReturn($children);
        $type->method('getConfigurableAttributesAsArray')->willReturn([
            93 => [
                'attribute_id' => '93',
                'attribute_code' => 'size',
                'label' => 'Size',
                'store_label' => 'Size',
                // The merchant's order, and a size this product does not come in.
                'options' => [
                    ['value' => '1', 'label' => 'S'],
                    ['value' => '2', 'label' => 'M'],
                    ['value' => '3', 'label' => 'L'],
                ],
            ],
            94 => [
                'attribute_id' => '94',
                'attribute_code' => 'color',
                'label' => 'Color',
                'store_label' => '',
                'options' => [['value' => '7', 'label' => 'Red'], ['value' => '8', 'label' => 'Blue']],
            ],
        ]);

        return $type;
    }

    /**
     * @return ScopeConfigInterface&MockObject Reads $this->config.
     */
    protected function scopeConfig(): ScopeConfigInterface
    {
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(function ($path) {
            return $this->config[$path] ?? null;
        });
        $scope->method('isSetFlag')->willReturnCallback(function ($path) {
            return (bool) ($this->config[$path] ?? false);
        });

        return $scope;
    }

    /**
     * @param array $data Magic data and overrides: type, status, options, salable.
     * @return Product&MockObject
     */
    protected function hoodie(array $data = []): Product
    {
        $data += ['type' => 'configurable', 'status' => 1, 'options' => [], 'salable' => true];
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn((string) self::HOODIE);
        $product->method('getName')->willReturn('Hoodie');
        $product->method('getTypeId')->willReturn($data['type']);
        $product->method('getStatus')->willReturn($data['status']);
        $product->method('getOptions')->willReturn($data['options']);
        $product->method('isSalable')->willReturn($data['salable']);
        $product->method('getData')->willReturnCallback(static function ($key = '') use ($data) {
            return $data[$key] ?? null;
        });

        return $product;
    }

    /**
     * A cart line: of the configurable with a chosen child, or of the child on its own.
     *
     * @param int $childId
     * @param float $qty
     * @param array $extra `own` for the child on its own, `custom` with custom options, `data`.
     * @return Item&MockObject
     */
    protected function line(int $childId, float $qty, array $extra = []): Item
    {
        $item = $this->getMockBuilder(Item::class)->disableOriginalConstructor()
            ->onlyMethods(['getOptionByCode', 'getQty', 'getData'])
            ->addMethods(['getProductId'])
            ->getMock();
        $own = !empty($extra['own']);
        $item->method('getProductId')->willReturn($own ? $childId : self::HOODIE);
        $item->method('getQty')->willReturn($qty);
        $item->method('getData')->willReturnCallback(static function ($key = '') use ($extra) {
            return $key === 'additional_data' ? ($extra['data'] ?? null) : null;
        });
        $chosen = $this->createMock(Option::class);
        $chosen->method('getProduct')->willReturn($this->child(['id' => $childId]));
        $choice = $this->getMockBuilder(Option::class)->disableOriginalConstructor()
            ->onlyMethods(['getValue'])->getMock();
        $choice->method('getValue')->willReturn($extra['choice'] ?? '{"93":"1","94":"7"}');
        $item->method('getOptionByCode')->willReturnCallback(
            static function ($code) use ($own, $chosen, $choice, $extra) {
                if ($code === 'option_ids') {
                    return empty($extra['custom']) ? null : $chosen;
                }
                if ($code === 'attributes') {
                    return $own ? null : $choice;
                }

                return $own ? null : $chosen;
            }
        );

        return $item;
    }

    /**
     * @param Item[] $items
     * @return Quote&MockObject
     */
    protected function quote(array $items = []): Quote
    {
        $quote = $this->createMock(Quote::class);
        $quote->method('getAllVisibleItems')->willReturn($items);

        return $quote;
    }
}
