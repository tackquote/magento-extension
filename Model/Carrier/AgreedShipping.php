<?php
/**
 * Delivery "as agreed on the quote", at no charge, for orders TackQuote places.
 *
 * Magento refuses an order with physical goods that has no delivery method
 * (Magento\Quote\Model\ValidationRules\ShippingMethodValidationRule, 2.4.8). An accepted quote
 * that TackQuote places here has no shipping charge, and none of the store's own methods is known
 * to be free, so the order carries this one. It is never offered in a checkout: it answers only
 * while Model\PricedOrder\Placing says an accepted quote is being placed.
 *
 * The code has no underscore: Magento splits `carrier_method` at the first one
 * (Magento\Sales\Model\Order::getShippingMethod()).
 *
 * @package TackQuote_Quotes
 */

declare(strict_types=1);

namespace TackQuote\Quotes\Model\Carrier;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Quote\Model\Quote\Address\RateRequest;
use Magento\Quote\Model\Quote\Address\RateResult\ErrorFactory;
use Magento\Quote\Model\Quote\Address\RateResult\MethodFactory;
use Magento\Shipping\Model\Carrier\AbstractCarrier;
use Magento\Shipping\Model\Carrier\CarrierInterface;
use Magento\Shipping\Model\Rate\ResultFactory;
use Psr\Log\LoggerInterface;
use TackQuote\Quotes\Model\PricedOrder\Placing;

class AgreedShipping extends AbstractCarrier implements CarrierInterface
{
    /** Carrier code: `carriers/tackquote` in etc/config.xml. */
    public const CODE = 'tackquote';

    /** The one method of this carrier. */
    public const METHOD = 'agreed';

    /**
     * @var string
     */
    protected $_code = self::CODE;

    /**
     * @var ResultFactory
     */
    private $resultFactory;

    /**
     * @var MethodFactory
     */
    private $methodFactory;

    /**
     * @var Placing
     */
    private $placing;

    /**
     * @param ScopeConfigInterface $scopeConfig
     * @param ErrorFactory $rateErrorFactory
     * @param LoggerInterface $logger
     * @param ResultFactory $resultFactory
     * @param MethodFactory $methodFactory
     * @param Placing $placing
     * @param array $data
     */
    public function __construct(
        ScopeConfigInterface $scopeConfig,
        ErrorFactory $rateErrorFactory,
        LoggerInterface $logger,
        ResultFactory $resultFactory,
        MethodFactory $methodFactory,
        Placing $placing,
        array $data = []
    ) {
        parent::__construct($scopeConfig, $rateErrorFactory, $logger, $data);
        $this->resultFactory = $resultFactory;
        $this->methodFactory = $methodFactory;
        $this->placing = $placing;
    }

    /**
     * Offer the free method, only while an accepted quote is being placed.
     *
     * @param RateRequest $request
     * @return \Magento\Shipping\Model\Rate\Result|bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function collectRates(RateRequest $request)
    {
        if (!$this->placing->isOn()) {
            return false;
        }

        $method = $this->methodFactory->create();
        $method->setCarrier(self::CODE);
        $method->setCarrierTitle($this->getConfigData('title'));
        $method->setMethod(self::METHOD);
        $method->setMethodTitle($this->getConfigData('name'));
        $method->setPrice(0);
        $method->setCost(0);

        $result = $this->resultFactory->create();
        $result->append($method);

        return $result;
    }

    /**
     * The methods of this carrier, by code.
     *
     * None outside an accepted quote, so the lists in the admin that name every method
     * (Magento\Shipping\Model\Config\Source\Allmethods) leave it out.
     *
     * @return array
     */
    public function getAllowedMethods()
    {
        if (!$this->placing->isOn()) {
            return [];
        }

        return [self::METHOD => $this->getConfigData('name')];
    }
}
