# Payment gateways: Paystack, Nomba and Monnify

Both gateways can power every payment phase: customer checkout, subscriptions, refunds, pharmacy payouts, balance checks and webhooks. Two roles are configured independently and can be switched at runtime from **Admin → Payment Gateways**:

| Role | Covers |
| --- | --- |
| Customer payments and subscriptions | Order checkout, subscription purchases, verification, refunds, fee capture |
| Pharmacy payouts and settlements | Bank account validation, transfers, balance checks, transfer reconciliation |

Every payment and settlement remembers the gateway that created it. Switching never redirects in-flight money: verification, refunds and reconciliation always go back to the originating gateway, and both webhook endpoints stay live regardless of which gateway is active.

## Environment

```
PAYMENT_GATEWAY=paystack
PAYMENT_COLLECTIONS_GATEWAY=
PAYMENT_PAYOUTS_GATEWAY=

NOMBA_ENVIRONMENT=sandbox
NOMBA_ACCOUNT_ID=
NOMBA_CLIENT_ID=
NOMBA_CLIENT_SECRET=
NOMBA_WEBHOOK_SIGNATURE_KEY=
NOMBA_SENDER_NAME="MedMart"
NOMBA_CALLBACK_URL=
NOMBA_CUSTOMER_CALLBACK_URL=
NOMBA_WEBHOOK_TOLERANCE=0
NOMBA_FEE_PERCENT=1.4
NOMBA_FEE_CAP_KOBO=180000

MONNIFY_ENVIRONMENT=sandbox
MONNIFY_API_KEY=
MONNIFY_SECRET_KEY=
MONNIFY_CONTRACT_CODE=
MONNIFY_WALLET_ACCOUNT_NUMBER=
MONNIFY_CALLBACK_URL=
MONNIFY_CUSTOMER_CALLBACK_URL=
MONNIFY_WEBHOOK_ALLOWED_IPS=
MONNIFY_FEE_PERCENT=1.5
MONNIFY_FEE_CAP_KOBO=200000
```

The environment values are only defaults. Once an admin switches a role in the UI, the stored choice takes precedence. Credentials are never stored in the database or shown in the UI. After changing them, clear the config cache.

`NOMBA_ENVIRONMENT` defaults to `production` when `APP_ENV=production` and `sandbox` otherwise. The callback URLs fall back to the Paystack ones, so the existing frontend pages keep working.

## Monnify

1. In the Monnify dashboard open Settings, then API Keys and Contracts, and copy the **API key**, **secret key** and **contract code** (use the test ones while `MONNIFY_ENVIRONMENT=sandbox`).
2. Set the webhook URL to `https://YOUR_DOMAIN/api/v1/webhooks/monnify`. Monnify signs every notification with your secret key (HMAC-SHA512, `monnify-signature` header), so no separate signature key is needed. Optionally set `MONNIFY_WEBHOOK_ALLOWED_IPS` to a comma separated list (Monnify documents `35.242.133.146`). Leave it empty if the app sits behind a proxy that hides the real address.
3. **Collections need only the three values above.** Customers are sent back to `MONNIFY_CUSTOMER_CALLBACK_URL` (orders) or `MONNIFY_CALLBACK_URL` (subscriptions), which default from `APP_URL` as described below.
4. **Payouts additionally need a disbursement wallet.** Ask Monnify support to enable disbursements, put the wallet account number in `MONNIFY_WALLET_ACCOUNT_NUMBER`, and whitelist your production server's outbound IP in the dashboard. The Payment Gateways page only lets you choose Monnify for payouts once the wallet number is present.
5. Monnify can require a one-time password on every transfer. The app cannot supply it, so such transfers are put on hold (`gateway_action_required`) instead of failing. Either disable the OTP requirement for API disbursements in the dashboard, or authorise the transfer there and release the settlement.
6. Call the status page **Test connection** after saving credentials. Without a wallet number it checks the credentials with an authenticated bank-list request.

Notes on how Monnify results are interpreted:

- Only `PAID` fulfils an order (and `OVERPAID`, for the amount that was due; the excess must be refunded manually and is logged). `PARTIALLY_PAID`, `FAILED`, `REVERSED`, `EXPIRED`, `CANCELLED` and `ABANDONED` never fulfil.
- The gateway fee is read from the difference between the amount paid and `settlementAmount`.
- A transfer in `PENDING`, `IN_PROGRESS` or `AWAITING_PROCESSING` is never treated as failed or successful. Disbursement webhooks only trigger a status requery. A timeout, error code `99` or an unrecognised rejection leaves the transfer in processing for reconciliation. Only a confirmed `FAILED` or `REVERSED` status, or a definitive rejection such as an invalid account, releases the funds.
- Refunds go to the original payer, need Monnify's transaction reference (stored at checkout), a minimum of ₦100, and complete asynchronously. A `FAILED_REFUND` webhook raises a critical ops alert.

## Nomba dashboard

1. Create API credentials and copy the Account ID, Client ID and Client Secret.
2. Add a webhook pointing to `https://YOUR_DOMAIN/api/v1/webhooks/nomba`, subscribe to `payment_success`, `payout_success`, `payout_failed` and `payout_refund`, and set a signature key. Put the same key in `NOMBA_WEBHOOK_SIGNATURE_KEY`.
3. Nomba has separate test and live webhook URLs and keys. Use the matching ones per environment.

## Callback URLs (where customers land after paying)

Nomba sends the customer to the `callbackUrl` of the checkout order. When none is accepted, Nomba keeps the customer on nomba.com. Nomba only accepts **HTTPS** callback URLs, and appends `?orderReference=...&orderId=...` to them.

| Variable | Value | Used for |
| --- | --- | --- |
| `NOMBA_CUSTOMER_CALLBACK_URL` | `https://YOUR_DOMAIN/customer/payment-callback` | Customer order payments |
| `NOMBA_CALLBACK_URL` | `https://YOUR_DOMAIN/payment-callback` | Pharmacy subscription payments |

Both pages already ship with the app and verify the payment on arrival, retrying for a few seconds while it is still pending. If the variables are left empty, the values above are derived from `APP_URL`, so a production `APP_URL` that starts with `https://` needs no extra setting.

A callback that is not HTTPS is dropped (logged as a warning) so checkout still works, and the Payment Gateways page shows a warning for it.

### Testing locally

`http://127.0.0.1:8000` cannot be used, because it is not HTTPS. Use a tunnel such as `ngrok http 8000` or `cloudflared tunnel --url http://127.0.0.1:8000`, then:

1. Set `APP_URL=https://YOUR-TUNNEL-HOST` and restart the server.
2. Open the app through the tunnel URL for the whole flow, including logging in. Login tokens live in the browser's storage for one origin, so a customer who logged in on `127.0.0.1` will not be recognised after being sent back to the tunnel host.
3. Leave the two callback variables empty, or set them to the tunnel URLs above.

Then run `php artisan config:clear`.

## Frontend note

Nomba redirects customers back with `?orderReference=...&orderId=...` and Monnify with its payment reference, instead of `?reference=...`. The bundled callback pages and the verify endpoints accept `reference`, `trxref`, `orderReference`, `paymentReference` or `transactionReference`. Do not send Nomba's `orderId` as the order id: it is Nomba's own identifier, not yours.

## Rollout checklist

1. Run `php artisan migrate`. Existing payments are backfilled as Paystack. The migration only adds columns and tables.
2. Add the Nomba variables, clear the config cache and restart queue workers.
3. Open **Payment Gateways**, press **Test connection** on Nomba, then **Sync bank codes**. Banks that cannot be matched fall back to their default code, and unmatched banks are listed.
4. Switch **Pharmacy payouts** first with a small settlement, then **Customer payments** once happy.
5. Fund the Nomba parent account before switching payouts. Transfers need the payout plus Nomba's fee.

## Behaviour worth knowing

- Nomba transfers are only marked failed when Nomba confirms a `REFUND` status. Server errors and unknown responses stay in processing and are resolved by requery, so a payout is never paid twice. `CANCELLED` puts the settlement on hold for review.
- Payout webhooks from Nomba only trigger a status requery. The webhook body is never trusted for money state.
- Nomba refunds are only available in Nomba's production environment.
- Accounts approved under one gateway keep working after a switch. The Paystack recipient or the Nomba bank lookup is prepared lazily at transfer time, and Nomba payouts re-check that the bank-registered account name still matches.
- Fees come from the gateway when it reports them. The configured percentage and cap are only a fallback estimate.

## Tests

```
composer install
vendor/bin/pest
```

The tests read their gateway credentials from `phpunit.xml`. If you keep your own `phpunit.xml`, copy the `NOMBA_*`, `MONNIFY_*` and `PAYSTACK_SECRET_KEY` entries from the one shipped here (any placeholder values work, because every HTTP call is faked).
