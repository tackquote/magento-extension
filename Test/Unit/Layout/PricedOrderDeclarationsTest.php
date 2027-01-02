<?php
/**
 * The priced order service is declared where Magento looks for it, and is open to nobody else.
 *
 * Mutation proof:
 *   W1 a route of etc/webapi.xml with <resource ref="anonymous"/>  -> testBothRoutesNeedThePermission
 *   W2 the primary key gone from etc/db_schema.xml                 -> testAReferenceIsUnique
 *   W3 the carrier code changed in etc/config.xml                  -> testTheCarrierIsTheOneTheCartNames
 *   W4 the table in etc/db_schema_whitelist.json                   -> testTheTableSurvivesADisabledModule
 *   W5 a module of etc/webapi.xml missing from composer.json       -> testWhatItUsesIsRequired
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Test\Unit\Layout;

use Magento\Framework\Component\ComponentRegistrar;
use Magento\Framework\Setup\Declaration\Schema\Diff\Diff;
use Magento\Framework\Setup\Declaration\Schema\Dto\Table;
use Magento\Framework\Setup\Declaration\Schema\ElementHistory;
use Magento\Framework\Setup\Declaration\Schema\ElementHistoryFactory;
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

    /**
     * Magento's own Diff, with this module's files as it finds them for a disabled module too.
     */
    public function testTheTableSurvivesADisabledModule(): void
    {
        $modules = $this->createMock(ComponentRegistrar::class);
        $modules->method('getPaths')->willReturn([self::ROOT]);
        $histories = $this->getMockBuilder(ElementHistoryFactory::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['create'])
            ->getMock();
        $histories->method('create')->willReturnCallback(function (): ElementHistory {
            return $this->createMock(ElementHistory::class);
        });
        $table = $this->createMock(Table::class);
        $table->method('getName')->willReturn('tackquote_priced_order');
        $table->method('getNameWithoutPrefix')->willReturn('tackquote_priced_order');
        $diff = new Diff($modules, $histories, ['tackquote_priced_order' => 0], ['drop_table' => 'drop_table']);

        $diff->register($table, 'drop_table', $table);
        self::assertEmpty($diff->getAll(), 'switching the module off must not forget the orders');
        $diff->register($table, 'create_table');
        self::assertNotEmpty($diff->getAll(), 'it is still created');
    }

    public function testWhatItUsesIsRequired(): void
    {
        $json = (string) file_get_contents(self::ROOT . '/composer.json');
        $required = json_decode($json, true, 16, JSON_THROW_ON_ERROR)['require'];

        self::assertArrayHasKey('magento/module-webapi', $required);
        self::assertArrayHasKey('magento/module-directory', $required);
    }

    public function testTheCarrierIsTheOneTheCartNames(): void
    {
        $carrier = $this->xml('etc/config.xml')->default->carriers->{AgreedShipping::CODE};

        self::assertSame(AgreedShipping::class, (string) $carrier->model);
        self::assertSame('1', (string) $carrier->active);
        self::assertStringNotContainsString('_', AgreedShipping::CODE, 'Magento splits carrier_method at the first _');
    }
}
