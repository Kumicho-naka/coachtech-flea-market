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

        $session = $this->stripeCheckout->create($sessionData);

        return redirect($session->url);
    }

    public function success(Item $item, Request $request)
    {
        if ($request->has('session_id')) {
            $session = $this->stripeCheckout->retrieve($request->session_id);

            if ($session->payment_status === 'paid' || $session->payment_status === 'unpaid') {
                $metadata = $session->metadata;

                $this->completePurchase($item, Auth::id(), $metadata);
            }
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
                'building' => $metadata->building ?: null,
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

        try {
            if ($endpointSecret) {
                $event = \Stripe\Webhook::constructEvent($payload, $sigHeader, $endpointSecret);
            } else {
                $event = json_decode($payload);
            }
        } catch (\Exception $e) {
            return response()->json(['error' => 'Webhook error'], 400);
        }

        // checkout.session.completedイベント
        if ($event->type === 'checkout.session.completed') {
            $session = $event->data->object;
            $metadata = $session->metadata;

            $item = Item::find($metadata->item_id);

            if ($item) {
                $this->completePurchase($item, (int) $metadata->user_id, $metadata);
            }
        }

        return response()->json(['status' => 'success']);
    }
}
