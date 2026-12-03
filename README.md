# SiloKit examples

## marketplace

The thin marketplace example ([D36](https://github.com/Silokit/docs/blob/main/decisions.md#d36)): proof
that SiloKit works the way an application uses it.

1. **Installs SiloKit with Composer:** `silokit/module-core`, `module-security` and `module-ecommerce`.
2. **Boots from `silokit.yaml`** and runtime configuration (`config/runtime.php`, from the
   environment) with `Boot::application()`. Nothing is hand-wired: Core finds the installed modules,
   checks them against the pins in `silokit.yaml`, and boots them in order.
3. **Runs a complete simulated sale through the facade** (`$kit->extension('ecommerce')`). Core resolves
   each person through the Hub (PERSON / PERSONA / SILO), and the Silo's stored Policy authorizes each
   step:
   - finance sets a 10% fee;
   - the seller lists a product;
   - the buyer orders, checks out and pays with the test provider;
   - the payment is verified with the provider;
   - the seller delivers;
   - the buyer confirms, which releases the escrow;
   - the seller has R81.00 of R90.00 in their wallet, the rest is the fee.
4. **Is tested in CI against PostgreSQL 16**, including the Ledger balancing and the escrow invariant.

`src/Marketplace/Setup.php` is the operator's part, done once: databases, an application role (never a
superuser, because Silo isolation is forced row-level security), migrations, the Silo, its people and
its Policy. SiloKit has no API for registering people or Policy documents yet, so setup seeds them
directly. The sale itself never touches a SiloKit table.

No real money: the test provider stands in for a payment provider.

```bash
cd marketplace
composer install
MARKETPLACE_TEST_PG_DSN='pgsql:host=localhost;dbname=postgres' MARKETPLACE_TEST_PG_USER=postgres MARKETPLACE_TEST_PG_PASSWORD=… composer test
# … composer demo   prints each step
```

Working on SiloKit itself, against local checkouts in `../sdk/php`:
`COMPOSER=composer.local.json composer install`, then `scripts/test-postgres.sh` (Docker).
