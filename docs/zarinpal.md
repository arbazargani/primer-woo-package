# Zarinpal Payment Integration (Frontend Guide)

This guide explains how a React/Next.js storefront can display the Zarinpal payment method, start a WooCommerce checkout using it, and handle the Zarinpal return.

## Overview

The plugin registers a WooCommerce gateway with ID `pwc_zarinpal` and exposes these public endpoints:

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/wp-json/primer-zarinpal/v1/payment-method` | Read the saved public gateway availability and display settings. |
| `GET` | `/wp-json/primer-zarinpal/v1/callback` | Receive Zarinpal's return, verify the transaction server-side, update the WooCommerce order, and return JSON. |

Payment request and verification calls to Zarinpal are made by WordPress. Do not send the merchant ID to the browser or call Zarinpal's request/verify APIs from the frontend.

Set `WC_ORIGIN` below to the WordPress site origin, for example `https://shop.example.com`. The endpoint examples assume WordPress is installed at the domain root. If it is installed in a subdirectory or uses a custom REST prefix, use the actual site REST URL.

## WooCommerce setup

1. In WordPress admin, open **WooCommerce → Settings → Payments**.
2. Enable **زرین پال پرایمر** (`pwc_zarinpal`).
3. Configure its title and description, API base URL, merchant ID, callback URL, and optionally a frontend result URL.
4. Save the settings. The default API base URL is `https://payment.zarinpal.com`.
5. If the **Callback URL** is blank, the plugin sends the payment request to the REST callback endpoint automatically.

Use a store currency supported by the plugin: `IRR` or `IRT`. The plugin uses the integer order total as the request and verification amount. For unsupported currencies or zero/negative totals, checkout fails and the order receives a note.

The **Callback URL** is the server endpoint Zarinpal returns to for payment verification. Leave it blank to use the plugin REST callback. If you configure a custom callback URL, it must ultimately route to the plugin callback so WooCommerce can verify and update the order; the plugin adds `order_id`, and Zarinpal adds `Authority` and `Status`.

The optional **Frontend Result URL** is where the plugin redirects the customer's browser after processing the callback. It should be an absolute `http` or `https` URL for a React/Next.js result page. If blank, the callback continues to return JSON directly.

## 1. Read payment method configuration

```http
GET https://WC_ORIGIN/wp-json/primer-zarinpal/v1/payment-method
```

Example response:

```json
{
  "success": true,
  "enabled": true,
  "title": "زرین پال",
  "description": "پرداخت آنلاین",
  "callback_url": ""
}
```

The endpoint reads the saved WooCommerce gateway settings. `enabled` is a boolean. Only show the payment option when `success` and `enabled` are both `true`. `callback_url` can be an empty string when the plugin default callback is in use; the default URL is not substituted into this response.

Example client helper:

```ts
const response = await fetch(
  `${process.env.NEXT_PUBLIC_WC_ORIGIN}/wp-json/primer-zarinpal/v1/payment-method`,
  { cache: "no-store" }
);

if (!response.ok) throw new Error("Unable to load payment methods");
const zarinpal = await response.json();

if (zarinpal.success && zarinpal.enabled) {
  // Display zarinpal.title and, if present, zarinpal.description.
}
```

This config endpoint is public and contains no merchant secret. It is informational only: WooCommerce remains authoritative about whether the gateway can actually be used (including whether its merchant ID is configured).

## 2. Start payment through WooCommerce checkout

The frontend must create/pay the order through a WooCommerce checkout flow that supports payment method `pwc_zarinpal`. Pass that value as the payment method; the checkout request must cause WooCommerce to invoke the gateway's `process_payment()` for the created order.

When invoked, the gateway:

1. Reads the WooCommerce order and its total/currency.
2. Sends the payment request to `{api_base_url}/pg/v4/payment/request.json`.
3. Saves the returned authority and exact integer amount on the order.
4. Returns a WooCommerce success result whose redirect is `{api_base_url}/pg/StartPay/{authority}`.

The client should follow the redirect URL returned by its WooCommerce checkout response. Do not build a StartPay URL from the order ID, request a Zarinpal authority in the browser, or assume every WooCommerce checkout integration returns a response in the same envelope.

For example, if the checkout integration returns the usual WooCommerce payment result:

```ts
type PaymentResult = {
  result: "success" | "failure";
  redirect?: string;
};

if (result.result === "success" && result.redirect) {
  window.location.assign(result.redirect);
} else {
  // Show the checkout error and allow the customer to retry.
}
```

The plugin does not add a separate public endpoint to create an order or begin payment. Use the checkout/order-creation API already used by the storefront and ensure it supports payment method `pwc_zarinpal`. A generic WooCommerce REST order `POST` should not be assumed to execute checkout payment processing by itself. If using WooCommerce Store API or a custom headless checkout backend, configure its payment integration to invoke the gateway and return its `redirect` result.

## 3. Handle Zarinpal's return

By default, Zarinpal returns the customer to:

```text
GET https://WC_ORIGIN/wp-json/primer-zarinpal/v1/callback?order_id=123&Authority=A000...&Status=OK
```

The `order_id` is added by the plugin when initiating payment. Zarinpal supplies `Authority` and `Status`. The endpoint resolves the order, checks the saved authority when available, and does not trust the browser to determine whether payment succeeded.

The callback verifies `Status=OK` with Zarinpal, updates the WooCommerce order, and then behaves as follows:

- If **Frontend Result URL** is configured with an absolute HTTP(S) URL, WordPress returns a small auto-submitting HTML form that POSTs the JSON result payload to that URL in a `zarinpal_result` form field.
- If **Frontend Result URL** is blank or invalid, the endpoint returns the JSON response directly.

The frontend result URL is only a browser destination; it does not handle verification. Keep the **Callback URL** pointed to the WordPress callback endpoint (or a server-side route that forwards to it), not directly to the result page.

The browser submits an HTTP `POST` to the configured result URL with this form field:

```text
Content-Type: application/x-www-form-urlencoded
zarinpal_result={JSON-encoded result payload}
```

The frontend route must accept a POST request and parse `zarinpal_result` from the form body (not from the query string). With a Next.js App Router route handler, for example:

```ts
export async function POST(request: Request) {
  const formData = await request.formData();
  const rawResult = formData.get("zarinpal_result");

  let result: Record<string, unknown> | null = null;
  if (typeof rawResult === "string") {
    try {
      result = JSON.parse(rawResult);
    } catch {
      result = null;
    }
  }

  // Render/forward the verified result safely; do not trust gateway query params.
  return Response.json({ received: result !== null });
}
```

For a React page that does not handle POST requests itself, configure the result URL to point to a Next.js server route. That route can validate the form body and then render or redirect to a GET result page using a short-lived, opaque server-side result token. Avoid putting the full result payload in the URL.

The plugin excludes `order_key` from the POST redirect payload. The JSON-only callback response (when no frontend result URL is set) retains the standard callback payload. Treat `Authority`, order IDs, and reference data as operational payment information; avoid logging or forwarding them to analytics.

## Callback response handling

The callback result uses the same success/failure fields whether delivered in the `zarinpal_result` POST form field or directly as JSON. The form POST does not preserve the callback HTTP status code, and its payload omits `order_key`; use `success` and `status` to render the result.

### Verified payment (`200`)

```json
{
  "success": true,
  "status": "verified",
  "already_verified": false,
  "message": "Payment verified successfully.",
  "order_id": 123,
  "order_key": "wc_order_example",
  "order_status": "processing",
  "authority": "A0000000000000000000000000000wwOGYpd",
  "code": 100,
  "ref_id": 201,
  "card_pan": "502229******5995",
  "fee_type": "Merchant",
  "fee": 0
}
```

Treat `success: true` as the payment success indicator. `already_verified: true` means the callback is a repeat and an already-paid order with a saved reference was returned. Zarinpal's verification code `101` is also returned with `already_verified: true`.

### Cancelled or unsuccessful gateway return (`200`)

For any callback status other than `OK` (including a missing status), the plugin does not call Zarinpal's verification API. If the order still needs payment, it changes the order to `cancelled` for status `NOK`, otherwise `failed`.

```json
{
  "success": false,
  "status": "failed",
  "message": "Payment was cancelled or failed at the gateway.",
  "order_id": 123,
  "order_key": "wc_order_example",
  "authority": "A0000000000000000000000000000wwOGYpd",
  "gateway_status": "NOK"
}
```

In direct JSON mode the callback may include `order_key`. When a frontend result URL is configured, the POST payload omits `order_key`.

### Verification failure (`400`)

```json
{
  "success": false,
  "status": "verification_failed",
  "order_id": 123,
  "authority": "A0000000000000000000000000000wwOGYpd",
  "code": 0,
  "message": "Zarinpal verification error",
  "errors": []
}
```

The plugin marks an unpaid order as failed when verification is rejected or the verification request fails. Display a general failure message and let the customer check order/payment status or contact support; do not automatically initiate another payment against the same order without following the store's retry policy.

### Order not found (`404`)

```json
{
  "success": false,
  "status": "order_not_found",
  "message": "Matching order for this payment authority was not found.",
  "authority": "A0000000000000000000000000000wwOGYpd",
  "order_id": null
}
```

This may indicate an invalid callback, missing order, or an authority/order mismatch. Do not present this as a successful payment.

## Security and frontend recommendations

- Never expose the merchant ID/API key in frontend configuration or browser requests.
- Use HTTPS for the WooCommerce API, checkout, and callback/proxy URLs.
- Do not treat a redirect to the gateway, a posted `Status=OK`, or a payment-method config response as payment confirmation. Confirmation is the plugin callback response after server-side verification.
- Do not log full callback URLs or order data unnecessarily. `Authority` and order identifiers are operational payment data.
- Protect order-detail pages using the WooCommerce checkout response, a valid order key, or the storefront's authenticated order access flow. The callback's returned `order_key` should not be exposed in a public analytics event or URL.
- Handle JSON responses based on both the HTTP status and `success`/`status` fields. Network errors and non-JSON responses should be shown as an unknown/retry/support state rather than success.

## Endpoint quick reference

```text
GET /wp-json/primer-zarinpal/v1/payment-method
GET /wp-json/primer-zarinpal/v1/callback?order_id={id}&Authority={authority}&Status={status}
```

Both endpoints are public. `payment-method` is read-only. The callback performs payment verification and may update order status. When a valid Frontend Result URL is configured, the callback POSTs its result JSON in the `zarinpal_result` form field; otherwise it returns JSON.