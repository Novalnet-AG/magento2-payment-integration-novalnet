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
namespace Novalnet\Payment\Controller\Secci;

use Magento\Framework\App\Action\Action;
use Magento\Framework\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Checkout\Model\Session;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use Novalnet\Payment\Model\Secci;
use Psr\Log\LoggerInterface;

class Contract extends Action implements HttpPostActionInterface
{
    private $checkoutSession;
    private $secci;
    private $jsonFactory;
    private $logger;

    public function __construct(
        Context $context,
        Session $checkoutSession,
        Secci $secci,
        JsonFactory $jsonFactory,
        LoggerInterface $logger
    ) {
        parent::__construct($context);
        $this->checkoutSession = $checkoutSession;
        $this->secci = $secci;
        $this->jsonFactory = $jsonFactory;
        $this->logger = $logger;
    }

    public function execute()
    {
        $result = $this->jsonFactory->create();
        try {
            $method = (string)$this->getRequest()->getParam('payment_method');
            return $result->setData($this->secci->getContract($this->checkoutSession->getQuote(), $method, [
                'email' => $this->getRequest()->getParam('billing_email'),
                'country' => $this->getRequest()->getParam('billing_country'),
                    'company' => $this->getRequest()->getParam('billing_company'),
                    'lang' => $this->getRequest()->getParam('lang')
            ], $this->getRequest()->getParam('instalment_cycle'), (string)$this->getRequest()->getParam('processing_mode', 'EVALUATE')));
        } catch (LocalizedException $e) {
            return $result->setHttpResponseCode(400)->setData(['error' => $e->getMessage()]);
        } catch (\Exception $e) {
            $this->logger->error('CCD2 contract request failed', ['exception_class' => get_class($e)]);
            return $result->setHttpResponseCode(503)->setData(['error' => __('Unable to load credit information.')]);
        }
    }
}
