<?php
/**
 * Novalnet payment extension
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Novalnet End User License Agreement
 * that is bundled with this package in the file LICENSE.txt
 *
 * DISCLAIMER
 *
 * If you wish to customize Novalnet payment extension for your needs,
 * please contact technic@novalnet.de for more information.
 *
 * @category   Novalnet
 * @package    Novalnet_Payment
 * @copyright  Copyright (c) Novalnet AG
 * @license    https://www.novalnet.de/payment-plugins/kostenlos/lizenz
 */
namespace Novalnet\Payment\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Novalnet\Payment\Model\Ui\ConfigProvider;
use Novalnet\Payment\Model\Secci;
use Magento\Framework\App\RequestInterface;
use Psr\Log\LoggerInterface;

class PaymentMethodIsActive implements ObserverInterface
{
    /**
     * @var \Magento\Sales\Model\Order
     */
    protected $salesOrderModel;

    /**
     * @var \Novalnet\Payment\Model\NNConfig
     */
    protected $novalnetConfig;

    /**
     * @var \Novalnet\Payment\Helper\Request
     */
    protected $novalnetRequestHelper;

    private $secci;
    private $request;
    private $logger;
    private $adminCcdDecisions = [];

    /**
     * @param \Magento\Sales\Model\Order $salesOrderModel
     * @param \Novalnet\Payment\Model\NNConfig $novalnetConfig
     * @param \Novalnet\Payment\Helper\Request $novalnetRequestHelper
     */
    public function __construct(
        \Magento\Sales\Model\Order $salesOrderModel,
        \Novalnet\Payment\Model\NNConfig $novalnetConfig,
        \Novalnet\Payment\Helper\Request $novalnetRequestHelper,
        Secci $secci,
        RequestInterface $request,
        LoggerInterface $logger
    ) {
        $this->salesOrderModel = $salesOrderModel;
        $this->novalnetConfig = $novalnetConfig;
        $this->novalnetRequestHelper = $novalnetRequestHelper;
        $this->secci = $secci;
        $this->request = $request;
        $this->logger = $logger;
    }

    /**
     * Execute
     *
     * @param Observer $observer
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function execute(Observer $observer)
    {
        $event = $observer->getEvent();
        $methodInstance = $event->getData('method_instance');
        $quote = $event->getData('quote');
        $result = $event->getData('result');
        $paymentMethodCode = $methodInstance->getCode();

        if (strpos($paymentMethodCode, 'novalnet') !== 0) {
            return;
        }


        if (!$quote) {
            return;
        }

        $isAdminOrderCreation = $this->isAdminOrderCreation();
        $adminCcdAvailable = true;
        if ($isAdminOrderCreation && in_array($paymentMethodCode, [
            ConfigProvider::NOVALNET_INVOICE,
            ConfigProvider::NOVALNET_INVOICE_GUARANTEE,
            ConfigProvider::NOVALNET_SEPA_INSTALMENT,
            ConfigProvider::NOVALNET_INVOICE_INSTALMENT
        ], true)) {
            $adminCcdAvailable = $this->isAdminCcdAvailable($quote, $paymentMethodCode);
        }

        if ($result->getData('is_available')) {
            $available = $this->novalnetRequestHelper->validateBasicParams()
                && $this->validateOrdersCount($paymentMethodCode)
                && $this->validateCustomerGroup($paymentMethodCode);
 
            if($paymentMethodCode === ConfigProvider::NOVALNET_PAYPAL && $this->novalnetRequestHelper->getFormattedAmount($quote->getBaseGrandTotal()) <=0 ){
                $available = false;
            }

            if (in_array(
                $paymentMethodCode,
                [
                    ConfigProvider::NOVALNET_SEPA_GUARANTEE,
                    ConfigProvider::NOVALNET_INVOICE_GUARANTEE,
                    ConfigProvider::NOVALNET_SEPA_INSTALMENT,
                    ConfigProvider::NOVALNET_INVOICE_INSTALMENT
                ]
            )) {
                $orderAmount = $this->novalnetRequestHelper->getFormattedAmount($quote->getBaseGrandTotal());
                $countryCode = (!empty($quote->getBillingAddress()->getCountryId())) ? strtoupper($quote->getBillingAddress()->getCountryId()) : ''; // Get country code
                $b2b = (bool) $this->novalnetConfig->getPaymentConfig($paymentMethodCode, 'allow_b2b_customer');
                $force = "";

                if (in_array(
                    $paymentMethodCode,
                    [ConfigProvider::NOVALNET_SEPA_INSTALMENT, ConfigProvider::NOVALNET_INVOICE_INSTALMENT]
                )) {
                    $allcycle = $this->novalnetConfig->getPaymentConfig($paymentMethodCode, 'instalment_cycles');
                    $allcycle = (!empty($allcycle)) ? explode(',', $allcycle) : [];
                    $orderAmount = isset($allcycle[0]) ? ($orderAmount / $allcycle[0]) : $orderAmount;
                } else {
                    $force = $this->novalnetConfig->getPaymentConfig($paymentMethodCode, 'payment_guarantee_force');
                }

                if (!$force && ($orderAmount < 999 || $quote->getBaseCurrencyCode() != 'EUR'
                    || !$this->novalnetConfig->isAllowedCountry($countryCode, $b2b) ||
                    ($this->novalnetRequestHelper->isAdmin() && !$this->checkBillingShippingAreSame($quote)))
                ) {
                    $available = false;
                }
            }

            if (in_array(
                $paymentMethodCode,
                [
                ConfigProvider::NOVALNET_SEPA,
                ConfigProvider::NOVALNET_INVOICE,
                ]
            )) {
                $paymentCode = (!empty($paymentMethodCode) && preg_match('/Sepa/', $paymentMethodCode)) ? ConfigProvider::NOVALNET_SEPA_GUARANTEE : ConfigProvider::NOVALNET_INVOICE_GUARANTEE;
                $force = $this->novalnetConfig->getPaymentConfig($paymentCode, 'payment_guarantee_force');
                $active = $this->novalnetConfig->getPaymentConfig($paymentCode, 'active');
                if ($active && !$force) {
                    $available = false;
                }
            }

            $finalAvailable = $available && $adminCcdAvailable;
            $result->setData('is_available', $finalAvailable);
        }
    }

    private function isAdminOrderCreation()
    {
        $isAdmin = (bool)$this->novalnetRequestHelper->isAdmin();
        $fullAction = (string)$this->request->getFullActionName();
        $route = (string)$this->request->getRouteName();
        $controller = (string)$this->request->getControllerName();
        $matchesAction = strpos($fullAction, 'sales_order_create_') === 0
            || ($route === 'sales' && $controller === 'order_create');


        return $isAdmin && $matchesAction;
    }

    private function isAdminCcdAvailable($quote, $method)
    {
        if ($this->secci->isB2bExempt($quote, $method)) {
            return true;
        }
        $billing = $quote->getBillingAddress();
        $cycle = null;
        if (in_array($method, [ConfigProvider::NOVALNET_INVOICE_INSTALMENT, ConfigProvider::NOVALNET_SEPA_INSTALMENT], true)) {
            $cycles = explode(',', (string)$this->novalnetConfig->getPaymentConfig(
                $method,
                'instalment_cycles',
                $quote->getStoreId()
            ));
            $cycle = trim((string)($cycles[0] ?? ''));
        }
        $key = hash('sha256', json_encode([
            $quote->getId(),
            $quote->getStoreId(),
            $method,
            $quote->getGrandTotal(),
            $quote->getQuoteCurrencyCode(),
            $quote->getCustomerEmail(),
            $billing ? $billing->getData() : [],
            $cycle
        ]));
        $cacheHit = array_key_exists($key, $this->adminCcdDecisions);

        if (!$cacheHit) {
            try {
                $decision = $this->secci->getContract($quote, $method, [], $cycle, 'EVALUATE');
                $this->adminCcdDecisions[$key] = ($decision['type'] ?? null) === 'NON_CCD';
            } catch (\Throwable $exception) {
                $this->logger->warning('Novalnet admin CCD2 eligibility check failed', [
                    'method' => $method,
                    'exception_class' => get_class($exception),
                    'message' => $exception->getMessage()
                ]);
                $this->adminCcdDecisions[$key] = false;
            }
        }
        return $this->adminCcdDecisions[$key];
    }

    /**
     * Check orders count by customer id
     *
     * @param  string $paymentMethodCode
     * @return bool
     */
    public function validateOrdersCount($paymentMethodCode)
    {
        $minOrderCount = $this->novalnetConfig->getPaymentConfig($paymentMethodCode, 'orders_count');
        if ($minOrderCount) {
            if ($this->novalnetRequestHelper->getCustomerSession()->isLoggedIn()) {
                $customerId = $this->novalnetRequestHelper->getCustomerSession()->getCustomer()->getId();
            } elseif ($this->novalnetRequestHelper->isAdmin()) {
                $customerId = $this->novalnetRequestHelper->getAdminCheckoutSession()->getCustomerId();
            } else {
                return false;
            }

            // get orders by customer id
            $ordersCount = $this->salesOrderModel->getCollection()->addFieldToFilter('customer_id', $customerId)
                ->count();
            return ($ordersCount >= trim($minOrderCount));
        } else {
            return true;
        }
    }

    /**
     * Check whether the payment is available for current customer group
     *
     * @param  string $paymentMethodCode
     * @return boolean
     */
    public function validateCustomerGroup($paymentMethodCode)
    {
        // Excluded customer groups from payment configuration
        $excludedGroups = $this->novalnetConfig->getPaymentConfig($paymentMethodCode, 'user_group_excluded');
        if (!$this->novalnetRequestHelper->isAdmin() && !empty($excludedGroups) && strlen($excludedGroups)) {
            $excludedGroups = (!empty($excludedGroups)) ? explode(',', $excludedGroups) : [];
            $customerGroupId = $this->novalnetRequestHelper->getCustomerSession()->getCustomer()->getGroupId();
            if (!$this->novalnetRequestHelper->getCustomerSession()->isLoggedIn()) {
                $customerGroupId = 0;
            }
            return !in_array($customerGroupId, $excludedGroups);
        }

        return true;
    }

    /**
     * Check billing and shipping address are same for guarantee payments
     *
     * @param mixed $quote
     * @return boolean
     */
    public function checkBillingShippingAreSame($quote)
    {
        $billingAddress = $quote->getBillingAddress();
        $shippingAddress = !$quote->getIsVirtual() ? $quote->getShippingAddress() : '';
        $billingStreet = (!empty($billingAddress->getStreet())) ? implode(',', $billingAddress->getStreet()) : '';
        $shippingStreet = (!empty($shippingAddress->getStreet())) ? implode(',', $shippingAddress->getStreet()) : '';
        return ($shippingAddress == '' || (($billingAddress->getCity() == $shippingAddress->getCity())
            && ($billingStreet == $shippingStreet)
            && ($billingAddress->getPostcode() == $shippingAddress->getPostcode())
            && ($billingAddress->getCountry() == $shippingAddress->getCountry()))
        );
    }
}
