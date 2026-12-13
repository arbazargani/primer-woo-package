# Customer authentication API

The plugin provides public customer registration and login endpoints in the
`primer-better-woocommerce/v1` REST namespace. Both routes accept JSON and
return JSON.

## Registration

`POST /wp-json/primer-better-woocommerce/v1/register`

Required JSON fields:

| Field | Type | Validation |
|---|---|---|
| `name` | string | Required; at least 3 characters. |
| `family` | string | Required; at least 3 characters. |
| `mobile` | string | Required; Iranian mobile format `09xxxxxxxxx`. The `mobile_number` alias is also accepted. |
| `password` | string | Required; at least 8 characters, with at least one English letter and one digit. Only ASCII letters and digits are allowed. |
| `password_confirmation` | string | Required; must match `password`. |

A successful registration creates a WordPress user with the `customer` role,
stores the number as the WooCommerce billing phone, and issues credentials in
the same response. A separate login call is not needed.

Example request:

```json
{
  "name": "علی",
  "family": "رضایی",
  "mobile": "09123456789",
  "password": "strongpass123",
  "password_confirmation": "strongpass123"
}
```

## Login

`POST /wp-json/primer-better-woocommerce/v1/login`

Required JSON fields are `mobile` and `password`. `mobile_number` is accepted
as an alias for `mobile`. The optional `remember_me` field must be a JSON
boolean. When `true`, the issued token lasts 30 days; otherwise, it lasts one
day.

Example request:

```json
{
  "mobile": "09123456789",
  "password": "your-password",
  "remember_me": true
}
```

## Response format

Success responses use HTTP `200` and the following shape:

```json
{
  "success": true,
  "message": "ورود با موفقیت انجام شد.",
  "errors": null,
  "credentials": {
    "auth_token": "<token-id>.<secret>",
    "token_type": "Bearer",
    "expires_at": "2027-01-31T12:00:00+00:00",
    "user": {
      "id": 123,
      "mobile": "09123456789",
      "name": "علی",
      "family": "رضایی",
      "role": "customer"
    }
  }
}
```

Validation and credential failures return HTTP `422`, `success: false`, and a
Persian `errors` array. Unexpected user-creation errors use HTTP `500`; if the
WordPress `customer` role is not available, registration returns HTTP `503`.

The `auth_token` is an opaque, random Bearer token. Only its hash is stored in
user metadata. Keep the returned token in secure client-side storage; it cannot
be recovered from WordPress after it is issued. Send it on authenticated API
requests as:

```http
Authorization: Bearer <auth_token>
```

The plugin authenticates these Bearer tokens through WordPress's current-user
resolution, making them available to permission-protected REST endpoints.
Tokens expire according to `expires_at` and are not refreshable; the customer
must log in again after expiration. Passwords and token secrets are never
returned in the response.
