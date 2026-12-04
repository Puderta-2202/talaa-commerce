<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Shipping and delivery API

Shipping must be configured by an administrator before checkout can be completed:

- `shipping.manage` can manage `/api/v1/admin/shipping-methods`, `/api/v1/admin/shipping-zones`, and `/api/v1/admin/shipping-rates`.
- Zones match the saved address country code, province, city, and optionally postal code. A postal-code-specific zone takes precedence over a zone without a postal code.
- Methods support `flat` or `per_weight_unit` calculation. Weight-based rates require an explicit `product_weight_unit` (`g` or `kg`) and complete product/variant weight data; missing weight does not receive an estimated value.
- No methods or rates are preconfigured. Delivery estimates are shown only when administrators configure them.

`POST /api/v1/checkout/preview` returns available methods and server-calculated quotes per store. The optional `shipping_method_ids` object maps each store ID to the chosen method ID. Complete checkout with `POST /api/v1/checkout/complete`, the same selection object, `payment_method_id`, and an `Idempotency-Key` header. The API ignores client-supplied shipping amounts, recalculates rates inside the order transaction, and snapshots each order's selected method and buyer-paid amount. A rate change does not change an existing order snapshot.

Vendors can list shipments at `GET /api/v1/vendor/shipments`, create one for an eligible processing order at `POST /api/v1/vendor/orders/{order}/shipment`, and update its tracking status at `PATCH /api/v1/vendor/shipments/{shipment}`. Customers can view owned shipment tracking at `GET /api/v1/orders/{order}/shipment`. The internal tracker synchronizes shipped/delivered states with the order; no carrier integration is included.

## Voucher and promotion API

Admin platform vouchers use `/api/v1/admin/vouchers` and require `vouchers.view` or `vouchers.manage`. A platform voucher must be restricted to at least one store, product, or category; restrictions combine as an intersection. Admins configure seller limits through `GET|PUT /api/v1/admin/voucher-settings`, inspect usage through `/api/v1/admin/vouchers/{voucher}/redemptions`, and review paginated `/api/v1/admin/voucher-analytics`. Seller voucher CRUD and redemption history are scoped under `/api/v1/vendor/stores/{store}/vouchers` and require the matching voucher permission plus access to that store. Seller limits must be configured before sellers can create vouchers.

Submit an optional `voucher_code` to checkout Preview or Complete. Exactly one code is supported per checkout. Codes are stored and compared in uppercase, making them case-insensitive; code uniqueness is global across platform and seller vouchers. Percentage input is integer `discount_value_bps` (1–10,000); fixed discounts, minimum purchases, and discount caps are integer `*_minor` values in 1/100 IDR. Client-provided discount amounts are ignored.

Minimum purchase and eligible item count are checked against the eligible database-priced cart subtotal and quantity before discounts. Existing policy seller discounts/store voucher rates are applied first; a seller voucher applies to the remaining eligible seller net, then automatic platform voucher rates are calculated, and a platform voucher applies to the remaining eligible buyer product amount. Percentage discounts are rounded to the nearest minor-IDR unit, capped when configured, and allocated proportionally to eligible items using integer arithmetic. A fixed discount cannot exceed its remaining eligible amount.

Seller-funded voucher amounts reduce seller net before commission and service-fee calculation, and are included in each order's settlement snapshot. Platform-funded voucher amounts reduce customer payable amount but do not reduce seller settlement. Preview never creates a redemption. Complete locks the voucher record, rechecks limits, and records the redemption in the same transaction as the multi-store orders; an idempotent replay returns the original snapshot without consuming another use. Redemptions count once an order group is successfully created; cancellation does not restore voucher usage. Order-group, order, item, and redemption snapshots preserve historical discount attribution.

## Payment lifecycle and gateway adapters

The order group is the payment target for a multi-store checkout: one payment covers its database-finalized `grand_total`, while its child orders receive synchronized payment status. Payment state remains separate from order fulfillment state. Online methods require a registered `PaymentGatewayAdapter`; no provider is registered by default, so payment initiation returns unavailable until a provider is deliberately configured. A gateway initiation response can only produce `processing`, never `paid`.

- `POST /api/v1/order-groups/{orderGroup}/payment` accepts `payment_method_id` and requires an `Idempotency-Key` header. Amounts are read from the locked order group. Replays return the original payment transaction; the same key with changed input conflicts.
- `POST /api/v1/payments/{payment}/cancel` requests provider cancellation, but does not change payment/order state until a verified provider webhook confirms it.
- `GET /api/v1/payments` and `GET /api/v1/payments/{payment}` provide the authenticated customer's payment history and status.
- `POST /api/v1/webhooks/payments/{provider}` is the unauthenticated, throttled provider callback endpoint. Each adapter verifies the request signature and parses its provider-specific event before any payment mutation. Callback event IDs are idempotent, event timestamps have a bounded replay window, and amount, currency, provider, payment and transaction references are matched. Rejected events retain only a payload hash and reason, not raw request content.
- Admins with `payments.view` can inspect `/api/v1/admin/payments`, `/api/v1/admin/payment-events`, and `/api/v1/admin/payment-reconciliations`. With `payments.manage`, they can request `/api/v1/admin/payments/{payment}/reconcile`; the adapter supplies observed provider data, and reconciliation only records comparison results.
- Refund requests reserve refundable balance atomically. Admins initiate provider refunds at `POST /api/v1/admin/refunds/{refund}/initiate` with an idempotency key. A request accepted by a provider remains `processing`; only a verified refund webhook can confirm success/failure. Manual admin refund-success routes are intentionally not exposed.

Payment methods separate public `configuration` from `secret_configuration`; the latter uses Laravel's encrypted cast and is hidden from serialization. Credential-like keys are rejected in public configuration and scrubbed from public API responses. Payment callback/refund events and reconciliation comparisons use `payment_events` and `payment_reconciliations`. The lifecycle migration must be reviewed and applied by an operator; it has not been run as part of this work.

When a provider call has an ambiguous network outcome, its payment remains `processing` and an audit event requests reconciliation rather than pretending it failed or succeeded. Expiration/cancellation releases remaining inventory reservations once and cancels unpaid order fulfillment. Verified success cannot revive an expired/cancelled group. A successful refund changes payment statuses and appends seller ledger debits only from explicit Admin order allocations; legacy successful refunds without allocations are audited for settlement reconciliation and do not guess a seller debit.

The Laravel scheduler runs `payments:expire` every minute; the deployment must run `schedule:run` (or a queue worker for a future asynchronous adapter implementation) for automatic expiration. The command operates only on overdue, active online payments.

## Seller settlement and payout

The immutable `seller_ledger_entries` table is the source of truth for balances. Each paid order records gross product earnings, seller-funded discounts, commission, service fee, and snapshot fixed fee in integer 1/100-IDR units. Platform-funded discounts and platform per-checkout fixed fees do not debit seller balances. HPP, packing, advertising, and buyer-paid shipping are not seller-settlement deductions. Historical `pricing_snapshot` values are used; pricing policy changes do not recalculate past orders.

Paid earnings begin in the pending bucket. The default `settlement_policies` row requires a paid Order in delivered/completed status, a delivered shipment, no pending/processing refund, and any configured post-delivery delay. Admins with `settlements.manage` can adjust eligible order statuses, delivery requirement, delay, and pending-refund blocking. Run the Laravel scheduler for `settlements:release`; eligibility is rechecked and each release is idempotent.

- Vendor financial reads: `GET /api/v1/vendor/settlements`, `/vendor/ledger`, and `/vendor/balance`. Vendor access is scoped to owned or authorized stores.
- Vendor payout: `POST /api/v1/vendor/payouts` with `store_id`, bank details, and `Idempotency-Key`. The payout amount is the entire locked available balance; client-supplied amounts are prohibited. Bank account/name fields are encrypted at rest and only masked values are returned. Requested funds are held immediately.
- Admin reads: `GET /api/v1/admin/settlements`, `/admin/ledger`, `/admin/payouts`, and `/admin/payouts/{payout}`. Policy is read/updated through `/admin/settlement-policy`; append-only corrections use `/admin/ledger/adjustments`.
- Admin payout transitions require `payouts.manage`: approve/reject, process with a manual transfer reference, and complete with an evidence reference or fail with a reason. No bank transfer provider is integrated; each status transition has an immutable audit event. Rejection, failure, and vendor cancellation release the hold.
- Admin refund initiation requires immutable per-Order allocations whose refund amounts sum to the provider refund. Seller debit and platform-funded portions are explicitly separated; only the seller debit is posted on verified refund success. A verified provider `reversed` refund event appends an opposite `refund_reversal` entry.

The settlement migration is pending and was not executed. PostgreSQL row-lock behavior and concurrent payout requests still require a dedicated PostgreSQL test environment; current feature tests use SQLite and do not prove cross-connection concurrency behavior.

## Returns and disputes

Customer return requests are scoped to delivered/completed orders that are paid or partially refunded. The default global return window is unset, so returns remain unavailable until an administrator configures the policy; product/category overrides can narrow or enable eligibility. Quantity availability is rechecked while locking the order. Return evidence is stored on the private local disk and is downloadable only through an authorized customer/vendor/admin endpoint.

- Customer: `GET /api/v1/returns`, `POST /api/v1/orders/{order}/returns`, `GET /api/v1/returns/{return}`, cancel or submit return shipment, and open/view order or return-linked disputes.
- Vendor: `/api/v1/vendor/returns` and `/api/v1/vendor/disputes` are store-scoped. Vendors may review/receive/inspect returns and respond to disputes but cannot make the final dispute decision.
- Admin: `/api/v1/admin/returns` and `/api/v1/admin/disputes` support review, policy/override configuration, assignment, resolution, and refund initiation. A refund request must explicitly specify seller debit and platform-funded portions; the existing payment lifecycle remains authoritative for provider-confirmed success.
- Permissions are separated into `returns.view`, `returns.manage`, `returns.review`, `returns.policy.manage`, `disputes.view`, `disputes.manage`, and `disputes.resolve`.

When enabled by policy, an open return or dispute places an immutable settlement hold without posting a ledger debit. Holds reduce payout-available balance and block settlement release. A non-refund dispute resolution releases its hold; a refund-recommended dispute keeps its hold until provider-confirmed refund success, then releases it. Refund failure does not debit seller balance or release the hold. A hold created after a manual payout has entered processing/completed is flagged for reconciliation; the system cannot reverse an external transfer.

The return/dispute migration is pending and was not executed. Feature tests use a SQLite fixture; PostgreSQL row locking and concurrent return creation/hold behavior have not been verified.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
