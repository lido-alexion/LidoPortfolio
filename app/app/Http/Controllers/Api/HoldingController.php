<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Holding;
use App\Services\HoldingPresentationService;
use App\Services\HoldingSellVenueService;
use App\Services\Ownership\HoldingAdoptionService;
use App\Services\StockQuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HoldingController extends Controller
{
    public function __construct(
        protected HoldingPresentationService $presentation,
        protected HoldingAdoptionService $adoption,
        protected HoldingSellVenueService $sellVenue,
        protected StockQuoteService $quotes,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $profile = \activePortfolio();
        // Financial write paths maintain holdings; navigation must never replay writes.

        $holdings = $profile
            ->holdings()
            ->with(['stock.metrics', 'strategy'])
            ->where('quantity', '>', 0)
            ->get();

        $sellVenues = $this->sellVenue->forHoldings($holdings);
        $data = $holdings->map(
            fn ($holding, $key) => [...$this->presentation->enrichHolding($profile, $holding),
                'sell_venue' => $sellVenues->get($key),
                'sell_price' => $this->quotes->latestCloseOrNull((int) $holding->stock_id)
                    ?? $holding->stock?->metrics?->latest_close],
        )->values();

        return response()->json(['data' => $data]);
    }

    public function adopt(Request $request, int $holding): JsonResponse
    {
        $profile = \activePortfolio();
        $payload = $request->validate([
            'strategy_id' => ['required', 'integer', 'min:1'],
        ]);

        $model = Holding::query()
            ->where('profile_id', $profile->id)
            ->where('id', $holding)
            ->first();
        if ($model === null) {
            return response()->json(['message' => 'Holding not found.'], 404);
        }

        $result = $this->adoption->adopt(
            $profile,
            $model,
            (int) $payload['strategy_id'],
            $request->user(),
        );

        return response()->json([
            'data' => $this->presentation->enrichHolding($profile, $result['holding']),
            'adoption' => [
                'id' => $result['adoption']->id,
                'idempotent' => $result['idempotent'],
                'to_strategy_id' => $result['adoption']->to_strategy_id,
                'to_owner_key' => $result['adoption']->to_owner_key,
                'target_amount' => $result['adoption']->target_amount,
            ],
        ]);
    }
}
