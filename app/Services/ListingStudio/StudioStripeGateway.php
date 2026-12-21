<?php

namespace App\Services\ListingStudio;

use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/** All provider calls are outside SQLite write transactions. No SDK automatic POST retry. */
class StudioStripeGateway
{
    private ?StripeClient $client = null;

    public function account(): array
    {
        return $this->client()->accounts->retrieve()->toArray();
    }

    public function event(string $id): array
    {
        return $this->client()->events->retrieve($id)->toArray();
    }

    public function price(string $id): array
    {
        return $this->client()->prices->retrieve($id)->toArray();
    }

    public function coupon(string $id): array
    {
        return $this->client()->coupons->retrieve($id)->toArray();
    }

    public function customers(string $email): array
    {
        return $this->client()->customers->all(['email' => $email, 'limit' => 100])->toArray();
    }

    public function customer(string $id): array
    {
        return $this->client()->customers->retrieve($id)->toArray();
    }

    public function createCustomer(array $parameters, string $key): array
    {
        return $this->client()->customers->create($parameters, ['idempotency_key' => $key])->toArray();
    }

    public function createCheckout(array $parameters, string $key): array
    {
        return $this->client()->checkout->sessions->create($parameters, ['idempotency_key' => $key])->toArray();
    }

    public function checkout(string $id): array
    {
        return $this->client()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent', 'line_items', 'subscription']])->toArray();
    }

    public function expireCheckout(string $id, string $key): array
    {
        return $this->client()->checkout->sessions->expire($id, [], ['idempotency_key' => $key])->toArray();
    }

    public function checkouts(string $customer, int $since): array
    {
        return $this->client()->checkout->sessions->all(['customer' => $customer, 'created' => ['gte' => $since], 'limit' => 100])->toArray();
    }

    public function refunds(string $intent, ?string $after = null): array
    {
        return $this->client()->refunds->all(['payment_intent' => $intent, 'limit' => 100,
            'expand' => ['data.payment_intent', 'data.charge'],
            ...($after === null ? [] : ['starting_after' => $after])])->toArray();
    }

    public function subscriptions(string $customer): array
    {
        return $this->client()->subscriptions->all(['customer' => $customer, 'status' => 'all', 'limit' => 100])->toArray();
    }

    public function subscription(string $id): array
    {
        return $this->client()->subscriptions->retrieve($id, ['expand' => ['customer', 'latest_invoice']])->toArray();
    }

    public function previewSubscription(array $parameters): array
    {
        // Stripe's preview POST does not create an invoice or attempt payment.
        return $this->client()->invoices->createPreview($parameters)->toArray();
    }

    public function updateSubscription(string $id, array $parameters, string $key): array
    {
        return $this->client()->subscriptions->update($id, $parameters, ['idempotency_key' => $key])->toArray();
    }

    public function invoice(string $id): array
    {
        return $this->client()->invoices->retrieve($id)->toArray();
    }

    public function schedule(string $id): array
    {
        return $this->client()->subscriptionSchedules->retrieve($id)->toArray();
    }

    public function createSchedule(string $subscription, string $key): array
    {
        return $this->client()->subscriptionSchedules->create(['from_subscription' => $subscription], ['idempotency_key' => $key])->toArray();
    }

    public function updateSchedule(string $id, array $parameters, string $key): array
    {
        return $this->client()->subscriptionSchedules->update($id, $parameters, ['idempotency_key' => $key])->toArray();
    }

    public function releaseSchedule(string $id, string $key): array
    {
        return $this->client()->subscriptionSchedules->release($id, ['preserve_cancel_date' => true], ['idempotency_key' => $key])->toArray();
    }

    public function portal(string $customer, string $returnUrl): array
    {
        return $this->client()->billingPortal->sessions->create(['customer' => $customer, 'return_url' => $returnUrl])->toArray();
    }

    public function refund(string $id): array
    {
        return $this->client()->refunds->retrieve($id, ['expand' => ['charge', 'payment_intent']])->toArray();
    }

    public function createRefund(array $parameters, string $key): array
    {
        return $this->client()->refunds->create($parameters, ['idempotency_key' => $key])->toArray();
    }

    protected function client(): StripeClient
    {
        if ($this->client) {
            return $this->client;
        }
        $key = trim((string) config('listing-studio.stripe_secret_key'));
        if ($key === '') {
            throw new StudioPaymentException('checkout_unavailable', 'Billing is temporarily unavailable.', 503);
        }
        $http = new CurlClient;
        $http->setConnectTimeout(5);
        $http->setTimeout(15);
        // Stripe's default global transport is replaced only with bounded network timings.
        \Stripe\ApiRequestor::setHttpClient($http);

        return $this->client = new StripeClient(['api_key' => $key, 'stripe_version' => '2025-09-30.clover', 'max_network_retries' => 0]);
    }
}
