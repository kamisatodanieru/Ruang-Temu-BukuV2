<?php

namespace App\Http\Controllers;

use App\Models\Fine;
use App\Services\FinePaymentService;
use App\Services\MidtransService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PaymentController extends Controller
{
    public function __construct(
        protected MidtransService $midtransService,
        protected FinePaymentService $finePaymentService
    ) {}

    /**
     * Buat transaksi Midtrans Snap untuk pembayaran denda anggota.
     */
    public function payFine(Request $request, Fine $fine): JsonResponse
    {
        Gate::authorize('pay', $fine);

        try {
            $payment = $this->finePaymentService->initiatePayment(
                fine: $fine,
                actor: $request->user(),
                request: $request,
            );

            return response()->json([
                'snap_token' => $payment->snap_token,
                'order_id' => $payment->order_id,
                'gross_amount' => $payment->gross_amount,
            ]);
        } catch (ValidationException|HttpExceptionInterface $e) {
            throw $e;
        } catch (Exception $e) {
            Log::error('Midtrans Snap Error: '.$e->getMessage());

            return response()->json([
                'message' => 'Gagal menghubungi layanan pembayaran. Silakan coba beberapa saat lagi.',
            ], 500);
        }
    }

    /**
     * Handle HTTP Notification / Webhook from Midtrans.
     */
    public function handleNotification(Request $request): JsonResponse
    {
        try {
            $payload = $request->all();
            $rawOrderId = $payload['order_id'] ?? null;
            $rawStatusCode = $payload['status_code'] ?? null;
            $rawGrossAmount = $payload['gross_amount'] ?? null;
            $rawSignatureKey = $payload['signature_key'] ?? null;

            $orderId = is_scalar($rawOrderId) ? trim((string) $rawOrderId) : '';
            $statusCode = is_scalar($rawStatusCode) ? trim((string) $rawStatusCode) : '';
            $grossAmount = is_scalar($rawGrossAmount) ? trim((string) $rawGrossAmount) : '';
            $signatureKey = is_scalar($rawSignatureKey) ? trim((string) $rawSignatureKey) : '';

            // Validasi kelengkapan dan tipe scalar data dasar
            if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $signatureKey === '') {
                Log::warning('Midtrans Webhook: Payload tidak lengkap atau tidak valid', [
                    'order_id' => $this->sanitizeLogScalar($rawOrderId),
                    'ip' => $request->ip(),
                ]);

                return response()->json(['message' => 'Invalid payload data'], 400);
            }

            // Verifikasi signature key
            if (! $this->midtransService->verifySignature($orderId, $statusCode, $grossAmount, $signatureKey)) {
                Log::warning('Midtrans Webhook: Signature key tidak valid', [
                    'order_id' => $this->sanitizeLogScalar($orderId),
                    'ip' => $request->ip(),
                ]);

                return response()->json(['message' => 'Invalid signature key'], 403);
            }

            Log::info('Midtrans Webhook received', [
                'order_id' => $this->sanitizeLogScalar($orderId),
                'transaction_status' => $this->sanitizeLogScalar($payload['transaction_status'] ?? null, 50),
                'fraud_status' => $this->sanitizeLogScalar($payload['fraud_status'] ?? null, 50),
                'payment_type' => $this->sanitizeLogScalar($payload['payment_type'] ?? null, 50),
            ]);

            // Perbarui status pembayaran & tagihan denda di database
            $this->finePaymentService->handleWebhookNotification($payload);

            return response()->json(['message' => 'Notification handled successfully']);
        } catch (Exception $e) {
            Log::error('Midtrans Webhook Error: '.$e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json(['message' => 'Error handling notification'], 500);
        }
    }

    private function sanitizeLogScalar(mixed $value, int $maxLength = 120): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $value);
        $trimmed = trim($cleaned ?? '');

        return $trimmed !== '' ? mb_substr($trimmed, 0, $maxLength) : null;
    }
}
