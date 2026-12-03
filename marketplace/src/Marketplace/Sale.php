<?php

declare(strict_types=1);

namespace Marketplace;

use SiloKit\Contracts\Context\AuthenticatedRequest;
use SiloKit\Contracts\Context\AuthenticationAssurance;
use SiloKit\Contracts\Context\Principal;
use SiloKit\Contracts\Context\RiskLevel;
use SiloKit\Contracts\Context\SecurityContext;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Identifier\Id;
use SiloKit\Contracts\Identifier\IdType;
use SiloKit\Contracts\Idempotency\IdempotencyKey;
use SiloKit\Contracts\Money\Currency;
use SiloKit\Contracts\Money\Money;
use SiloKit\Core\Boot\Application;
use SiloKit\Ecommerce\EcommerceModule;
use SiloKit\Ecommerce\Payment\ProviderStatus;
use SiloKit\Ecommerce\Payment\TestProvider;

/**
 * A complete simulated sale, the way an application does it: people resolved by Core (PERSON /
 * PERSONA / SILO, live membership checks), every step through `$kit->extension('ecommerce')`, every
 * step authorized by the Silo's stored Policy. The test payment provider stands in for a real one;
 * no money moves.
 */
final class Sale
{
    /** @var array<string, SiloContext> */
    private array $as = [];
    private EcommerceModule $shop;

    /** @param array<string, array{person: string, persona: string}> $people */
    public function __construct(private readonly Application $app, array $people, private readonly ?\Closure $say = null)
    {
        $kit = $app->facade(Setup::SHOP);
        $shop = $kit->extension('ecommerce');
        \assert($shop instanceof EcommerceModule);
        $this->shop = $shop;
        foreach ($people as $role => $ids) {
            $this->as[$role] = $app->kernel->context(new AuthenticatedRequest(Principal::persona(Id::of(IdType::Person, $ids['person']), Id::of(IdType::Persona, $ids['persona'])),
                Id::generate(IdType::Request), Id::generate(IdType::Correlation), new SecurityContext('198.51.100.7', "device-{$role}", AuthenticationAssurance::MultiFactor, RiskLevel::Low),
                Setup::SHOP), live: true);
        }
    }

    /** @return array{order: array<string, mixed>, seller_available: string} */
    public function run(): array
    {
        $s = $this->shop;
        $rule = Id::generate(IdType::FeeRule)->value;
        $this->step('finance', 'sets a 10% platform fee', fn ($tx, $me) => $s->fees->define($tx, $me, ['fee_rule_id' => $rule, 'version' => '1.0.0',
            'type' => 'basis_points', 'basis_points' => 1000, 'rounding' => 'half_up', 'payer' => 'seller', 'effective_from' => '2026-01-01T00:00:00Z']));
        $product = $this->step('seller', 'lists a product at R45.00', fn ($tx, $me) => $s->orders->createProduct($tx, $me, 'Vetkoek box', Money::of(4500, 'ZAR')));
        $order = $this->step('buyer', 'orders two', fn ($tx, $me) => $s->orders->create($tx, $me, ['seller_persona_id' => $this->as['seller']->principal->personaId->value,
            'lines' => [['product_id' => $product['product_id'], 'quantity' => 2]]], IdempotencyKey::of('market-order-' . bin2hex(random_bytes(6)))));
        $orderId = Id::of(IdType::Order, $order['order_id']);
        $this->step('buyer', 'checks out (the money will be held in escrow)', fn ($tx, $me) => $s->orders->checkout($tx, $me, $orderId));
        $account = Id::generate(IdType::ProviderAccount);
        $intent = $this->step('buyer', 'pays with the test provider', fn ($tx, $me) => $s->payments->createForOrder($tx, $me,
            ['order_id' => $order['order_id'], 'provider' => TestProvider::NAME, 'provider_account_id' => $account->value]));
        $reference = $s->testProvider->startCollection($intent);
        $intentId = Id::of(IdType::PaymentIntent, $intent['payment_intent_id']);
        $this->step('payments', 'records the provider reference', fn ($tx, $me) => $s->payments->submitted($tx, $me, $intentId, $reference));
        // The simulated provider reports the money collected; SiloKit then verifies it with the provider's API.
        $s->testProvider->collections[$reference] = new ProviderStatus('collected', $account->value, $reference, Money::fromContract($order['total']), '2026-12-03T10:00:00Z', true);
        $s->payments->verify($s->work, $this->as['payments'], $intentId);
        $this->say('payments', 'verifies the payment with the provider: the escrow is funded');
        $this->step('seller', 'delivers', fn ($tx, $me) => $s->orders->deliver($tx, $me, $orderId));
        $done = $this->step('buyer', 'confirms delivery (escrow released to the seller)', fn ($tx, $me) => $s->orders->confirm($tx, $me, $orderId, IdempotencyKey::of('confirm-' . $order['order_id'])));

        $wallet = $this->step('seller', 'checks their wallet', fn ($tx, $me) => $s->wallets->projection($tx, $me,
            Id::of(IdType::Wallet, $s->wallets->open($tx, $me, $me->principal->personaId, Currency::of('ZAR'))['wallet_id'])));
        return ['order' => $done, 'seller_available' => $wallet['balances']['available']];
    }

    private function step(string $role, string $what, callable $fn): mixed
    {
        $result = $this->shop->work->run($this->as[$role], fn (WorkTransaction $tx) => $fn($tx, $this->as[$role]));
        $this->say($role, $what);

        return $result;
    }

    private function say(string $role, string $what): void
    {
        if ($this->say !== null) {
            ($this->say)("{$role} {$what}");
        }
    }
}
