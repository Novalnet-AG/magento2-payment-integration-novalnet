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
namespace Novalnet\Payment\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Quote\Model\Quote;
use Novalnet\Payment\Helper\Request;
use Novalnet\Payment\Gateway\Request\AbstractDataBuilder;
use Novalnet\Payment\Model\Ui\ConfigProvider;
use Psr\Log\LoggerInterface;

class Secci
{
    private const REGULATORY_URL = 'https://payport.novalnet.de/v2/regulatory';

    private $config;
    private $requestHelper;
    private $curl;
    private $cartInfoBuilder;
    private $logger;

    public function __construct(
        NNConfig $config,
        Request $requestHelper,
        Curl $curl,
        AbstractDataBuilder $cartInfoBuilder,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->requestHelper = $requestHelper;
        $this->curl = $curl;
        $this->cartInfoBuilder = $cartInfoBuilder;
        $this->logger = $logger;
    }

    public function isSupported($method)
    {
        return in_array($method, [
            ConfigProvider::NOVALNET_INVOICE,
            ConfigProvider::NOVALNET_INVOICE_GUARANTEE,
            ConfigProvider::NOVALNET_INVOICE_INSTALMENT,
            ConfigProvider::NOVALNET_SEPA_INSTALMENT
        ], true);
    }

    private function dueDays($storeId)
    {
        $configured = $this->config->getPaymentConfig(ConfigProvider::NOVALNET_INVOICE, 'due_date', $storeId);
        return ($configured !== null && $configured !== '') ? (int)$configured : 14;
    }

    public function isB2bExempt(Quote $quote, $method, array $checkoutBilling = [])
    {
        if (!$this->isSupported($method)) {
            return false;
        }
        if ($method !== ConfigProvider::NOVALNET_INVOICE &&
            !$this->config->getPaymentConfig($method, 'allow_b2b_customer', $quote->getStoreId())) {
            return false;
        }
        $billing = $quote->getBillingAddress();
        $company = array_key_exists('company', $checkoutBilling)
            ? (string)$checkoutBilling['company']
            : ($billing ? (string)$billing->getCompany() : '');
        return $this->requestHelper->isValidCompanyName($company);
    }

    private function isExempt(Quote $quote, $method, array $checkoutBilling)
    {
        if ($method === ConfigProvider::NOVALNET_INVOICE
            && $this->dueDays($quote->getStoreId()) <= 14
        ) {
            return true;
        }
        return $this->requestHelper->isAdmin() && $this->isB2bExempt($quote, $method, $checkoutBilling);
    }

    private function getRequestData(Quote $quote, $method, array $checkoutBilling = [], $cycle = null, $processingMode = 'EVALUATE')
    {
        $billing = $quote->getBillingAddress();
        $email = trim((string)($checkoutBilling['email'] ?? ''));
        if ($email === '') {
            $email = $billing && $billing->getEmail() ? $billing->getEmail() : $quote->getCustomerEmail();
        }
        $country = strtoupper(trim((string)($checkoutBilling['country'] ?? '')));
        if ($country === '') {
            $country = $billing ? $billing->getCountryId() : '';
        }
        $amount = (int)round((float)$quote->getGrandTotal() * 100);
        $currency = $quote->getQuoteCurrencyCode();
        $dueDays = $this->dueDays($quote->getStoreId());

        $locale = trim((string)($checkoutBilling['lang'] ?? ''));
        if ($locale === '') {
            $locale = (string)$quote->getStore()->getConfig('general/locale/code');
        }
        $lang = strtolower(substr(str_replace('-', '_', $locale), 0, 2));
        if (!preg_match('/^[a-z]{2}$/', $lang)) {
            $lang = $this->requestHelper->getDefaultLanguage();
        }
        $data = [
            'merchant' => [
                'signature' => $this->config->getGlobalConfig('signature', $quote->getStoreId()),
                'tariff' => $this->config->getGlobalConfig('tariff_id', $quote->getStoreId())
            ],
            'transaction' => [
                'currency' => $currency,
                'amount' => $amount,
                'due_date' => date('Y-m-d', strtotime('+' . $dueDays . ' days')),
                'payment_type' => $this->config->getPaymentType($method)
            ],
            'customer' => [
                'billing' => ['country_code' => $country]
            ],
            'custom' => ['lang' => strtoupper($lang)]
        ];
        if ($processingMode === 'GENERATE') {
            $data['customer']['email'] = $email;
        }
        if (in_array($method, [ConfigProvider::NOVALNET_INVOICE_INSTALMENT, ConfigProvider::NOVALNET_SEPA_INSTALMENT], true)) {
            $data['instalment'] = ['interval' => '1m', 'cycles' => (int)$cycle];
        }
        return array_merge($data, $this->cartInfoBuilder->buildCartInfoParams($quote));
    }

    public function getContract(Quote $quote, $method, array $checkoutBilling = [], $cycle = null, $processingMode = 'EVALUATE', $sendEmail = false)
    {
        if (!in_array($processingMode, ['EVALUATE', 'GENERATE'], true) || ($sendEmail && $processingMode !== 'GENERATE')) {
            throw new LocalizedException(__('Invalid CCD2 processing mode.'));
        }
        if (!$this->isSupported($method)) {
            throw new LocalizedException(__('Invalid CCD2 checkout request.'));
        }
        if (!$this->requestHelper->isAdmin() && (!$quote->getId() || !$quote->getIsActive())) {
            throw new LocalizedException(__('Invalid CCD2 checkout request.'));
        }
        if ($this->isExempt($quote, $method, $checkoutBilling)) {
            return $sendEmail ? ['ok' => false] : ['type' => 'NON_CCD'];
        }
        $data = $this->getRequestData($quote, $method, $checkoutBilling, $cycle, $processingMode);

        $data['compliance']['ccd2'] = ['processing_mode' => $processingMode];
        if ($processingMode === 'GENERATE') {
            $data['compliance']['ccd2']['document_type'] = 'SECCI';
            if ($sendEmail) {
                $data['compliance']['ccd2']['send_email'] = 1;
            }
        }
        $this->curl->setHeaders($this->requestHelper->getRequestHeaders(false, $quote->getStoreId()));
        try {
            $this->curl->post(self::REGULATORY_URL, json_encode($data));
            $body = (string)$this->curl->getBody();
            $response = json_decode($body, true);
        } catch (\Exception $e) {
            $this->logger->error('Novalnet CCD2 contract transport failed', ['exception_class' => get_class($e)]);
            throw new LocalizedException(__('Unable to load credit information. Please try again.'));
        }
        if (!is_array($response) || ($response['result']['status'] ?? '') !== 'SUCCESS'
            || (int)($response['result']['status_code'] ?? 0) !== 100
        ) {
            $this->logger->warning('Novalnet CCD2 contract API unsuccessful', [
                'http_status' => (int)$this->curl->getStatus(),
                'result_code' => is_array($response) ? (int)($response['result']['status_code'] ?? 0) : null
            ]);
            throw new LocalizedException(__('Unable to load credit information. Please try again.'));
        }
        $ccd2 = $response['compliance']['ccd2'] ?? [];
        $type = is_array($ccd2) ? ($ccd2['classification'] ?? '') : '';
        
        if (!in_array($type, ['CCD', 'NON_CCD'], true)) {
            throw new LocalizedException(__('Invalid CCD2 classification.'));
        }
        if ($processingMode === 'EVALUATE') {
            return ['type' => $type];
        }
        if ($type === 'NON_CCD') {
            return $sendEmail ? ['ok' => false] : ['type' => 'NON_CCD'];
        }

        $documents = is_array($ccd2['documents'] ?? null) ? $ccd2['documents'] : [];
        $secci = null;
        foreach ($documents as $item) {
            if (is_array($item) && ($item['document_type'] ?? '') === 'SECCI') {
                $secci = $item;
                break;
            }
        }

        if ($secci === null) {
            throw new LocalizedException(__('The credit information document is unavailable.'));
        }
        $document = $secci['document_id'] ?? '';
        $documentUrl = $secci['document_url'] ?? '';
        if ($sendEmail) {
            return ['ok' => true];
        }
        return [
            'type' => 'CCD',
            'documentId' => $document,
            'documentUrl' => $documentUrl,
            'paymentType' => $data['transaction']['payment_type'],
            'billingEmail' => $data['customer']['email'],
            'filename' => substr(preg_replace('~[\\\\/\x00-\x1F\x7F:]+~', '_', $document), 0, 180) . '.pdf'
        ];
    }
}
