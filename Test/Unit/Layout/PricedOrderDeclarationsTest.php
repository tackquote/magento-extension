<?php
/**
 * The priced order service is declared where Magento looks for it, and is open to nobody else.
 *
 * Mutation proof:
 *   W1 a route of etc/webapi.xml with <resource ref="anonymous"/>  -> testBothRoutesNeedThePermission
 *   W2 the primary key gone from etc/db_schema.xml                 -> testAReferenceIsUnique
 *   W3 the carrier code changed in etc/config.xml                  -> testTheCarrierIsTheOneTheCartNames
 *   W4 a column missing from etc/db_schema_whitelist.json          -> testTheWhitelistNamesEveryColumn
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Layout;

use PHPUnit\Framework\TestCase;
use TackQuote\Quotes\Api\PricedOrderManagementInterface;
use TackQuote\Quotes\Model\Carrier\AgreedShipping;

/**
 * @coversNothing
 */
class PricedOrderDeclarationsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    private const PERMISSION = 'TackQuote_Quotes::priced_orders';

    private function xml(string $relative): \SimpleXMLElement
    {
        $xml = simplexml_load_file(self::ROOT . '/' . $relative);
        self::assertInstanceOf(\SimpleXMLElement::class, $xml, "$relative is not well-formed XML");

        return $xml;
    }

    public function testBothRoutesNeedThePermission(): void
    {
        $routes = $this->xml('etc/webapi.xml')->route;
        self::assertCount(2, $routes);
        foreach ($routes as $route) {
            self::assertSame('/V1/tackquote/priced-orders', (string) $route['url']);
            $resources = [];
            foreach ($route->resources->resource as $resource) {
                $resources[] = (string) $resource['ref'];
            }
            self::assertSame([self::PERMISSION], $resources);
            self::assertSame(PricedOrderManagementInterface::class, (string) $route->service['class']);
            self::assertTrue(method_exists(PricedOrderManagementInterface::class, (string) $route->service['method']));
        }
        self::assertCount(1, $this->xml('etc/acl.xml')->xpath('//resource[@id="' . self::PERMISSION . '"]') ?: []);
    }

    public function testEveryInterfaceHasItsClass(): void
    {
        foreach (glob(self::ROOT . '/Api/{,Data/}*.php', GLOB_BRACE) ?: [] as $file) {
            $name = 'TackQuote\\Quotes\\Api\\' . (basename(dirname($file)) === 'Data' ? 'Data\\' : '')
                . basename($file, '.php');
            $preference = $this->xml('etc/di.xml')->xpath('/config/preference[@for="' . $name . '"]') ?: [];
            self::assertCount(1, $preference, $name);
            self::assertTrue(is_subclass_of((string) $preference[0]['type'], $name), $name);
        }
    }

    public function testAReferenceIsUnique(): void
    {
        $key = $this->xml('etc/db_schema.xml')->xpath(
            '//table[@name="tackquote_priced_order"]/constraint[@referenceId="PRIMARY"]/column'
        ) ?: [];

        self::assertCount(1, $key);
        self::assertSame('reference', (string) $key[0]['name']);
    }

    public function testTheWhitelistNamesEveryColumn(): void
    {
        $columns = [];
        foreach ($this->xml('etc/db_schema.xml')->table->column as $column) {
            $columns[(string) $column['name']] = true;
        }
        $json = (string) file_get_contents(self::ROOT . '/etc/db_schema_whitelist.json');
        $whitelist = json_decode($json, true, 16, JSON_THROW_ON_ERROR);

        self::assertSame($columns, $whitelist['tackquote_priced_order']['column']);
        self::assertSame(['PRIMARY' => true], $whitelist['tackquote_priced_order']['constraint']);
    }

    public function testTheCarrierIsTheOneTheCartNames(): void
    {
        $carrier = $this->xml('etc/config.xml')->default->carriers->{AgreedShipping::CODE};

        self::assertSame(AgreedShipping::class, (string) $carrier->model);
        self::assertSame('1', (string) $carrier->active);
        self::assertStringNotContainsString('_', AgreedShipping::CODE, 'Magento splits carrier_method at the first _');
    }
}
