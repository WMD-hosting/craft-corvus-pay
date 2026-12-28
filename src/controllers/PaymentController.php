<?php

namespace wmd\craftcorvuspay\controllers;

use Craft;
use craft\commerce\elements\Order;
use craft\commerce\Plugin as Commerce;
use craft\commerce\records\Transaction as TransactionRecord;
use craft\helpers\App;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use wmd\craftcorvuspay\CorvusPay;
use wmd\craftcorvuspay\helpers\Settlement;
use wmd\craftcorvuspay\helpers\Status;
use yii\web\BadRequestHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Post-back endpoints CorvusPay calls after the hosted checkout.
 *
 * Success URL: actions/corvus-pay/payment/success
 * Cancel URL:  actions/corvus-pay/payment/cancel
 */
class PaymentController extends Controller
{
    protected array|int|bool $allowAnonymous = true;
    public $enableCsrfValidation = false;

    /**
     * CorvusPay posts the signed result here. The signature is verified, then
     * the transaction status is read back from the merchant API before the
     * order is marked paid. A repeated post for an order that is already
     * settled records nothing and goes to the return URL.
     */
    public function actionSuccess(): Response
    {
        $this->requirePostRequest();

        $params = $this->signedParams();
        $order = $this->order($params);
        $service = CorvusPay::getInstance()->corvusService;

        $paid = Settlement::withLock(Craft::$app->getMutex(), (int)$order->id, function() use ($order, $params, $service): bool {
            if ($service->isSettled((int)$order->id)) {
                return true;
            }

            $status = $service->checkTransactionStatus($order);
            $paid = Status::isPaid($status, $params);

            $fresh = Commerce::getInstance()->getOrders()->getOrderById((int)$order->id) ?? $order;
            $recorded = $service->record($fresh, array_merge($params, $status), $paid ? TransactionRecord::STATUS_SUCCESS : TransactionRecord::STATUS_FAILED, Status::chargedAmount($status));

            return $paid && $recorded;
        });

        if ($paid === null) {
            return $this->afterLockTimeout($order);
        }

        return $this->redirect($paid ? $this->returnUrl($order) : $this->cancelUrl($order));
    }

    /**
     * The customer abandoned or CorvusPay declined the payment. CorvusPay signs
     * this post like the success one; an unsigned one is refused, so nobody
     * can write failed transactions onto other people's orders.
     */
    public function actionCancel(): Response
    {
        $this->requirePostRequest();

        $params = $this->signedParams();
        $order = $this->order($params);
        $service = CorvusPay::getInstance()->corvusService;

        // A cancel post after the payment went through must not send a paying
        // customer to the cancel page.
        $settled = Settlement::withLock(Craft::$app->getMutex(), (int)$order->id, function() use ($order, $params, $service): bool {
            if ($service->isSettled((int)$order->id)) {
                return true;
            }
            $service->record($order, $params, TransactionRecord::STATUS_FAILED);
            return false;
        });

        if ($settled === null) {
            return $this->afterLockTimeout($order);
        }

        return $this->redirect($settled ? $this->returnUrl($order) : $this->cancelUrl($order));
    }

    /**
     * Another request for this order held the lock for the whole timeout. By
     * then it has usually settled the order; if not, ask for a retry rather
     * than guess.
     */
    private function afterLockTimeout(Order $order): Response
    {
        if (CorvusPay::getInstance()->corvusService->isSettled((int)$order->id)) {
            return $this->redirect($this->returnUrl($order));
        }

        Craft::warning("CorvusPay post-back for order {$order->id} timed out waiting for another one.", __METHOD__);
        throw new HttpException(503, 'The payment for this order is still being processed. Please reload the page.');
    }

    /**
     * The posted parameters without the signature, once the signature checks out.
     */
    private function signedParams(): array
    {
        $params = Craft::$app->getRequest()->getBodyParams();

        if (!CorvusPay::getInstance()->corvusService->verifySignature($params)) {
            throw new BadRequestHttpException('CorvusPay signature does not match.');
        }

        unset($params['signature']);

        return $params;
    }

    private function order(array $params): Order
    {
        $id = (int)($params['order_number'] ?? 0);
        $order = $id ? Order::find()->id($id)->one() : null;

        if (!$order) {
            throw new NotFoundHttpException('Order not found.');
        }

        return $order;
    }

    private function returnUrl(Order $order): string
    {
        $url = (string)$order->returnUrl;
        $settings = CorvusPay::getInstance()->getSettings();

        // Action and component URLs render nothing useful after a POST back.
        if ($url === '' || str_contains($url, '/actions/') || str_contains($url, 'sprig-core/components/render')) {
            $url = (string)App::parseEnv($settings->successUrl);
        }

        return $url !== '' ? $url : UrlHelper::siteUrl();
    }

    private function cancelUrl(Order $order): string
    {
        $url = (string)$order->cancelUrl;

        if ($url === '') {
            $url = (string)App::parseEnv(CorvusPay::getInstance()->getSettings()->failUrl);
        }

        return $url !== '' ? $url : UrlHelper::siteUrl();
    }
}
