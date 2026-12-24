<?php

namespace App\Http\Controllers;

use App\Models\Item;
use App\Models\Purchase;
use App\Models\Transaction;
use App\Http\Requests\PurchaseRequest;
use App\Http\Requests\AddressRequest;
use Illuminate\Http\Request;
use App\Services\StripeCheckoutService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;

class PurchaseController extends Controller
{
    private $stripeCheckout;

    public function __construct(StripeCheckoutService $stripeCheckout)
    {
        $this->middleware('auth')->except(['webhook']);
        $this->stripeCheckout = $stripeCheckout;
    }

    public function show(Item $item)
    {
        if ($item->is_sold || $item->user_id === Auth::id()) {
            return redirect()->route('items.index');
        }

        $user = Auth::user();

        return view('purchase.show', compact('item', 'user'));
    }

    public function store(PurchaseRequest $request, Item $item)
    {
        if ($item->is_sold || $item->user_id === Auth::id()) {
            return redirect()->route('items.index');
        }

        $paymentMethodTypes = $request->payment_method === 'コンビニ支払い'
            ? ['konbini']
            : ['card'];

        $sessionData = [
            'payment_method_types' => $paymentMethodTypes,
            'line_items' => [[
                'price_data' => [
                    'currency' => 'jpy',
                    'product_data' => [
                        'name' => $item->name,
                    ],
                    'unit_amount' => $item->price,
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'success_url' => route('purchase.success', ['item' => $item->id]) . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('purchase.show', $item),
            'metadata' => [
                'item_id' => $item->id,
                'user_id' => Auth::id(),
                'postal_code' => $request->postal_code,
                'address' => $request->address,
                'building' => $request->building ?? '',
                'payment_method' => $request->payment_method,
            ],
        ];

        if ($request->payment_method === 'コンビニ支払い') {
            $sessionData['payment_method_options'] = [
                'konbini' => [
                    'expires_after_days' => 3,
                ],
            ];
        }

        try {
            $session = $this->stripeCheckout->create($sessionData);
        } catch (ApiErrorException $e) {
            // キーの未設定や通信エラーなど
            report($e);

            return redirect()->route('purchase.show', $item)
                ->with('error', '決済画面を開けませんでした。時間をおいて再度お試しください。');
        }

        return redirect($session->url);
    }

    public function success(Item $item, Request $request)
    {
        if (!$request->filled('session_id')) {
            return redirect()->route('items.index')->with('error', '決済情報を確認できませんでした。');
        }

        try {
            $session = $this->stripeCheckout->retrieve($request->session_id);
        } catch (ApiErrorException $e) {
            report($e);

            return redirect()->route('items.index')->with('error', '決済情報を確認できませんでした。');
        }

        // 決済した本人・商品と、完了処理の対象が一致するか確認する
        if (
            (int) $session->metadata->item_id !== $item->id ||
            (int) $session->metadata->user_id !== Auth::id()
        ) {
            abort(403, '決済情報と購入内容が一致しません。');
        }

        // コンビニ支払いは申込時点では未入金のため、入金後にWebhookで購入を確定する
        if ($session->payment_status !== 'paid') {
            return redirect()->route('items.index')
                ->with('success', 'お申し込みを受け付けました。入金の確認後に購入が確定します。');
        }

        if (!$this->completePurchase($item, Auth::id(), $session->metadata)) {
            return redirect()->route('items.index')->with('error', 'この商品はすでに売り切れています。');
        }

        return redirect()->route('items.index')->with('success', '商品を購入しました。');
    }

    public function editAddress(Item $item)
    {
        $user = Auth::user();
        return view('purchase.address', compact('item', 'user'));
    }

    public function updateAddress(AddressRequest $request, Item $item)
    {
        session([
            'purchase_address' => $request->validated()
        ]);

        return redirect()->route('purchase.show', $item);
    }

    /**
     * 購入を確定し、出品者との取引を開始する
     * 決済完了画面とWebhookの両方から呼ばれるため、二重に実行されても1件だけ登録する
     *
     * @return bool このユーザーの購入として成立していればtrue
     */
    private function completePurchase(Item $item, int $userId, $metadata): bool
    {
        return DB::transaction(function () use ($item, $userId, $metadata) {
            // 同時に購入された場合に備えて商品の行をロックする
            $item = Item::lockForUpdate()->findOrFail($item->id);

            $existingPurchase = Purchase::where('item_id', $item->id)->first();

            if ($existingPurchase) {
                return $existingPurchase->user_id === $userId;
            }

            Purchase::create([
                'user_id' => $userId,
                'item_id' => $item->id,
                'payment_method' => $metadata->payment_method,
                'postal_code' => $metadata->postal_code,
                'address' => $metadata->address,
                'building' => ($metadata->building ?? null) ?: null,
            ]);

            $item->update(['is_sold' => true]);

            Transaction::firstOrCreate(
                ['item_id' => $item->id],
                ['buyer_id' => $userId, 'seller_id' => $item->user_id]
            );

            return true;
        });
    }

    public function webhook(Request $request)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $endpointSecret = config('services.stripe.webhook_secret');

        // 署名を検証できない通知は、偽造の可能性があるため受け付けない
        if (!$endpointSecret) {
            Log::error('STRIPE_WEBHOOK_SECRETが未設定のため、Webhookを処理できません。');

            return response()->json(['error' => 'Webhook error'], 400);
        }

        try {
            $event = \Stripe\Webhook::constructEvent($payload, (string) $sigHeader, $endpointSecret);
        } catch (\Exception $e) {
            return response()->json(['error' => 'Webhook error'], 400);
        }

        // カード支払いはcompleted、コンビニ支払いは入金後のasync_payment_succeededで確定する
        $paymentEvents = ['checkout.session.completed', 'checkout.session.async_payment_succeeded'];

        if (in_array($event->type, $paymentEvents, true) && $event->data->object->payment_status === 'paid') {
            $metadata = $event->data->object->metadata;
            $item = Item::find($metadata->item_id);

            if ($item && !$this->completePurchase($item, (int) $metadata->user_id, $metadata)) {
                Log::warning('売り切れ後に決済が完了しました。返金対応が必要です。', [
                    'session_id' => $event->data->object->id,
                    'item_id' => $item->id,
                ]);
            }
        }

        return response()->json(['status' => 'success']);
    }
}
