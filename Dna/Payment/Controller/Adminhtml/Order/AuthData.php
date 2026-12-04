<?php

namespace Dna\Payment\Controller\Adminhtml\Order;

use Dna\Payment\Model\OrderManagement;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * Token for initialising hosted fields when an order is created in the admin.
 */
class AuthData extends Action implements HttpGetActionInterface
{
    const ADMIN_RESOURCE = 'Magento_Sales::create';

    private $orderManagement;
    private $resultJsonFactory;

    public function __construct(Context $context, OrderManagement $orderManagement, JsonFactory $resultJsonFactory)
    {
        parent::__construct($context);
        $this->orderManagement = $orderManagement;
        $this->resultJsonFactory = $resultJsonFactory;
    }

    public function execute()
    {
        $result = $this->resultJsonFactory->create();
        try {
            return $result->setData($this->orderManagement->createDumbAuthData());
        } catch (\Exception $e) {
            return $result->setHttpResponseCode(400)->setData(['message' => $e->getMessage()]);
        }
    }
}
