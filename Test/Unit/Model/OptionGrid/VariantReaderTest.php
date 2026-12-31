<?php
/**
 * A configurable's options as TackQuote takes them.
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Model\OptionGrid;

use TackQuote\Quotes\Model\OptionGrid\VariantReader;

class VariantReaderTest extends GridTestCase
{
    private function read(array $children): ?array
    {
        return (new VariantReader($this->type($children), $this->scopeConfig()))->read($this->hoodie());
    }

    public function testOptionsAndValuesKeepTheMerchantsOrderAndUnusedValuesGo(): void
    {
        $got = $this->read(array_reverse($this->children()));

        self::assertSame([
            ['name' => 'Size', 'values' => ['S', 'M']],
            ['name' => 'Color', 'values' => ['Red', 'Blue']],
        ], $got['options'], 'L is not sold; the children came in the other order');
        self::assertSame(
            ['id' => '14', 'name' => 'M / Blue', 'values' => ['M', 'Blue'], 'sku' => 'SKU-14'],
            $got['variants'][0]
        );
        self::assertSame([93 => '2', 94 => '8'], $got['choices'][14], 'what the form would post');
        self::assertSame([14, 13, 12, 11], array_keys($got['products']));
    }

    public function testASoldOutOptionShowsOnlyWhereTheStoreShowsThem(): void
    {
        $children = $this->children();
        $children[] = $this->child(['id' => 15, 'size' => '3', 'color' => '7', 'salable' => false]);

        self::assertArrayNotHasKey(15, $this->read($children)['products']);
        $this->config = ['cataloginventory/options/show_out_of_stock' => '1'];
        self::assertArrayHasKey(15, $this->read($children)['products']);
    }

    public function testADisabledOptionOrOneWithoutAValueIsLeftOut(): void
    {
        $children = $this->children();
        $children[] = $this->child(['id' => 15, 'size' => '3', 'color' => '7', 'status' => 2]);
        $children[] = $this->child(['id' => 16, 'size' => '3']);

        self::assertSame([11, 12, 13, 14], array_keys($this->read($children)['products']));
    }

    public function testAnOptionInTheCartThatIsNoLongerShownIsStillNamed(): void
    {
        $reader = new VariantReader($this->type($this->children()), $this->scopeConfig());
        $options = $reader->read($this->hoodie());
        $line = static function (string $sku, array $choice): array {
            return ['sku' => $sku, 'choice' => $choice];
        };

        self::assertSame([
            ['id' => '15', 'name' => 'L / Red', 'values' => ['L', 'Red'], 'sku' => 'L-RED'],
        ], $reader->beside($options, [
            11 => $line('SKU-11', [93 => '1', 94 => '7']),
            15 => $line('L-RED', [93 => '3', 94 => '7']),
            16 => $line('', [93 => '3', 94 => '7']),
            17 => $line(str_repeat('x', 129), [93 => '3', 94 => '7']),
            18 => $line('GONE', [93 => '4', 94 => '7']),
        ]), 'not one the page shows, one without a usable SKU, or one whose value is gone');
    }

    public function testOneOptionIsNoGridAndNeitherAreTooMany(): void
    {
        self::assertNull($this->read([$this->children()[0]]));

        $many = [];
        for ($id = 1; $id <= VariantReader::MAX_VARIANTS + 1; $id++) {
            $many[] = $this->child(['id' => $id, 'size' => '1', 'color' => '7']);
        }
        self::assertNull($this->read($many));
    }

    public function testASkuTheServerWouldRefuseIsNotSent(): void
    {
        $children = $this->children();
        $children[0] = $this->child(['id' => 11, 'size' => '1', 'color' => '7', 'sku' => str_repeat('x', 129)]);

        self::assertArrayNotHasKey('sku', $this->read($children)['variants'][0]);
    }
}
