<?php

namespace Tests;

use App\Services\StripeCheckoutService;
use Stripe\Checkout\Session;

trait MocksStripeCheckout
{
    /**
     * 決済画面の作成から支払い完了までを、Stripeに接続せずに再現する
     * 作成時に渡した購入情報（metadata）が、支払い済みの決済情報として返る
     */
    protected function mockPaidCheckout(): void
    {
        $this->mock(StripeCheckoutService::class, function ($mock) {
            $metadata = [];

            $mock->shouldReceive('create')->once()->andReturnUsing(function ($params) use (&$metadata) {
                $metadata = $params['metadata'];

                return Session::constructFrom([
                    'id' => 'cs_test_dummy',
                    'url' => 'https://checkout.stripe.com/c/pay/cs_test_dummy',
                ]);
            });

            $mock->shouldReceive('retrieve')->with('cs_test_dummy')->andReturnUsing(function () use (&$metadata) {
                return Session::constructFrom([
                    'id' => 'cs_test_dummy',
                    'payment_status' => 'paid',
                    'metadata' => $metadata,
                ]);
            });
        });
    }
}
