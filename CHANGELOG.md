# Release Notes for Printful Store

## 1.0.0 - Unreleased
- Initial release, converted from the `printful-store` module built for In Search of Bears.
- Settings page with env-var-backed credentials, product section/entry type, and field handles.
- Orders are saved when the PayPal order is created, and the captured amount is verified before sending to Printful.
- Shipping rates are quoted and kept server-side.
- Printful orders reference sync variants, so they print with the store's files.
- Printful orders are created as drafts unless "Confirm Printful orders automatically" is on.
- Webhook is authenticated with a URL token, and product syncs run in a queue job.
- Product sync pages through the whole catalog, keeps editor content, and disables removed products.
- Store Orders CP section with status filters and retry.
