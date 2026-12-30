<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Payments\ChargeSettler;
use App\Payments\Enums\Gateway;
use App\Settlement\Jobs\ProcessTransferEventJob;
use App\Settlement\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

final class MonnifyWebhookController extends Controller
{
    public function __construct(
        private readonly ChargeSettler $charges,
        private readonly Notifier $notifier,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $event = (string) $request->input('eventType', 'unknown');
        $data = $request->input('eventData', []);
        $data = is_array($data) ? $data : [];

        try {
            match ($event) {
                'SUCCESSFUL_TRANSACTION' => $this->handleCharge($data),
                'SUCCESSFUL_DISBURSEMENT', 'FAILED_DISBURSEMENT', 'REVERSED_DISBURSEMENT' => ProcessTransferEventJob::dispatch($event, $data, Gateway::Monnify->value),
                'FAILED_REFUND' => $this->handleFailedRefund($data),
                default => null,
            };
        } catch (Throwable $exception) {
            Log::error('Monnify webhook processing failed', [
                'event' => $event,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Webhook processing failed'], 500);
        }

        return response()->json(['message' => 'Webhook processed successfully']);
    }

    private function handleCharge(array $data): void
    {
        $reference = trim((string) ($data['paymentReference'] ?? ''));

        if ($reference === '') {
            return;
        }

        $this->charges->settle($reference);
    }

    private function handleFailedRefund(array $data): void
    {
        $this->notifier->ops('Monnify refund failed', [
            'Refund reference: ' . (string) ($data['refundReference'] ?? 'unknown'),
            'Transaction reference: ' . (string) ($data['transactionReference'] ?? 'unknown'),
            'Reason: ' . (string) ($data['refundStatusMessage'] ?? $data['message'] ?? 'not provided'),
        ], 'critical');
    }
}
