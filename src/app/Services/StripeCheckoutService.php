<?php

namespace App\Services;

use Stripe\Checkout\Session;
use Stripe\Stripe;

/**
 * Stripe Checkoutとの通信をまとめたクラス
 * テストではこのクラスをモックに差し替え、Stripeへ接続せずに検証する
 */
class StripeCheckoutService
{
    public function create(array $params): Session
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        return Session::create($params);
    }

    public function retrieve(string $sessionId): Session
    {
        Stripe::setApiKey(config('services.stripe.secret'));

        return Session::retrieve($sessionId);
    }
}
