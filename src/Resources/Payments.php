<?php

declare(strict_types=1);

namespace BarkaPay\Resources;

use BarkaPay\ApiClient;
use BarkaPay\DTO\Payment;
use BarkaPay\DTO\PaymentCollection;
use BarkaPay\Exception\ApiException;
use BarkaPay\Exception\ConfigurationException;
use BarkaPay\Exception\NetworkException;
use BarkaPay\Exception\NotFoundException;
use BarkaPay\Util\Coerce;

/**
 * Collections: charge a payer's mobile-money wallet.
 */
final class Payments
{
    public function __construct(private readonly ApiClient $api)
    {
    }

    /**
     * Create a payment.
     *
     * Parameters: `operator` (upper case, see `operators->info()`),
     * `phone_number` (national format, digits only, without the country code),
     * `amount` (at most two decimals), `order` (`id` required; `unique: true`
     * makes the API refuse a second payment with the same id; `data`: up to 20
     * string entries echoed back as `orderData`), and `otp` — a STRING, leading
     * zeros matter — for operators that take the code up-front.
     *
     * Optional `mode` (ORANGE in Senegal only, see `modes` in
     * `operators->info()`): `otp` (the default when absent) or `qr`. With
     * `qr`, the payer does not type a code: show them `$payment->qrCode` to scan
     * with Max It or Orange Money, or put `$payment->deepLinks` /
     * `$payment->redirectUrl` behind a button on a phone; do NOT send `otp`
     * (422). The QR code can be paid until `$payment->expiresAt`; the verdict
     * arrives by webhook (`SUCCESSFUL`, `FAILED` or `EXPIRED`). Any other
     * operator, or another value, answers 422 on `mode`.
     *
     * Optional `return_url` and `cancel_url`: where to send the payer back
     * after an operator that redirects them (in Senegal: WAVE, and ORANGE in
     * `qr` mode; other operators accept and ignore them). Absolute `https` URLs, at most 2000
     * characters, without credentials or `#fragment` — the API answers 422
     * ({@see \BarkaPay\Exception\ValidationException}, `getErrors()['return_url']`)
     * otherwise. Leave them out to fall back on the URLs set on your API
     * application, then on a barkapay page. `cancel_url` is used after a
     * failure or cancellation (`return_url` when absent). The API appends
     * `payment_id` and `order_id` to the query string, never a status: the
     * payer coming back is NOT a proof of payment — wait for the webhook or
     * call `get()`. Neither field is echoed back on the payment.
     *
     * What happens next depends on the operator — branch on the returned status:
     *  - `SUCCESSFUL`: settled in this very response (ORANGE with an OTP);
     *  - `AWAITING_OTP`: call {@see confirmOtp()} with the code the payer received (MOOV, `bf`);
     *  - `PROCESSING_OPERATOR`: the payer approves on their phone or at
     *    `$payment->redirectUrl` (WAVE), or scans `$payment->qrCode` (ORANGE `sn`,
     *    `mode` `qr`); the verdict arrives by webhook.
     *
     * A refused payment throws {@see \BarkaPay\Exception\PaymentFailedException}
     * (the recorded attempt is on `getPayment()`).
     *
     * This call is never replayed after a timeout or a 5xx (it could charge
     * twice): on {@see \BarkaPay\Exception\NetworkException}, look the payment up
     * with `list(['order_id' => $orderId])` before trying again.
     *
     * This is always a direct payment. For a hosted checkout page, create a
     * payment link with `$client->paymentLinks->create()`.
     *
     * @param array<string, mixed> $params
     *
     * @throws ApiException           on any error returned by the API (see the typed subclasses)
     * @throws NetworkException       when no response was received
     * @throws ConfigurationException on an invalid argument (country, parameters)
     */
    public function create(array $params, ?string $country = null): Payment
    {
        return Payment::fromArray($this->unwrap($this->api->request('POST', ['payments'], $country, $params, expect: 'payment')));
    }

    /**
     * One page of payments, newest first.
     *
     * Filters: `status`, `operator`, `phone_number`, `order_id`, `channel`
     * (`api` | `hosted`), `amount` + `amount_operator` (`<`, `<=`, `=`, `>=`,
     * `>`), `from_date` + `to_date` (both required to filter by date),
     * `per_page` (1–200, default 50) and `page`.
     *
     * @param array<string, scalar|null> $filters
     *
     * @throws ApiException           on any error returned by the API (see the typed subclasses)
     * @throws NetworkException       when no response was received
     * @throws ConfigurationException on an invalid argument (country, identifier, parameters)
     */
    public function list(array $filters = [], ?string $country = null): PaymentCollection
    {
        return PaymentCollection::fromEnvelope(
            $this->api->request('GET', ['payments'], $country, null, $filters, 'payments'),
        );
    }

    /**
     * Look up a payment by its public_id (UUID) or by your order_id.
     *
     * An order_id is only unique when the payment was created with
     * `order.unique: true`; otherwise the first match is returned — use
     * `list(['order_id' => …])` to get them all.
     *
     * An identifier shaped like a UUID is always looked up as a public_id, and
     * one containing `/` cannot be looked up at all (it is refused): find such
     * order ids with `list(['order_id' => …])`.
     *
     * @throws ApiException           on any error returned by the API — {@see NotFoundException} when nothing matches
     * @throws NetworkException       when no response was received
     * @throws ConfigurationException on an invalid argument (country, identifier, parameters)
     */
    public function get(string $id, ?string $country = null): Payment
    {
        $env = $this->api->request('GET', ['payments', $id], $country, expect: 'payments');
        $rows = Coerce::rows(Coerce::arr($env, 'data') ?? [], 'payments');

        if ($rows === []) {
            throw new NotFoundException('No payment found for "' . $id . '".', 'resource_not_found', 404);
        }

        return Payment::fromArray($rows[0]);
    }

    /**
     * Confirm a payment that is AWAITING_OTP with the code the payer received
     * (MOOV in Burkina Faso — the only two-step operator; other countries
     * answer 404).
     *
     * One attempt only: a wrong code fails the payment for good
     * ({@see \BarkaPay\Exception\PaymentFailedException}). The code is a string —
     * `"012345"` keeps its leading zero.
     *
     * @throws ApiException           on any error returned by the API (see the typed subclasses)
     * @throws NetworkException       when no response was received
     * @throws ConfigurationException on an invalid argument (country, identifier, parameters)
     */
    public function confirmOtp(string $publicId, string $otp, ?string $country = null): Payment
    {
        $env = $this->api->request(
            'POST',
            ['payments', $publicId, 'confirm-otp'],
            $country,
            ['otp' => $otp],
            expect: 'payment',
        );

        return Payment::fromArray($this->unwrap($env));
    }

    /**
     * Send the OTP again for a payment that is AWAITING_OTP (MOOV, `bf`).
     *
     * @throws ApiException           on any error returned by the API (see the typed subclasses)
     * @throws NetworkException       when no response was received
     * @throws ConfigurationException on an invalid argument (country, identifier, parameters)
     */
    public function resendOtp(string $publicId, ?string $country = null): void
    {
        $this->api->request('POST', ['payments', $publicId, 'resend-otp'], $country);
    }

    /**
     * @param array<string, mixed> $env
     *
     * @return array<string, mixed>
     */
    private function unwrap(array $env): array
    {
        return Coerce::arr(Coerce::arr($env, 'data') ?? [], 'payment') ?? [];
    }
}
