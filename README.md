# SiloKit examples

| Example | What it shows |
| --- | --- |
| [`blank`](#blank) | The Blank template: SiloKit Core and nothing else, ready for your own application |
| [`marketplace`](#marketplace) | The thin marketplace example (D36): a complete simulated sale through the facade |

## blank

The **Blank** template (v12 §5): SiloKit Core only, for an application built from scratch.

- **Installs `silokit/module-core`** and boots from `silokit.yaml` (`modules: []`). Modules are added
  to `silokit.yaml` and with `composer require`. Until then the facade says they aren't installed and
  never installs anything itself.
- **Your code goes in `src/MyApp/`.** `Notes` is a placeholder feature showing the three rules every
  action follows: authorized by the Silo's Policy, run in a unit of work, and audited (denials too).
- **Your data:** your migrations live in `database/migrations/silo` and run in their own namespace
  (`app:myapp`). Every table holding business data has a `silo_id` and calls
  `silokit_protect_table()`. Core's migrator refuses to finish otherwise, and the test proves one
  Silo never sees another's rows.

```bash
cd blank
composer install
MYAPP_TEST_PG_DSN='pgsql:host=localhost;dbname=postgres' MYAPP_TEST_PG_USER=postgres MYAPP_TEST_PG_PASSWORD=… composer test
```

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
