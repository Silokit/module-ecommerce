<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Payment;

use SiloKit\Contracts\Audit\AuditResult;
use SiloKit\Contracts\Context\SiloContext;
use SiloKit\Contracts\Database\WorkTransaction;
use SiloKit\Contracts\Error\ContractViolation;
use SiloKit\Contracts\Security\SecurityEvent;
use SiloKit\Contracts\Security\SecuritySignals;
use SiloKit\Contracts\Time\Clock;

/**
 * Provider webhooks, after the Hub has resolved the endpoint to this Silo (spec 3.4.1; contracts
 * webhook-route, webhook-processing-result, webhook-event machine). In order: route, secret,
 * signature over the raw bytes, replay protection, the intent in this Silo, the provider account,
 * amount and currency, a known status event, and deduplication by provider, account, event id and type.
 * Anything that fails is quarantined and can't have a financial effect.
 *
 * Even a perfect webhook doesn't move money: a signature is not proof of collection (spec 6.7). It
 * records the event and asks for verification; PaymentIntents::verify() then reads the provider's API.
 * Rejected signatures are reported to Sniffer Dog (smell 5, fake webhooks).
 */
final class Webhooks
{
    private const CHECKS = ['route_resolved', 'signature', 'replay_protection', 'intent_matched', 'provider_account', 'amount_currency', 'status_evidence', 'deduplication'];

    public function __construct(
        private readonly PaymentIntents $intents,
        private readonly WebhookSecrets $secrets,
        private readonly Clock $clock,
        private readonly ?SecuritySignals $signals = null,
    ) {
    }

    /**
     * @param array<string, mixed> $route contracts payment/webhook-route, as the Hub resolved it
     * @param array<string, string> $headers
     * @return array<string, mixed> contracts payment/webhook-processing-result
     */
    public function process(WorkTransaction $tx, SiloContext $system, array $route, string $rawBody, array $headers): array
    {
        $now = $this->clock->now();
        $checks = array_fill_keys(self::CHECKS, 'not_run');
        $digest = 'sha256:' . hash('sha256', $rawBody);
        $headers = array_change_key_case($headers, CASE_LOWER);
        // By reference: the checks are filled in after this closure is made (an arrow fn would copy them).
        $record = function (string $status, ?string $reason, ?ProviderEvent $event = null, ?string $intentId = null) use ($tx, $system, &$route, $digest, $now, &$checks): array {
            return $this->record($tx, $system, $route, $digest, $now->toString(), $checks, $status, $reason, $event, $intentId);
        };

        foreach (['endpoint_ref', 'silo_id', 'provider', 'provider_account_id', 'secret_ref', 'status'] as $key) {
            if (!\is_string($route[$key] ?? null) || $route[$key] === '') {
                throw ContractViolation::validation("The resolved route has no {$key}.");
            }
        }
        if ($route['status'] !== 'active' || $route['silo_id'] !== $system->siloId->value) {
            $checks['route_resolved'] = 'failed';

            return $record('quarantined', 'route_not_active_for_this_silo');
        }
        $checks['route_resolved'] = 'passed';
        try {
            $adapter = $this->intents->adapter($route['provider']);
            $secret = $this->secrets->secret($route['secret_ref']);
        } catch (\Throwable) {
            $checks['signature'] = 'not_run';

            return $record('quarantined', 'secret_or_adapter_unavailable');
        }

        $verified = $adapter->verify($rawBody, $headers, $secret, $now->value);
        $checks['signature'] = $verified['signature'];
        $checks['replay_protection'] = $verified['replay_protection'];
        if ($verified['signature'] !== 'passed' || $verified['replay_protection'] === 'failed') {
            $this->report($route['endpoint_ref']);

            return $record('quarantined', $verified['signature'] !== 'passed' ? 'signature_invalid' : 'replayed');
        }

        try {
            $event = $adapter->parse($rawBody);
        } catch (\Throwable) {
            $checks['status_evidence'] = 'failed';

            return $record('quarantined', 'unrecognised_event');
        }
        $intent = $this->matchIntent($tx, $event->paymentIntentId);
        $checks['intent_matched'] = $intent !== null && $intent['provider'] === $route['provider']
            && ($intent['provider_reference'] === null || $intent['provider_reference'] === $event->providerReference) ? 'passed' : 'failed';
        if ($checks['intent_matched'] === 'failed') {
            return $record('quarantined', 'no_matching_intent_in_this_silo', $event);
        }
        $checks['provider_account'] = $event->providerAccountId === $route['provider_account_id'] && $intent['provider_account_id'] === $route['provider_account_id'] ? 'passed' : 'failed';
        if ($checks['provider_account'] === 'failed') {
            return $record('quarantined', 'provider_account_mismatch', $event, $intent['payment_intent_id']);
        }
        $checks['amount_currency'] = $event->amount->minor === (int) $intent['amount_minor'] && $event->amount->currency->code === $intent['currency'] ? 'passed' : 'failed';
        if ($checks['amount_currency'] === 'failed') {
            return $record('quarantined', 'amount_or_currency_mismatch', $event, $intent['payment_intent_id']);
        }
        $checks['status_evidence'] = 'passed'; // a known status event; proof comes from the provider's API

        $dup = $tx->connection()->prepare("SELECT 1 FROM ecommerce_webhook_events WHERE provider = :p AND provider_account_id = :a AND provider_event_id = :e
            AND event_type = :t AND status IN ('verified', 'applied', 'recorded_no_effect')");
        $dup->execute(['p' => $route['provider'], 'a' => $event->providerAccountId, 'e' => $event->eventId, 't' => $event->type]);
        $checks['deduplication'] = 'passed';
        if ($dup->fetchColumn() !== false) {
            return $record('duplicate_ignored', null, $event, $intent['payment_intent_id']);
        }
        $tx->connection()->prepare('UPDATE ecommerce_payment_intents SET verification_requested_at = now() WHERE payment_intent_id = :id')
            ->execute(['id' => $intent['payment_intent_id']]);

        return $record('recorded_no_effect', null, $event, $intent['payment_intent_id']);
    }

    /** @return array<string, mixed>|null */
    private function matchIntent(WorkTransaction $tx, string $intentId): ?array
    {
        if (preg_match('/^pin_[0-9A-HJKMNP-TV-Z]{26}$/D', $intentId) !== 1) {
            return null;
        }
        $q = $tx->connection()->prepare('SELECT payment_intent_id, provider, provider_account_id, provider_reference, amount_minor::text AS amount_minor, currency
            FROM ecommerce_payment_intents WHERE payment_intent_id = :id');
        $q->execute(['id' => $intentId]);
        $row = $q->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row; // row-level security: only this Silo's intents exist here
    }

    /**
     * @param array<string, mixed> $route @param array<string, string> $checks
     * @return array<string, mixed> contracts payment/webhook-processing-result
     */
    private function record(WorkTransaction $tx, SiloContext $system, array $route, string $digest, string $receivedAt, array $checks, string $status,
        ?string $reason, ?ProviderEvent $event, ?string $intentId): array
    {
        if (!\in_array($status, ['quarantined', 'duplicate_ignored', 'recorded_no_effect'], true)) {
            throw ContractViolation::validation('Webhooks here end quarantined, duplicate or recorded.');
        }
        $tx->connection()->prepare('INSERT INTO ecommerce_webhook_events (endpoint_ref, provider, provider_account_id, provider_event_id, event_type,
                payment_intent_id, payload_digest, received_at, status, checks, quarantine_reason)
            VALUES (:ep, :p, :a, :e, :t, :i, :d, :r, :s, :c::jsonb, :q)')->execute([
            'ep' => $route['endpoint_ref'], 'p' => $route['provider'], 'a' => $route['provider_account_id'], 'e' => $event?->eventId, 't' => $event?->type, 'i' => $intentId,
            'd' => $digest, 'r' => $receivedAt, 's' => $status, 'c' => json_encode($checks, JSON_THROW_ON_ERROR), 'q' => $reason]);
        $tx->audit()->record($system, 'RECEIVE_WEBHOOK', 'webhook_endpoint', $route['endpoint_ref'],
            $status === 'quarantined' ? AuditResult::Denied : AuditResult::Success, $reason ?? $status, null,
            ['payload_digest' => $digest, 'payment_intent_id' => $intentId, 'outcome' => $status]);

        return ['endpoint_ref' => $route['endpoint_ref'], 'received_at' => $receivedAt, 'payload_digest' => $digest, 'checks' => $checks,
            'outcome' => $status, 'quarantine_reason' => $reason, 'financial_effect_ref' => null];
    }

    private function report(string $endpointRef): void
    {
        try {
            if ($this->signals !== null) {
                SecurityEvent::webhookRejected($endpointRef)->reportTo($this->signals, null);
            }
        } catch (\Throwable) {
            // Reporting never changes the outcome: the event is quarantined either way.
        }
    }
}
