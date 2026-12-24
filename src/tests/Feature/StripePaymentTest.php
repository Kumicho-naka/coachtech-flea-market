<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StripeCheckoutService;
use Database\Seeders\ConditionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Checkout\Session;
use Tests\TestCase;

/**
 * 決済完了後の処理（完了画面・Webhook）のテスト
 * Stripeには接続せず、決済セッションをモックで再現する
 */
class StripePaymentTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_dummy_for_test';

    private $buyer;
    private $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ConditionSeeder::class);

        $this->buyer = User::factory()->create();
        $this->item = Item::factory()->create();
    }

    /**
     * 決済が完了すると、出品者との取引が開始される
     */
    public function testTransactionIsCreatedAfterPayment()
    {
        $this->mockCheckoutSession($this->sessionData());

        $this->visitSuccessPage($this->item)->assertRedirect('/');

        $this->assertDatabaseHas('transactions', [
            'item_id' => $this->item->id,
            'buyer_id' => $this->buyer->id,
            'seller_id' => $this->item->user_id,
            'buyer_completed' => false,
            'seller_completed' => false,
        ]);

        $transaction = Transaction::where('item_id', $this->item->id)->first();
        $this->get("/transaction/{$transaction->id}")->assertStatus(200);
    }

    /**
     * 完了画面とWebhookの両方で処理されても、購入と取引は1件だけ登録される
     */
    public function testPurchaseIsNotDuplicatedByWebhook()
    {
        $this->mockCheckoutSession($this->sessionData());

        $this->visitSuccessPage($this->item);
        $this->postWebhook('checkout.session.completed', $this->sessionData())->assertStatus(200);

        $this->assertDatabaseCount('purchases', 1);
        $this->assertDatabaseCount('transactions', 1);
    }

    /**
     * 未払いのまま完了画面を開いても、購入は成立しない
     */
    public function testUnpaidSessionDoesNotCompletePurchase()
    {
        $this->mockCheckoutSession($this->sessionData(['payment_status' => 'unpaid']));

        $this->visitSuccessPage($this->item)->assertRedirect('/');

        $this->assertNotPurchased($this->item);
    }

    /**
     * コンビニ支払いは申込時点では成立せず、入金の通知で成立する
     */
    public function testKonbiniPurchaseIsCompletedAfterPayment()
    {
        $this->postWebhook('checkout.session.completed', $this->sessionData(['payment_status' => 'unpaid']))
            ->assertStatus(200);
        $this->assertNotPurchased($this->item);

        $this->postWebhook('checkout.session.async_payment_succeeded', $this->sessionData())
            ->assertStatus(200);
        $this->assertDatabaseHas('purchases', ['item_id' => $this->item->id, 'user_id' => $this->buyer->id]);
        $this->assertDatabaseHas('transactions', ['item_id' => $this->item->id, 'buyer_id' => $this->buyer->id]);
        $this->assertTrue($this->item->fresh()->is_sold);
    }

    /**
     * 別の商品の決済情報を使って購入することはできない
     */
    public function testSessionOfAnotherItemIsRejected()
    {
        $expensiveItem = Item::factory()->create();
        $this->mockCheckoutSession($this->sessionData());

        $this->visitSuccessPage($expensiveItem)->assertStatus(403);

        $this->assertNotPurchased($expensiveItem);
    }

    /**
     * 他人の決済情報を使って購入することはできない
     */
    public function testSessionOfAnotherUserIsRejected()
    {
        $otherUser = User::factory()->create();
        $this->mockCheckoutSession($this->sessionData(['metadata' => ['user_id' => (string) $otherUser->id]]));

        $this->visitSuccessPage($this->item)->assertStatus(403);

        $this->assertNotPurchased($this->item);
    }

    /**
     * 署名用シークレットが未設定の場合、Webhookは受け付けない
     */
    public function testWebhookIsRejectedWithoutSecret()
    {
        config(['services.stripe.webhook_secret' => null]);

        $this->postJson('/webhook/stripe', $this->webhookPayload('checkout.session.completed', $this->sessionData()))
            ->assertStatus(400);

        $this->assertNotPurchased($this->item);
    }

    /**
     * 署名が正しくないWebhookは受け付けない
     */
    public function testWebhookWithInvalidSignatureIsRejected()
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);

        $this->postJson(
            '/webhook/stripe',
            $this->webhookPayload('checkout.session.completed', $this->sessionData()),
            ['Stripe-Signature' => 't=' . time() . ',v1=invalid']
        )->assertStatus(400);

        $this->assertNotPurchased($this->item);
    }

    private function assertNotPurchased(Item $item): void
    {
        $this->assertDatabaseMissing('purchases', ['item_id' => $item->id]);
        $this->assertDatabaseMissing('transactions', ['item_id' => $item->id]);
        $this->assertFalse($item->fresh()->is_sold);
    }

    private function sessionData(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'cs_test_dummy',
            'object' => 'checkout.session',
            'payment_status' => 'paid',
            'metadata' => [
                'item_id' => (string) $this->item->id,
                'user_id' => (string) $this->buyer->id,
                'postal_code' => '123-4567',
                'address' => '東京都渋谷区千駄ヶ谷1-2-3',
                'building' => '',
                'payment_method' => 'カード支払い',
            ],
        ], $overrides);
    }

    private function mockCheckoutSession(array $sessionData): void
    {
        $this->mock(StripeCheckoutService::class, function ($mock) use ($sessionData) {
            $mock->shouldReceive('retrieve')->andReturn(Session::constructFrom($sessionData));
        });
    }

    private function visitSuccessPage(Item $item)
    {
        return $this->actingAs($this->buyer)
            ->get("/purchase/{$item->id}/success?session_id=cs_test_dummy");
    }

    private function webhookPayload(string $type, array $sessionData): array
    {
        return [
            'id' => 'evt_dummy',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => $sessionData],
        ];
    }

    /**
     * Stripeと同じ方式で署名したWebhookを送信する
     */
    private function postWebhook(string $type, array $sessionData)
    {
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);

        $payload = json_encode($this->webhookPayload($type, $sessionData));
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", self::WEBHOOK_SECRET);

        return $this->call('POST', '/webhook/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
    }

    /**
     * Stripeのキーが未設定でも500エラーにならず、購入画面に案内を表示する
     */
    public function testErrorMessageIsShownWithoutStripeKey()
    {
        config(['services.stripe.secret' => null]);

        $response = $this->actingAs($this->buyer)->post("/purchase/{$this->item->id}", [
            'payment_method' => 'カード支払い',
            'postal_code' => '123-4567',
            'address' => '東京都渋谷区千駄ヶ谷1-2-3',
        ]);

        $response->assertRedirect("/purchase/{$this->item->id}");
        $response->assertSessionHas('error');
        $this->assertNotPurchased($this->item);
    }
}
