<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ListingStudioOrder;
use App\Models\ListingStudioOrderItem;
use App\Services\LightboxAi\EditAllowance;
use App\Services\ListingStudio\ListingStudioAccountService;
use App\Services\ListingStudio\ListingStudioCatalogService;
use App\Services\ListingStudio\ListingStudioOrderService;
use App\Services\ListingStudio\ListingStudioQuoteService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ListingStudioClientController extends Controller
{
    public function catalog(Request $request, ListingStudioCatalogService $catalog)
    {
        $data = $catalog->present();
        if ($request->attributes->get('is_impersonating')) {
            $data['checkoutAvailable'] = false;
        }

        return $this->json($data);
    }

    public function account(Request $request, ListingStudioAccountService $accounts, EditAllowance $allowance)
    {
        $client = $request->user();
        $account = $accounts->account($client, readOnly: $request->attributes->get('is_impersonating', false));
        // Shared photo generations are counts, separate from subscription credit in cents.
        $account['generationCredits'] = ['sharedRemaining' => $allowance->account($client)['shared_remaining']];

        return $this->json($account);
    }

    public function index(Request $request, ListingStudioAccountService $accounts)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'perPage' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'kind' => ['sometimes', Rule::in(['ai_edit', 'human_revision'])],
            'service' => ['sometimes', Rule::in(array_keys(config('listing-studio.services', [])))],
            'status' => ['sometimes', Rule::in(ListingStudioOrderItem::STATUSES)]]);

        $page = $accounts->orders($request->user(), $data);
        if ($request->attributes->get('is_impersonating')) {
            $page['orders'] = array_map($this->previewOrder(...), $page['orders']);
        }

        return $this->json($page);
    }

    public function transactions(Request $request, ListingStudioAccountService $accounts)
    {
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'perPage' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return $this->json($accounts->transactions($request->user(), $data['page'] ?? 1, $data['perPage'] ?? 20));
    }

    public function quote(Request $request, ListingStudioQuoteService $quotes)
    {
        $quote = $quotes->create($request->user(), $request->all());

        return $this->json(['quote' => $quotes->present($quote, $request->user())], 201);
    }

    public function store(Request $request, ListingStudioOrderService $orders)
    {
        $data = $request->validate(['quoteId' => ['required', 'uuid'], 'fundingMethod' => ['required', Rule::in(['credits', 'card'])]]);
        $result = $orders->acceptQuote($request->user(), $data['quoteId'], $data['fundingMethod'], (string) $request->header('Idempotency-Key'));

        return $this->json(['order' => $orders->present($result['order']), 'created' => $result['created'],
            'nextAction' => $orders->nextAction($result['order'])], $result['created'] ? 201 : 200);
    }

    public function show(Request $request, string $orderId, ListingStudioOrderService $orders)
    {
        $order = ListingStudioOrder::where('client_id', $request->user()->id)->findOrFail($orderId);

        $data = $orders->present($order);

        return $this->json(['order' => $request->attributes->get('is_impersonating') ? $this->previewOrder($data) : $data]);
    }

    private function previewOrder(array $order): array
    {
        $order['actions'] = array_fill_keys(array_keys($order['actions']), false);
        $order['item']['downloadAvailable'] = false;
        $order['aiRevisions']['canRequest'] = false;

        return $order;
    }

    public function cancel(Request $request, string $orderId, ListingStudioOrderService $orders)
    {
        $order = $orders->cancelUnpaidOrder($request->user(), $orderId);

        return $this->json(['order' => $orders->present($order), 'nextAction' => $orders->nextAction($order)]);
    }

    public function aiRevision(Request $request, string $orderId, \App\Services\ListingStudio\ListingStudioAiRevisionService $revisions, ListingStudioOrderService $orders)
    {
        $data = $request->validate(['instructions' => ['required', 'string', 'min:3', 'max:1500']]);
        $revision = $revisions->request($request->user(), $orderId, $data['instructions'], (string) $request->header('Idempotency-Key'));
        return $this->json(['order' => $orders->present(ListingStudioOrder::where('client_id', $request->user()->id)->findOrFail($orderId)),
            'revisionId' => $revision->id], 202);
    }

    private function json(array $data, int $status = 200)
    {
        return response()->json(['success' => true, 'data' => $data], $status)->header('Cache-Control', 'no-store');
    }
}
