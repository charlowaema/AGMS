<?php

namespace App\Http\Controllers\Payment;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\MpesaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ═══════════════════════════════════════════════════════════════════════════
 *  MpesaCallbackController
 * ═══════════════════════════════════════════════════════════════════════════
 *
 *  Receives the payment result that Safaricom POSTs to your callback URL.
 *
 *  ─── IMPORTANT SETUP STEPS ───────────────────────────────────────────────
 *
 *  1. Register the route WITHOUT CSRF protection in routes/web.php:
 *
 *     Route::post('/api/mpesa/callback', [MpesaCallbackController::class, 'callback'])
 *          ->withoutMiddleware([\App\Http\Middleware\VerifyCsrfToken::class]);
 *
 *     OR in bootstrap/app.php (Laravel 11+):
 *
 *     ->withMiddleware(function (Middleware $middleware) {
 *         $middleware->validateCsrfTokens(except: ['api/mpesa/callback']);
 *     })
 *
 *  2. Your callback URL must be HTTPS and publicly reachable.
 *     For local dev, use ngrok: ngrok http 8000
 *     Then set MPESA_CALLBACK_URL=https://abc123.ngrok.io/api/mpesa/callback
 *
 *  3. Always return HTTP 200 to Safaricom — even on errors.
 *     If you return non-200, Safaricom may retry repeatedly.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 */
class MpesaCallbackController extends Controller
{
    public function callback(Request $request)
    {
        // Log the raw payload for debugging
        Log::info('[M-Pesa] Callback received', $request->all());

        // Parse the Safaricom payload
        $data = MpesaService::parseCallback($request->all());

        // Find the payment by CheckoutRequestID
        if (! isset($data['checkout_request_id'])) {
            Log::error('[M-Pesa] Callback missing checkout_request_id', $data);
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        $payment = Payment::where('checkout_request_id', $data['checkout_request_id'])->first();

        if (! $payment) {
            Log::warning('[M-Pesa] Callback — payment not found', [
                'checkout_request_id' => $data['checkout_request_id'],
            ]);
            return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
        }

        if ($data['success']) {
            // Payment completed successfully.
            // Use $data['amount'] — the amount Safaricom actually deducted from the
            // customer's phone — as the authoritative figure. This overwrites the
            // originally requested amount with what was truly charged, so the receipt
            // always reflects the real transaction. Fall back to $payment->amount only
            // if Safaricom's callback did not include the amount field.
            $payment->update([
                'status'          => 'Paid',
                'mpesa_reference' => $data['mpesa_reference'],
                'amount'          => $data['amount'] ?? $payment->amount,
                'paid_at'         => now(),
                'mpesa_response'  => json_encode($request->all()),
            ]);

            Log::info('[M-Pesa] Payment confirmed', [
                'payment_id'       => $payment->id,
                'mpesa_reference'  => $data['mpesa_reference'],
                'requested_amount' => $payment->getOriginal('amount'),
                'confirmed_amount' => $data['amount'] ?? $payment->amount,
            ]);
        } else {
            // Payment failed or was cancelled
            $payment->update([
                'status'         => 'Failed',
                'notes'          => $data['message'],
                'mpesa_response' => json_encode($request->all()),
            ]);

            Log::info('[M-Pesa] Payment failed/cancelled', [
                'payment_id'  => $payment->id,
                'result_code' => $data['result_code'] ?? 'unknown',
                'message'     => $data['message'],
            ]);
        }

        // ALWAYS return 200 to Safaricom
        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
