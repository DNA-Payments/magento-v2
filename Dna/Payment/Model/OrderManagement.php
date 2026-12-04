<?php
/**
 * Copyright © Magento, Inc. All rights reserved.
 * See COPYING.txt for license details.
 */
declare(strict_types=1);

namespace Dna\Payment\Model;

use Dna\Payment\Gateway\Config\Config;
use Dna\Payment\Helper\DnaAnalytics;
use Dna\Payment\Model\Config as ModelConfig;
use DNAPayments\DNAPayments;
use DNAPayments\Util\RequestException;
use Magento\Checkout\Model\Session;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Session\SessionManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Payment\Transaction;
use Magento\Sales\Model\OrderFactory;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Vault\Api\PaymentTokenRepositoryInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Vault\Api\Data\PaymentTokenFactoryInterface;
use Magento\Vault\Model\PaymentTokenManagement;
use Dna\Payment\Helper\DnaLogger;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Framework\Session\Generic as SessionManager;
use Magento\Quote\Model\QuoteIdMaskFactory;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Api\Data\CartInterface;


/**
 * Guest payment information management model.
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class OrderManagement implements \Dna\Payment\Api\OrderManagementInterface
{
    private static $ccMapper = [
        'americanexpress' => 'AE',
        'amex' => 'AE',
        'amex_cpc' => 'AE',
        'diners' => 'DN',
        'dinersclub' => 'DN',
        'discover' => 'DI',
        'jcb' => 'JCB',
        'maestro' => 'MI',
        'uk_maestro' => 'MI',
        'mastercard' => 'MC',
        'mastercard_one' => 'MC',
        'mastercard_debit' => 'MC',
        'visa' => 'VI',
        'visa_atm_only' => 'VI',
        'visa_cpc_mi_only' => 'VI',
        'visa_cpc_vat' => 'VI',
        'visa_debit' => 'VI',
        'visa_electron' => 'VI',
        'visa_purchasing' => 'VI',
        'unionpay' => 'UN',
        'unionpay_amex' => 'UN',
        'unionpay_diners' => 'UN',
        'unionpay_jcb' => 'UN',
        'unionpay_maestro' => 'UN',
        'unionpay_mastercard' => 'UN',
        'unionpay_visa' => 'UN',
    ];


    protected $orderRepository;
    protected $orderFactory;
    protected $checkoutSession;
    protected $config;
    protected $session;
    protected $storeManager;
    protected $urlBuilder;
    protected $backendUrlManager;
    protected $isTestMode;
    protected $dnaPayment;
    protected $storeId;
    protected $paymentTokenRepository;
    protected $paymentTokenFactory;
    protected $encryptor;
    protected $paymentTokenManagement;
    protected $dnaLogger;
    protected $eventManager;
    protected $searchCriteriaBuilder;

    protected $sessionManager;
    protected $quoteIdMaskFactory;
    protected $cartRepository;
    protected $customerSession;
    protected $orderCollectionFactory;
    protected $dnaAnalytics;

    /** @var TransactionStatus */
    private $transactionStatus;

    /** @var \Magento\Framework\App\ResourceConnection */
    private $resourceConnection;


    public function __construct(
        OrderRepositoryInterface        $orderRepository,
        OrderFactory                    $orderFactory,
        Session                         $checkoutSession,
        Config                          $config,
        SessionManagerInterface         $session,
        StoreManagerInterface           $storeManager,
        UrlInterface                    $urlBuilder,
        \Magento\Backend\Model\Url      $backendUrlManager,
        PaymentTokenRepositoryInterface $paymentTokenRepository,
        PaymentTokenFactoryInterface    $paymentTokenFactory,
        EncryptorInterface              $encryptor,
        PaymentTokenManagement          $paymentTokenManagement,
        DnaLogger                       $dnaLogger,
        EventManager                    $eventManager,
        SearchCriteriaBuilder           $searchCriteriaBuilder,
        SessionManager                  $sessionManager,
        QuoteIdMaskFactory              $quoteIdMaskFactory,
        CartRepositoryInterface         $cartRepository,
        CustomerSession                 $customerSession,
        OrderCollectionFactory          $orderCollectionFactory,
        DnaAnalytics                    $dnaAnalytics,
        TransactionStatus               $transactionStatus = null,
        \Magento\Framework\App\ResourceConnection $resourceConnection = null
    )
    {
        $this->orderRepository = $orderRepository;
        $this->orderFactory = $orderFactory;
        $this->checkoutSession = $checkoutSession;
        $this->config = $config;
        $this->session = $session;
        $this->storeManager = $storeManager;
        $this->urlBuilder = $urlBuilder;
        $this->backendUrlManager = $backendUrlManager;
        $this->storeId = $this->session->getStoreId();
        $this->isTestMode = $this->config->getTestMode($this->storeId);
        $this->dnaPayment = new DNAPayments(
            [
                'isTestMode' => $this->isTestMode,
                'scopes' => [
                    'allowHosted' => true,
                    'allowEmbedded' => $this->config->getIntegrationType($this->storeId) == '1'
                ]
            ]
        );
        $this->paymentTokenFactory = $paymentTokenFactory;
        $this->encryptor = $encryptor;
        $this->paymentTokenRepository = $paymentTokenRepository;
        $this->paymentTokenManagement = $paymentTokenManagement;
        $this->dnaLogger = $dnaLogger;
        $this->eventManager = $eventManager;
        $this->searchCriteriaBuilder = $searchCriteriaBuilder;
        $this->sessionManager = $sessionManager;
        $this->quoteIdMaskFactory = $quoteIdMaskFactory;
        $this->cartRepository = $cartRepository;
        $this->customerSession = $customerSession;
        $this->orderCollectionFactory = $orderCollectionFactory;
        $this->dnaAnalytics = $dnaAnalytics;
        $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
        $this->transactionStatus = $transactionStatus ?: $objectManager->get(TransactionStatus::class);
        $this->resourceConnection = $resourceConnection
            ?: $objectManager->get(\Magento\Framework\App\ResourceConnection::class);
    }

    public function getAddress($address)
    {
        if ($address === null) {
            return null;
        }
        $streetLines = $address->getStreet();
        return array(
            'firstName' => $address->getFirstname(),
            'lastName' => $address->getLastname(),
            'addressLine1' => join(" ", $address->getStreet()),
            'postalCode' => $address->getPostcode(),
            'city' => $address->getCity(),
            'region' => $address->getRegion(),
            'phone' => $address->getTelephone(),
            'country' => $address->getCountryId()
        );
    }

    public function getProductTotalAmount(Order $order)
    {
        $productTotal = 0;
        foreach ($order->getAllVisibleItems() as $item_id => $item) {
            $productTotal += round((float)$item->getRowTotal(), 2);
        }

        return $productTotal;
    }

    public function getAmountBreakDown(Order $order)
    {
        $productTotal = round($this->getProductTotalAmount($order), 2);
        $shippingTotal = round((float)$order->getShippingAmount(), 2);
        $taxTotal = round((float)$order->getTaxAmount(), 2);

        // Magento's discount amount already includes the shipping discount, which is sent separately.
        $shippingDiscount = round(abs((float)$order->getShippingDiscountAmount()), 2);
        $itemDiscount = max(0, round(abs((float)$order->getDiscountAmount()) - $shippingDiscount, 2));

        return [
            'itemTotal' => ['totalAmount' => $productTotal],
            'shipping' => ['totalAmount' => $shippingTotal],
            'taxTotal' => ['totalAmount' => $taxTotal],
            'discount' => ['totalAmount' => $itemDiscount],
            'shippingDiscount' => ['totalAmount' => $shippingDiscount]
        ];
    }

    /**
     * Same breakdown as getAmountBreakDown() for an order, built from the quote totals
     * (wallet payments are started before the order exists).
     *
     * @param CartInterface $quote
     * @return array
     */
    public function getQuoteAmountBreakDown(CartInterface $quote)
    {
        // Totals are collected on the shipping address, or on the billing address for a virtual quote.
        $address = $quote->isVirtual() ? $quote->getBillingAddress() : $quote->getShippingAddress();

        // Magento's discount amount already includes the shipping discount, which is sent separately.
        $shippingDiscount = round(abs((float)$address->getShippingDiscountAmount()), 2);
        $itemDiscount = max(0, round(abs((float)$address->getDiscountAmount()) - $shippingDiscount, 2));

        return [
            'itemTotal' => ['totalAmount' => round((float)$quote->getSubtotal(), 2)],
            'shipping' => ['totalAmount' => round((float)$address->getShippingAmount(), 2)],
            'taxTotal' => ['totalAmount' => round((float)$address->getTaxAmount(), 2)],
            'discount' => ['totalAmount' => $itemDiscount],
            'shippingDiscount' => ['totalAmount' => $shippingDiscount]
        ];
    }

    public function getOrderLines(Order $order)
    {
        $orderLines = [];

        foreach ($order->getAllVisibleItems() as $item_id => $item) {
            $product = $item->getProduct();
            $orderLines[] = [
                'reference' => strval($item->getProductId()),
                'name' => $item->getName(),
                'quantity' => (int)$item->getQtyOrdered(),
                'unitPrice' => round((float)$item->getPrice(), 2),
                'imageUrl' => $product->getMediaConfig()->getMediaUrl($product->getImage()),
                'productUrl' => $product->getProductUrl(),
                'totalAmount' => round((float)$item->getRowTotal(), 2)
            ];
        }

        return $orderLines;
    }

    public function getPaymentData($order)
    {
        $billingAddress = $order->getBillingAddress();
        $paymentAction = ModelConfig::normalizePaymentAction($this->config->getPaymentAction($this->storeId));

        $paymentData = [
            'invoiceId' => $order->getIncrementId(),
            'description' => $this->config->getGatewayOrderDescription($this->storeId),
            'amount' => floatval($order->getGrandTotal()),
            'currency' => $order->getOrderCurrencyCode(),
            'paymentSettings' => [
                'terminalId' => $this->isTestMode ? $this->config->getTerminalIdTest($this->storeId) : $this->config->getTerminalId($this->storeId),
                'returnUrl' => $this->config->getBackLink($this->storeId) ? $this->urlBuilder->getUrl($this->config->getBackLink($this->storeId)) : $this->urlBuilder->getUrl('checkout/onepage/success'),
                'failureReturnUrl' => $this->urlBuilder->getUrl('dna/result/failure'),
                'callbackUrl' => $this->getUrl('rest/V1/dna-payment/confirm'),
                'failureCallbackUrl' => $this->getUrl('rest/V1/dna-payment/failure'),
            ],
            'customerDetails' => [
                'email' => $billingAddress->getEmail(),
                'accountDetails' => [
                    'accountId' => $order->getCustomerId() ? $order->getCustomerId() : '',
                ],
                'billingAddress' => $this->getAddress($billingAddress),
                'deliveryDetails' => [
                    'deliveryAddress' => $this->getAddress($order->getShippingAddress()),
                ]
            ],
            'amountBreakdown' => $this->getAmountBreakDown($order),
            'orderLines' => $this->getOrderLines($order),
        ];

        $paymentData['transactionType'] = ModelConfig::getTransactionType($paymentAction);

        return $paymentData;
    }

    public function getUrl($url)
    {
        return $this->storeManager->getStore()->getBaseUrl() . $url;
    }

    public function getAuthData($order)
    {
        return [
            'client_id' => $this->isTestMode ? $this->config->getClientIdTest($this->storeId) : $this->config->getClientId($this->storeId),
            'client_secret' => $this->isTestMode ? $this->config->getClientSecretTest($this->storeId) : $this->config->getClientSecret($this->storeId),
            'terminal' => $this->isTestMode ? $this->config->getTerminalIdTest($this->storeId) : $this->config->getTerminalId($this->storeId),
            'invoiceId' => $order->getIncrementId(),
            'currency' => $order->getOrderCurrencyCode(),
            'amount' => floatval($order->getGrandTotal())
        ];
    }

    /**
     * @return array
     * @throws RequestException
     */
    public function startAndGetOrder()
    {
        $order = $this->checkoutSession->getLastRealOrder();
        $result = $this->dnaPayment->auth($this->getAuthData($order));
        $cards = [];
        $customerId = $order->getCustomerId();
        if ($customerId) {
            $tokens = $this->paymentTokenManagement->getVisibleAvailableTokens($customerId);

            foreach ($tokens as $token) {
                $details = json_decode($token->getTokenDetails() ?: '{}', true);

                if (
                    $token->getPaymentMethodCode() == \Dna\Payment\Model\Config::PAYMENT_CODE &&
                    isset($details['cardholderName']) &&
                    isset($details['cardSchemeId']) &&
                    isset($details['cardSchemeName']) &&
                    isset($details['panStar']) &&
                    isset($details['expirationDate'])
                ) {
                    $encryptedToken = $token->getGatewayToken();
                    $cardTokenId = $this->encryptor->decrypt($encryptedToken);

                    $cards[] = [
                        'merchantTokenId' => $cardTokenId,
                        'cardSchemeId' => $details['cardSchemeId'],
                        'cardSchemeName' => $details['cardSchemeName'],
                        'panStar' => $details['panStar'],
                        'cardName' => $details['cardholderName'],
                        'expiryDate' => $details['expirationDate'],
                    ];
                }
            }
        }

        return [
            'paymentData' => $this->getPaymentData($order),
            'auth' => $result,
            'isTestMode' => $this->isTestMode,
            'integrationType' => $this->config->getIntegrationType($this->storeId),
            'savedCards' => $cards
        ];
    }

    /**
     *
     * @return array
     * @throws RequestException
     * @throws LocalizedException
     */
    public function getDnaPaymentData($orderId)
    {
        $order = Helpers::getOrderInfo($orderId);
        $result = $this->dnaPayment->auth($this->getAuthData($order));
        return [
            'paymentData' => $this->getPaymentData($order),
            'auth' => $result,
            'isTestMode' => $this->isTestMode,
            'integrationType' => $this->config->getIntegrationType($this->storeId),
            'adminOrderViewUrl' => $this->backendUrlManager->getUrl('sales/order/view', ['order_id' => $order->getId()])
        ];
    }

    /**
     *
     * @return array
     * @throws RequestException
     */
    public function getOrderPaymentData($orderId)
    {
        // Only the order placed in this visitor's checkout session.
        $order = $this->checkoutSession->getLastRealOrder();
        if (!$order || !$order->getId() || (int)$order->getId() !== (int)$orderId) {
            throw new AuthorizationException(__('The order is not available.'));
        }
        $result = $this->dnaPayment->auth($this->getAuthData($order));
        return [
            'paymentData' => $this->getPaymentData($order),
            'auth' => $result,
            'isTestMode' => $this->isTestMode,
            'integrationType' => $this->config->getIntegrationType($this->storeId),
        ];
    }

    /**
     * Get payment data for alternative payment methods, i.e. Google Pay / Apple Pay
     * @return array
     * @throws NoSuchEntityException
     * @throws RequestException
     */
    public function getQuotePaymentData($quoteId)
    {
        if ($this->customerSession->isLoggedIn()) {
            $quote = $this->cartRepository->get($quoteId);
            if ((int)$quote->getCustomerId() !== (int)$this->customerSession->getCustomerId()) {
                throw new AuthorizationException(__('The quote is not available.'));
            }
        } else {
            $quoteIdMask = $this->quoteIdMaskFactory->create()->load($quoteId, 'masked_id');
            $quote = $this->cartRepository->get($quoteIdMask->getQuoteId());
        }

        if (!$quote) {
            throw new \Magento\Framework\Exception\NoSuchEntityException(__('Quote not found.'));
        }

        $client_id = $this->isTestMode ? $this->config->getClientIdTest($this->storeId) : $this->config->getClientId($this->storeId);
        $order_id = $this->generateWalletInvoiceId($quote->getId());
        $email    = $this->resolveEmail($quote);

        $authData = $this->dnaPayment->auth(
            [
                'client_id' => $client_id,
                'client_secret' => $this->isTestMode ? $this->config->getClientSecretTest($this->storeId) : $this->config->getClientSecret($this->storeId),
                'terminal' => $this->isTestMode ? $this->config->getTerminalIdTest($this->storeId) : $this->config->getTerminalId($this->storeId),
                'invoiceId' => $order_id,
                'currency' => $quote->getQuoteCurrencyCode(),
                'amount' => floatval($quote->getGrandTotal())
            ]
        );

        $response = [
            'paymentData' => [
                'invoiceId' => $order_id,
                'description' => 'Pay with your credit card via our payment gateway.',
                'amount' => floatval($quote->getGrandTotal()),
                'currency' => $quote->getQuoteCurrencyCode(),
                'paymentSettings' => [
                    'terminalId' => $this->isTestMode ? $this->config->getTerminalIdTest($this->storeId) : $this->config->getTerminalId($this->storeId),
                    'returnUrl' => $this->config->getBackLink($this->storeId) ? $this->urlBuilder->getUrl($this->config->getBackLink($this->storeId)) : $this->urlBuilder->getUrl('checkout/onepage/success'),
                    'failureReturnUrl' => $this->urlBuilder->getUrl('dna/result/failure'),
                    'callbackUrl' => $this->getUrl('rest/V1/dna-payment/confirm'),
                    'failureCallbackUrl' => $this->getUrl('rest/V1/dna-payment/failure'),
                ],
                'customerDetails' => [
                    'email' => $email,
                    'accountDetails' => [
                        'accountId' => $quote->getCustomerId() ? $quote->getCustomerId() : '',
                    ],
                    'billingAddress' => [
                        'firstName' => $quote->getBillingAddress()->getFirstname(),
                        'lastName' => $quote->getBillingAddress()->getLastname(),
                        'addressLine1' => join(" ", $quote->getBillingAddress()->getStreet()),
                        'postalCode' => $quote->getBillingAddress()->getPostcode(),
                        'city' => $quote->getBillingAddress()->getCity(),
                        'region' => $quote->getBillingAddress()->getRegion(),
                        'phone' => $quote->getBillingAddress()->getTelephone(),
                        'country' => $quote->getBillingAddress()->getCountryId()
                    ],
                    'deliveryDetails' => [
                        'deliveryAddress' => [
                            'firstName' => $quote->getShippingAddress()->getFirstname(),
                            'lastName' => $quote->getShippingAddress()->getLastname(),
                            'addressLine1' => join(" ", $quote->getShippingAddress()->getStreet()),
                            'postalCode' => $quote->getShippingAddress()->getPostcode(),
                            'city' => $quote->getShippingAddress()->getCity(),
                            'region' => $quote->getShippingAddress()->getRegion(),
                            'phone' => $quote->getShippingAddress()->getTelephone(),
                            'country' => $quote->getShippingAddress()->getCountryId(),
                        ]
                    ]
                ],
                'amountBreakdown' => $this->getQuoteAmountBreakDown($quote),
                'orderLines' => [],
                'merchantCustomData' => $this->convertDetailsToJSON([
                    'quoteId' => $quote->getId()
                ])
            ],
            'auth' => $authData,
            'isTestMode' => $this->isTestMode,
        ];

        foreach ($quote->getAllVisibleItems() as $item) {
            $product = $item->getProduct();

            $response['paymentData']['orderLines'][] = [
                'reference' => strval($item->getProductId()),
                'name' => $item->getName(),
                // Quote items have qty; qty_ordered exists only on order items.
                'quantity' => (int)$item->getQty(),
                'unitPrice' => round((float)$item->getPrice(), 2),
                'imageUrl' => $product->getMediaConfig()->getMediaUrl($product->getImage()),
                'productUrl' => $product->getProductUrl(),
                'totalAmount' => round((float)$item->getRowTotal(), 2)
            ];
        }

        $paymentAction = ModelConfig::normalizePaymentAction($this->config->getPaymentAction($this->storeId));
        $response['paymentData']['transactionType'] = ModelConfig::getTransactionType($paymentAction);

        return $response;
    }

    /**
     * Resolve customer email for both registered and guest quotes.
     */
    private function resolveEmail(CartInterface $quote) {
        if ($quote->getCustomerId() && $quote->getCustomerEmail()) {
            return $quote->getCustomerEmail();
        }

        $billing = $quote->getBillingAddress();
        if ($billing && $billing->getEmail()) {
            return $billing->getEmail();
        }

        $shipping = $quote->getShippingAddress();
        if ($shipping && $shipping->getEmail()) {
            return $shipping->getEmail();
        }

        if ($quote->getCustomerEmail()) {
            return $quote->getCustomerEmail();
        }

        if ($quote->getCustomer() && $quote->getCustomer()->getEmail()) {
            return $quote->getCustomer()->getEmail();
        }

        $this->dnaLogger->warning('No email found for quote', ['quote_id' => $quote->getId()]);

        return null;
    }


    /**
     * Generate an alphanumeric, Base62-encoded, SHA-256 hash-based order ID
     *
     * @param string $client_id
     * @return string
     */
    /**
     * invoiceId for a wallet payment: 8 random hex characters plus an HMAC of them and the quote ID.
     * DNA signs the invoiceId but not merchantCustomData, so the confirm webhook can check that
     * the quoteId it carries is the one the payment was started for (S5).
     *
     * @param int|string $quoteId
     * @return string
     */
    public function generateWalletInvoiceId($quoteId): string
    {
        $nonce = bin2hex(random_bytes(4));

        return $nonce . $this->walletInvoiceMac($nonce, $quoteId);
    }

    /**
     * @param mixed $invoiceId
     * @param mixed $quoteId
     * @return bool
     */
    private function isWalletInvoiceIdForQuote($invoiceId, $quoteId): bool
    {
        if (!is_string($invoiceId) || strlen($invoiceId) !== 24 || !is_scalar($quoteId)) {
            return false;
        }

        return hash_equals($this->walletInvoiceMac(substr($invoiceId, 0, 8), $quoteId), substr($invoiceId, 8));
    }

    private function walletInvoiceMac(string $nonce, $quoteId): string
    {
        $secret = $this->isTestMode
            ? $this->config->getClientSecretTest($this->storeId)
            : $this->config->getClientSecret($this->storeId);

        return substr(hash_hmac('sha256', $nonce . '|' . $quoteId, (string) $secret), 0, 16);
    }

    public function generateOrderId($client_id): string
    {
        $timestamp = microtime(true);
        $randomBytes = bin2hex(random_bytes(16));
        $dataToHash = $client_id . $timestamp . $randomBytes;

        $hash = hash('sha256', $dataToHash, true);

        $base64Hash = base64_encode($hash);
        $base64Hash = str_replace(['+', '/', '='], '', $base64Hash);

        return substr($base64Hash, 0, 16);
    }

    /**
     * Get dumb auth data for validating
     * @return object
     **/
    public function getDnaDumbAuthData()
    {
        // Only for a visitor who is checking out (active cart with items).
        $quote = $this->checkoutSession->getQuote();
        if (!$quote || !$quote->getId() || !$quote->getIsActive() || !$quote->getItemsCount()) {
            throw new AuthorizationException(__('No active cart.'));
        }

        return $this->createDumbAuthData();
    }

    /**
     * Token for initialising hosted fields (storefront checkout and admin order creation).
     * @return array
     */
    public function createDumbAuthData()
    {
        $auth = $this->dnaPayment->auth([
            'client_id' => $this->isTestMode ? $this->config->getClientIdTest($this->storeId) : $this->config->getClientId($this->storeId),
            'client_secret' => $this->isTestMode ? $this->config->getClientSecretTest($this->storeId) : $this->config->getClientSecret($this->storeId),
            'terminal' => $this->isTestMode ? $this->config->getTerminalIdTest($this->storeId) : $this->config->getTerminalId($this->storeId),
            'invoiceId' => null,
            'currency' => 'GBP',
            'amount' => floatval(1)
        ]);
        return [
            'accessToken' => $auth['access_token'],
            'isTest' => $this->isTestMode,
        ];
    }

    /**
     * Cancel order
     * @param string $orderId
     * @return array
     *
     * @throws LocalizedException
     */
    public function cancelOrder($orderId)
    {
        $order = $this->orderFactory->create()->loadByIncrementId($orderId);

        try {
            $order->cancel()->save();
        } catch (\Exception $e) {
            $this->dnaLogger->logException('Failed to cancel order', $e, [
                'order_id' => $orderId
            ]);

            throw new LocalizedException(__('Failed to cancel order with ID %1', $orderId));
        }

        return [
            'id' => $order->getId()
        ];
    }

    public function setOrderStatus($orderId, $status)
    {
        $order = $this->orderFactory->create()->loadByIncrementId($orderId);
        $order->setState($status);
        $order->setStatus($status);

        try {
            $this->orderRepository->save($order);
        } catch (\Exception $e) {
            $this->dnaLogger->logException('Failed to update order status', $e, [
                'order_id' => $orderId,
                'status' => $status,
            ]);
            throw new LocalizedException(__('Failed to update order ID %1 with status %2', $orderId, $status));
        }
    }

    private static function isDNAPaymentOrder(\Magento\Sales\Model\Order $order)
    {
        $paymentMethodCode = $order->getPayment()->getMethodInstance()->getCode();
        return strpos($paymentMethodCode, 'dna_payment') === 0;
    }

    public static function isPendingPaymentOrder(\Magento\Sales\Model\Order $order)
    {
        return $order->getState() == $order::STATE_PENDING_PAYMENT;
    }

    public static function isClosedPaymentOrder(\Magento\Sales\Model\Order $order)
    {
        return $order->getState() == $order::STATE_CLOSED
            || $order->getState() == $order::STATE_COMPLETE
            || $order->getState() == $order::STATE_PROCESSING;
    }

    private function savePayPalOrderDetail(\Magento\Sales\Model\Order $order, $input, $isAddOrderNode)
    {
        try {
            $orderPayment = $order->getPayment();
            $status = $input['paypalOrderStatus'];
            $captureStatus = $input['paypalCaptureStatus'];
            $reason = isset($input['paypalCaptureStatusReason']) ? $input['paypalCaptureStatusReason'] : null;

            $orderAdditionalStatus = $orderPayment->getAdditionalInformation('paypalOrderStatus');
            $orderAdditionalCaptureStatus = $orderPayment->getAdditionalInformation('paypalCaptureStatus');
            $orderAdditionalCaptureStatusReason = $orderPayment->getAdditionalInformation('paypalCaptureStatusReason');

            if ($isAddOrderNode) {
                $errorText = '';

                if ($orderAdditionalStatus !== $status) {
                    $errorText .= sprintf('DNA Payments paypal status was changed from "%s" to "%s". ', $orderAdditionalStatus, $status);
                }

                if ($orderAdditionalCaptureStatus !== $captureStatus) {
                    if ($errorText === '') {
                        $errorText .= sprintf('DNA Payments paypal capture status was changed from "%s" to "%s". ', $orderAdditionalCaptureStatus, $captureStatus);
                    } else {
                        $errorText .= sprintf('Capture status was changed from "%s" to "%s". ', $orderAdditionalCaptureStatus, $captureStatus);
                    }
                }

                if ($orderAdditionalCaptureStatusReason !== $reason) {
                    if ($errorText === '') {
                        $errorText .= ($reason ? 'DNA Payments paypal capture status reason was changed: ' . $reason . '.' : '');
                    } else {
                        $errorText .= ($reason ? 'Reason:  ' . $reason . '.' : '');
                    }
                }

                if (strlen($errorText) > 0) {
                    $order
                        ->addStatusHistoryComment($errorText)
                        ->setIsCustomerNotified(false)
                        ->save();
                }
            }

            $orderPayment->setAdditionalInformation('paypalOrderStatus', $status);
            $orderPayment->setAdditionalInformation('paypalCaptureStatus', $captureStatus);
            $orderPayment->setAdditionalInformation('paypalCaptureStatusReason', $reason);
            $orderPayment->save();
        } catch (\Magento\Framework\Mail\Exception $exception) {
            $this->dnaLogger->logException('Failed to save PayPal order detail', $exception, [
                'order_id' => $order->getId()
            ]);
        }
    }

    /**
     * Send email about new order.
     * Process mail exception
     *
     * @param string $orderId
     * @return bool
     */
    public function sendEmail($orderId)
    {
        try {
            $order = Helpers::getOrderInfo($orderId);
            $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
            $emailSender = $objectManager->create('\Magento\Sales\Model\Order\Email\Sender\OrderSender');
            $emailSender->send($order, true);
        } catch (\Magento\Framework\Mail\Exception $exception) {
            $this->dnaLogger->logException('Failed to send email for order ID ' . $orderId, $exception);
            return false;
        }
        return true;
    }

    public function sendAnalytics() {
        try {
            if ($this->dnaAnalytics->hasHashChanged()) {
                $authData = $this->createDumbAuthData();
                $this->eventManager->dispatch('dna_payment_analytics_event',
                    [
                        'access_token' => $authData['accessToken'],
                        'is_test_mode' => $this->isTestMode
                    ]
                );
            }
        } catch (\Exception $e) {
            $this->dnaLogger->logException('Failed to dispatch analytics event', $e);
        }
    }

    /**
     * @param string $invoiceId
     * @param string $id
     * @param string $amount
     * @param string $currency
     * @param string $accountId
     * @param string $message
     * @param string $secure3D
     * @param string $rrn
     * @param string $signature
     * @param string $errorCode
     * @param boolean $success
     * @param boolean $settled
     * @param string $paymentMethod
     * @param string $paypalCaptureStatus
     * @param string $paypalCaptureStatusReason
     * @param string $paypalOrderStatus
     * @param string $cardTokenId
     * @param string $cardExpiryDate
     * @param string $cardSchemeId
     * @param string $cardSchemeName
     * @param string $cardPanStarred
     * @param string $storeCardOnFile
     * @param string $cardholderName
     * @param string $merchantCustomData
     * @return void
     * @throws \Exception
     */
    public function confirmOrder(
        $invoiceId,
        $id = null,
        $amount = null,
        $currency = null,
        $accountId = null,
        $message = null,
        $secure3D = null,
        $rrn = null,
        $signature = null,
        $errorCode = null,
        $success = null,
        $settled = null,
        $paymentMethod = null,
        $paypalCaptureStatus = null,
        $paypalCaptureStatusReason = null,
        $paypalOrderStatus = null,
        $cardTokenId = null,
        $cardExpiryDate = null,
        $cardSchemeId = null,
        $cardSchemeName = null,
        $cardPanStarred = null,
        $storeCardOnFile = null,
        $cardholderName = null,
        $merchantCustomData = null
    )
    {
        $secret = $this->isTestMode ? $this->config->getClientSecretTest($this->storeId) : $this->config->getClientSecret($this->storeId);
        $isValidSignature = $this->isValidWebhookSignature([
            'id' => $id,
            'amount' => $amount,
            'currency' => $currency,
            'invoiceId' => $invoiceId,
            'errorCode' => $errorCode,
            'success' => $success,
            'signature' => $signature
        ], $secret);

        $dna_order_number = $invoiceId;
        $merchantCustomDataJson = json_decode($merchantCustomData ?: '{}', true);

        if (isset($merchantCustomDataJson['quoteId'])) {
            $quoteId = $merchantCustomDataJson['quoteId'];

            // quoteId is not signed by DNA: accept it only if the signed invoiceId was issued for it.
            if (!$this->isWalletInvoiceIdForQuote($invoiceId, $quoteId)) {
                $this->dnaLogger->warning('DNA confirm webhook rejected: invoiceId was not issued for this quoteId', [
                    'invoiceId' => $dna_order_number,
                    'quoteId' => is_scalar($quoteId) ? $quoteId : null,
                ]);
                return $invoiceId;
            }

            $orderCollection = $this->orderCollectionFactory->create()
                ->addFieldToFilter('quote_id', $quoteId)
                ->addFieldToFilter('state', ['neq' => \Magento\Sales\Model\Order::STATE_CANCELED])
                ->setOrder('entity_id', \Magento\Framework\Data\Collection::SORT_ORDER_DESC);
            $order = $orderCollection->getFirstItem();

            if (!$order || !$order->getId()) {
                // Only a cancelled order is left: load it so the cancelled-order check below handles it (S6).
                $order = $this->orderCollectionFactory->create()
                    ->addFieldToFilter('quote_id', $quoteId)
                    ->setOrder('entity_id', \Magento\Framework\Data\Collection::SORT_ORDER_DESC)
                    ->getFirstItem();
            }

            if (!$order || !$order->getId()) {
                throw new \Exception('No order found with quote ID: ' . $quoteId);
            }

            $invoiceId = $order->getIncrementId();
        } else {
            $order = Helpers::getOrderInfo($invoiceId);
        }

        if (!$this->isDNAPaymentOrder($order)) {
            return;
        }

        if (!$isValidSignature) {
            $this->dnaLogger->warning('DNA confirm webhook rejected: invalid signature', [
                'invoiceId' => $dna_order_number,
                'orderId' => $order->getIncrementId(),
            ]);
            return $invoiceId;
        }

        if ($success && $order->getState() === Order::STATE_CANCELED) {
            $this->dnaLogger->warning('DNA confirm webhook ignored: order is cancelled, manual review needed', [
                'invoiceId' => $dna_order_number,
                'orderId' => $order->getIncrementId(),
                'transactionId' => $id,
            ]);
            $order
                ->addStatusHistoryComment("DNA Payments reported a successful payment for this cancelled order. Transaction #$id. The order was not reopened, please review it and refund if needed.")
                ->setIsCustomerNotified(false)
                ->save();
            return $invoiceId;
        }

        if ($success) {
            // Same checks as WooCommerce 4.4.2: transaction id required, amount/currency must match the order.
            $this->assertWebhookMatchesOrder($order, $id, $amount, $currency);

            if ($this->isTransactionUsedByAnotherOrder($id, $order)) {
                $this->dnaLogger->warning('DNA confirm webhook rejected: transaction already belongs to another order', [
                    'invoiceId' => $dna_order_number,
                    'orderId' => $order->getIncrementId(),
                    'transactionId' => $id,
                ]);
                return $invoiceId;
            }

            // settled is not signed: ask DNA what state the transaction is in.
            $settled = $this->getSettledFromDna($order, $id, $dna_order_number);
            if ($settled === null) {
                return $invoiceId;
            }
        }

        if ($isValidSignature && $success) {
            try {
                $orderPayment = $order->getPayment();
                $isCompletedOrder = $this->isClosedPaymentOrder($order);

                if (!$isCompletedOrder) {
                    $this->setOrderStatus($invoiceId, Order::STATE_PENDING_PAYMENT);
                    $order = Helpers::getOrderInfo($invoiceId);

                    $orderPayment
                        ->setTransactionId($id)
                        ->addTransaction($settled ? Transaction::TYPE_CAPTURE : Transaction::TYPE_AUTH, null, true)
                        ->setIsTransactionClosed($settled)
                        ->save();

                    $orderPayment->setAdditionalInformation('id', $id);
                    $orderPayment->setAdditionalInformation('dnaOrderNumber', $dna_order_number);
                    $orderPayment->setAdditionalInformation('rrn', $rrn);
                    $orderPayment->setAdditionalInformation('message', $message);
                    $orderPayment->setAdditionalInformation('paymentMethod', $paymentMethod);
                    $orderPayment->setAdditionalInformation(ModelConfig::ORDER_IS_FINISHED_PAYMENT_KEY, $settled ? 'yes' : 'no');
                    if ($settled) {
                        $orderPayment->setBaseAmountAuthorized($order->getBaseTotalDue());
                        $orderPayment->setAmountAuthorized($order->getTotalDue());
                    }
                    $orderPayment->save();
                    if ($settled) {
                        \Dna\Payment\Model\Helpers::invoiceOrder($order, $id);
                        $order
                            ->addStatusHistoryComment("Your payment with DNA Payment is complete. Transaction #$id")
                            ->setIsCustomerNotified(true)
                            ->save();
                    } else {
                        $order
                            ->addStatusHistoryComment("Your payment with DNA Payment is authorized. Transaction #$id")
                            ->setIsCustomerNotified(true)
                            ->save();
                    }

                    if (!empty($paypalCaptureStatus)) {
                        $this->savePayPalOrderDetail($order, [
                            'paypalCaptureStatus' => $paypalCaptureStatus,
                            'paypalCaptureStatusReason' => $paypalCaptureStatusReason,
                            'paypalOrderStatus' => $paypalOrderStatus
                        ], false);
                    }

                    if ($settled) {
                        $this->setOrderStatus($invoiceId, $this->config->getOrderSuccessStatus());
                    } else {
                        $this->setOrderStatus($invoiceId, Order::STATE_PAYMENT_REVIEW);
                    }
                    $this->sendEmail($invoiceId);
                    $this->sendAnalytics();

                    $customerId = $order->getCustomerId();

                    if ($customerId && $paymentMethod == "card") {
                        $integration_type = $this->config->getIntegrationType($this->storeId);

                        if ($integration_type == '2') {
                            $merchantCustomDataJson = json_decode($merchantCustomData ?: '{}', true);

                            if (isset($merchantCustomDataJson['storeCardOnFile'])) {
                                $storeCardOnFile = $merchantCustomDataJson['storeCardOnFile'];
                            }
                        }
                        if ($storeCardOnFile) {
                            $this->saveToken($customerId, $cardholderName, $cardTokenId, $cardSchemeId, $cardSchemeName, $cardPanStarred, $cardExpiryDate);
                        }
                    }
                } else if (!empty($paypalCaptureStatus)) {
                    $this->savePayPalOrderDetail($order, [
                        'paypalCaptureStatus' => $paypalCaptureStatus,
                        'paypalCaptureStatusReason' => $paypalCaptureStatusReason,
                        'paypalOrderStatus' => $paypalOrderStatus
                    ], true);
                }
            } catch (\Magento\Checkout\Exception $e) {
                $this->dnaLogger->logException('Failed to confirm order for invoice ID ' . $invoiceId, $e);
            }
        }
        return $invoiceId;
    }

    /**
     * Strict webhook signature check, done in the module so it does not depend on the SDK version
     * (dnapayments-sdk-php 2.2.x cannot be installed on Magento 2.4.7+ because of its
     * symfony/deprecation-contracts 2.5.3 requirement).
     *
     * @param array $data
     * @param mixed $secret
     * @return bool
     */
    private function isValidWebhookSignature(array $data, $secret)
    {
        if (!is_string($secret) || $secret === ''
            || !isset($data['signature']) || !is_string($data['signature']) || $data['signature'] === '') {
            return false;
        }

        $string = ($data['id'] ?? '') . ($data['amount'] ?? '') . ($data['currency'] ?? '')
            . ($data['invoiceId'] ?? '') . ($data['errorCode'] ?? '') . json_encode($data['success'] ?? null);
        $expected = base64_encode(hash_hmac('sha256', $string, $secret, true));

        return hash_equals($expected, $data['signature']);
    }

    /**
     * Reject a success webhook whose transaction id, amount or currency do not match the order.
     *
     * @param Order $order
     * @param mixed $id
     * @param mixed $amount
     * @param mixed $currency
     * @return void
     * @throws \Exception
     */
    /**
     * @param mixed $id
     * @param Order $order
     * @return bool
     */
    private function isTransactionUsedByAnotherOrder($id, Order $order): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_payment_transaction'), ['order_id'])
            ->where('txn_id = ?', (string) $id)
            ->where('order_id != ?', (int) $order->getId())
            ->limit(1);

        return (bool) $connection->fetchOne($select);
    }

    /**
     * true for a captured payment (CHARGE), false for an authorisation (AUTH), null when the webhook
     * must not be applied (unknown transaction, data that does not match, other states).
     *
     * @throws \Magento\Framework\Webapi\Exception 503 when DNA cannot be asked; the order stays pending.
     */
    private function getSettledFromDna(Order $order, $id, $dnaInvoiceId)
    {
        $context = ['orderId' => $order->getIncrementId(), 'transactionId' => $id];

        try {
            $transaction = $this->transactionStatus->getTransaction($order, $id);
        } catch (\Throwable $e) {
            $this->dnaLogger->error('DNA confirm webhook: DNA API unavailable, order left pending', $context + [
                'error' => $e->getMessage(),
            ]);
            throw new \Magento\Framework\Webapi\Exception(__('Payment status could not be checked. Please retry.'), 0, 503);
        }

        if ($transaction === null) {
            $this->dnaLogger->warning('DNA confirm webhook rejected: DNA does not know this transaction', $context);
            return null;
        }

        $expectedAmount = number_format((float) $order->getGrandTotal(), 2, '.', '');
        $dnaAmount = isset($transaction['amount']) && is_numeric($transaction['amount'])
            ? number_format((float) $transaction['amount'], 2, '.', '')
            : null;

        if ((string) ($transaction['invoiceId'] ?? '') !== (string) $dnaInvoiceId
            || $dnaAmount !== $expectedAmount
            || strtoupper((string) ($transaction['currency'] ?? '')) !== strtoupper((string) $order->getOrderCurrencyCode())
        ) {
            $this->dnaLogger->warning('DNA confirm webhook rejected: DNA transaction does not match the order', $context + [
                'dnaInvoiceId' => $transaction['invoiceId'] ?? null,
                'dnaAmount' => $transaction['amount'] ?? null,
                'dnaCurrency' => $transaction['currency'] ?? null,
            ]);
            return null;
        }

        $state = strtoupper((string) $transaction['transactionState']);
        if ($state === 'CHARGE') {
            return true;
        }
        if ($state === 'AUTH') {
            return false;
        }

        $this->dnaLogger->warning('DNA confirm webhook not applied: unexpected DNA transaction state', $context + [
            'state' => $state,
        ]);
        $order
            ->addStatusHistoryComment("DNA Payments reported a successful payment, but DNA has transaction #$id in state $state. The order was not updated, please review it.")
            ->setIsCustomerNotified(false)
            ->save();

        return null;
    }

    private function assertWebhookMatchesOrder(Order $order, $id, $amount, $currency)
    {
        $reason = null;
        $context = ['orderId' => $order->getIncrementId()];

        $expectedAmount = number_format((float)$order->getGrandTotal(), 2, '.', '');
        $actualAmount = is_numeric($amount) ? number_format((float)$amount, 2, '.', '') : null;
        $expectedCurrency = strtoupper((string)$order->getOrderCurrencyCode());

        if (!is_scalar($id) || is_bool($id) || trim((string)$id) === '') {
            $reason = 'missing transaction id';
        } elseif ($actualAmount === null || $actualAmount !== $expectedAmount) {
            $reason = 'amount mismatch';
            $context += ['expected' => $expectedAmount, 'got' => $amount];
        } elseif (!is_string($currency) || strtoupper($currency) !== $expectedCurrency) {
            $reason = 'currency mismatch';
            $context += ['expected' => $expectedCurrency, 'got' => $currency];
        }

        if ($reason !== null) {
            // Details go to the log only; the response must not reveal order data to the caller.
            $this->dnaLogger->warning('DNA confirm webhook rejected: ' . $reason, $context);
            throw new \Exception('Invalid webhook data');
        }
    }

    /**
     * @param string $invoiceId
     * @param string $id
     * @param string $amount
     * @param string $currency
     * @param string $accountId
     * @param string $message
     * @param string $secure3D
     * @param string $rrn
     * @param string $signature
     * @param string $errorCode
     * @param boolean $success
     * @param boolean $settled
     * @param string $paymentMethod
     * @param string $paypalCaptureStatus
     * @param string $paypalCaptureStatusReason
     * @param string $paypalOrderStatus
     * @return void
     * @throws \Exception
     */
    public function failureOrder(
        $invoiceId,
        $id = null,
        $amount = null,
        $currency = null,
        $accountId = null,
        $message = null,
        $secure3D = null,
        $rrn = null,
        $signature = null,
        $errorCode = null,
        $success = null,
        $settled = null,
        $paymentMethod = null,
        $paypalCaptureStatus = null,
        $paypalCaptureStatusReason = null,
        $paypalOrderStatus = null
    )
    {
        $order = Helpers::getOrderInfo($invoiceId);

        if (!$this->isDNAPaymentOrder($order)) {
            return;
        }

        $orderPayment = $order->getPayment();
        $secret = $this->isTestMode ? $this->config->getClientSecretTest($this->storeId) : $this->config->getClientSecret($this->storeId);

        if ($this->isValidWebhookSignature([
            'id' => $id,
            'amount' => $amount,
            'currency' => $currency,
            'invoiceId' => $invoiceId,
            'errorCode' => $errorCode,
            'success' => $success,
            'settled' => $settled,
            'signature' => $signature
        ], $secret)) {
            $isCompletedOrder = $this->isClosedPaymentOrder($order);

            if (!$isCompletedOrder) {
                $order->addStatusHistoryComment("Your payment with DNA Payment is failed. Transaction #$id");

                $orderPayment
                    ->setTransactionId($id)
                    ->addTransaction(\Magento\Sales\Model\Order\Payment\Transaction::TYPE_CAPTURE, null, true)
                    ->save();

                $orderPayment->setAdditionalInformation('id', $id);
                $orderPayment->setAdditionalInformation('rrn', $rrn);
                $orderPayment->setAdditionalInformation('message', $message);
                $orderPayment->save();

                if (!empty($paypalCaptureStatus)) {
                    $this->savePayPalOrderDetail($order, [
                        'paypalCaptureStatus' => $paypalCaptureStatus,
                        'paypalCaptureStatusReason' => $paypalCaptureStatusReason,
                        'paypalOrderStatus' => $paypalOrderStatus
                    ], false);
                }

                $this->cancelOrder($invoiceId);
            } else if (!empty($paypalCaptureStatus)) {
                $this->savePayPalOrderDetail($order, [
                    'paypalCaptureStatus' => $paypalCaptureStatus,
                    'paypalCaptureStatusReason' => $paypalCaptureStatusReason,
                    'paypalOrderStatus' => $paypalOrderStatus
                ], true);
            }
        }

        return $invoiceId;
    }

    private function saveToken($customerId, $cardholderName, $cardTokenId, $cardSchemeId, $cardType, $maskedCC, $cardExpiryDate)
    {
        $lastFourDigits = substr($maskedCC, -4);
        $tokenDetails = $this->convertDetailsToJSON(
            [
                'type' => $this->getCardTypeCode($cardType),
                'maskedCC' => $lastFourDigits,
                'expirationDate' => $cardExpiryDate,
                'cardSchemeId' => $cardSchemeId,
                'cardSchemeName' => $cardType,
                'panStar' => $maskedCC,
                'cardholderName' => $cardholderName
            ]
        );
        $publicHash = $this->generatePublicHash($customerId, PaymentTokenFactoryInterface::TOKEN_TYPE_CREDIT_CARD, $tokenDetails);

        $searchCriteria = $this->searchCriteriaBuilder
            ->addFilter('customer_id', $customerId)
            ->addFilter('payment_method_code', \Dna\Payment\Model\Config::PAYMENT_CODE)
            ->addFilter('public_hash', $publicHash)
            ->create();

        $paymentTokens = $this->paymentTokenRepository->getList($searchCriteria)->getItems();
        $paymentToken = null;
        if (!empty($paymentTokens) && count($paymentTokens) === 1) {
            foreach ($paymentTokens as $token) {
                $paymentToken = $token;
            }
        } else {
            $paymentToken = $this->paymentTokenFactory->create(
                PaymentTokenFactoryInterface::TOKEN_TYPE_CREDIT_CARD
            );
        }

        $paymentToken->setCustomerId($customerId);
        $paymentToken->setPaymentMethodCode(\Dna\Payment\Model\Config::PAYMENT_CODE);
        $paymentToken->setTokenDetails($tokenDetails);
        $paymentToken->setPublicHash($publicHash);
        $paymentToken->setExpiresAt($this->getExpirationDate($cardExpiryDate));
        $paymentToken->setGatewayToken($this->encryptor->encrypt($cardTokenId));
        $paymentToken->setIsActive(true);
        $paymentToken->setIsVisible(true);

        $this->paymentTokenRepository->save($paymentToken);
    }

    protected function getExpirationDate($expiryDate)
    {
        $dateParts = explode('/', $expiryDate);
        $year = strlen($dateParts[1]) == 2 ? '20' . $dateParts[1] : $dateParts[1];

        return sprintf('%s-%s-01 00:00:00', $year, $dateParts[0]);
    }

    protected function convertDetailsToJSON($details)
    {
        return json_encode($details, JSON_UNESCAPED_UNICODE);
    }

    private function generatePublicHash($customerId, $token_type, $tokenDetails)
    {
        $hashKey = $customerId;

        $hashKey .= \Dna\Payment\Model\Config::PAYMENT_CODE
            . $token_type
            . $tokenDetails;

        return $this->encryptor->getHash($hashKey);
    }

    public static function getCardTypeCode($cardType)
    {
        $cardTypeCode = str_replace([' ', '(', ')'], ['_', '', ''], strtolower($cardType));

        return isset(self::$ccMapper[$cardTypeCode]) ? self::$ccMapper[$cardTypeCode] : null;
    }

    /**
     * Restore the quote after a payment failure so the customer can retry.
     *
     * @param string|null $orderId
     * @return bool
     */
    public function restoreQuote($orderId = null)
    {
        try {
            // Only the order placed in this visitor's checkout session; an orderId sent by the
            // frontend is accepted only when it is that order (entity or increment ID).
            $order = $this->checkoutSession->getLastRealOrder();

            if (!$order || !$order->getId()) {
                return false;
            }

            if ($orderId && (string)$orderId !== (string)$order->getId() && (string)$orderId !== (string)$order->getIncrementId()) {
                $this->dnaLogger->info('restoreQuote: orderId does not match the checkout session order', [
                    'order_id' => $orderId,
                ]);
                return false;
            }

            // Only restore for DNA payment orders in pending_payment state
            $paymentMethod = $order->getPayment() ? $order->getPayment()->getMethod() : '';
            if (strpos($paymentMethod, 'dna_payment') === false) {
                return false;
            }

            if ($order->getState() !== Order::STATE_PENDING_PAYMENT) {
                return false;
            }

            // Cancel ALL pending_payment DNA orders for this quote, not just the last one
            $quoteId = $order->getQuoteId();
            $currentQuote = $this->checkoutSession->getQuote();
            if ($currentQuote
                && $currentQuote->getId()
                && $currentQuote->getIsActive()
                && $currentQuote->getItemsCount() > 0
                && $currentQuote->getId() != $quoteId
            ) {
                $this->dnaLogger->info('OrderManagement::restoreQuote skipped: newer active quote exists', [
                    'order_id' => $order->getIncrementId(),
                    'restore_quote_id' => $quoteId,
                    'current_quote_id' => $currentQuote->getId(),
                ]);
                return false;
            }

            $pendingOrders = $this->orderCollectionFactory->create()
                ->addFieldToFilter('quote_id', $quoteId)
                ->addFieldToFilter('state', Order::STATE_PENDING_PAYMENT);

            foreach ($pendingOrders as $pendingOrder) {
                $pendingPaymentMethod = $pendingOrder->getPayment() ? $pendingOrder->getPayment()->getMethod() : "";
                if (strpos($pendingPaymentMethod, "dna_payment") === false) {
                    continue;
                }

                if ($pendingOrder->canCancel()) {
                    $pendingOrder->cancel();
                    $this->orderRepository->save($pendingOrder);
                    $this->dnaLogger->info('Canceled pending_payment order during restoreQuote', [
                        'order_id' => $pendingOrder->getIncrementId()
                    ]);
                }
            }

            return $this->restoreQuoteById($quoteId, $order->getIncrementId());
        } catch (\Exception $e) {
            $this->dnaLogger->logException('Failed to restore quote', $e);
        }
        return false;
    }

    /**
     * Restore a specific quote by its ID.
     *
     * @param int $quoteId
     * @param string $lastRealOrderId
     * @return bool
     */
    private function restoreQuoteById($quoteId, $lastRealOrderId)
    {
        try {
            $quote = $this->cartRepository->get($quoteId);
            if ($quote->getId() && !$quote->getIsActive()) {
                $quote->setIsActive(1)->setReservedOrderId(null);
                $this->cartRepository->save($quote);
                $this->checkoutSession->replaceQuote($quote)->setLastRealOrderId($lastRealOrderId);
                $this->dnaLogger->info('OrderManagement::restoreQuoteById restored quote', [
                    'quote_id' => $quote->getId(),
                    'last_real_order_id' => $lastRealOrderId,
                ]);
                return true;
            }
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            $this->dnaLogger->logException('Quote not found for restoreQuoteById, quoteId=' . $quoteId, $e);
        } catch (\Exception $e) {
            $this->dnaLogger->logException('Failed restoreQuoteById, quoteId=' . $quoteId, $e);
        }
        return false;
    }
}
