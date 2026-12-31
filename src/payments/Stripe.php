<?php

namespace wedevstudios\quickshopstripe\payments;

use Craft;
use DateTimeImmutable;
use wedevstudios\quickshop\api\Basket;
use wedevstudios\quickshop\api\ConnectedPayment;
use wedevstudios\quickshop\api\Connection;
use wedevstudios\quickshop\api\DisputeState;
use wedevstudios\quickshop\api\EmbeddedPayment;
use wedevstudios\quickshop\api\Notes;
use wedevstudios\quickshop\api\PaymentForm;
use wedevstudios\quickshop\api\PaymentFormRequest;
use wedevstudios\quickshop\api\PaymentMessage;
use wedevstudios\quickshop\api\PaymentOffer;
use wedevstudios\quickshop\api\PaymentProblem;
use wedevstudios\quickshop\api\PaymentRequest;
use wedevstudios\quickshop\api\PaymentStart;
use wedevstudios\quickshop\api\PaymentState;
use wedevstudios\quickshop\api\RefundState;
use wedevstudios\quickshopstripe\models\Settings;

/**
 * Cards, Apple Pay, Google Pay and what else the Stripe account offers in a customer's country, in Stripe's own form on
 * the shop's checkout. Card details go from the customer's browser to Stripe and never come here.
 *
 * The shop's payment is a PaymentIntent. It's made when the order is, for the amount that the shop worked out; the
 * browser only confirms it.
 */
final class Stripe implements EmbeddedPayment, ConnectedPayment
{
    public const HANDLE = 'stripe';

    /** Stripe.js of the same release as {@see Client::VERSION}; the two belong together. */
    public const SCRIPT = 'https://js.stripe.com/endive/stripe.js';

    /** What the shop asks Stripe to tell it. */
    public const EVENTS = [
        'payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.processing', 'payment_intent.canceled', 'payment_intent.amount_capturable_updated',
        'charge.refunded', 'refund.created', 'refund.updated', 'refund.failed',
        'charge.dispute.created', 'charge.dispute.updated', 'charge.dispute.closed', 'charge.dispute.funds_withdrawn', 'charge.dispute.funds_reinstated',
    ];

    /** Stripe counts these in other units than the ISO does; see {@see units()}. */
    private const HUNDREDTHS = ['ISK', 'UGX'];
    private const NOT_TAKEN = ['MGA', 'MRU', 'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND', 'CLF', 'UYW'];

    /** Seconds for which a customer's saved cards can be shown. Stripe allows somewhat longer. */
    private const SESSION = 1200;

    public function __construct(private readonly Settings $settings, private readonly Notes $notes)
    {
    }

    public function handle(): string
    {
        return self::HANDLE;
    }

    public function offers(Basket $basket): array
    {
        if (!$this->isReady() || in_array($basket->currency, self::NOT_TAKEN, true)) {
            return [];
        }
        $label = $this->settings->label !== '' ? Craft::t('site', $this->settings->label) : Craft::t('quick-shop-stripe', 'Card and more');

        return [new PaymentOffer(self::HANDLE, $label, $this->settings->text !== '' ? Craft::t('site', $this->settings->text) : '')];
    }

    public function form(PaymentFormRequest $request): ?PaymentForm
    {
        if (!$this->isReady()) {
            return null;
        }
        $options = [
            'script' => self::SCRIPT,
            'key' => $this->settings->publishableKey(),
            'currency' => strtolower($request->currency),
            'factor' => self::units($request->currency),
            'locale' => $request->locale,
            'hold' => $this->settings->hold,
            'session' => $this->session($request->customerId),
            'problem' => Craft::t('quick-shop-stripe', 'That didn’t work. Please try again, or choose another way to pay.'),
        ];
        $text = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE);

        return new PaymentForm(
            '<div data-qshop-stripe="' . $text((string)json_encode($options, JSON_THROW_ON_ERROR)) . '"></div>'
                . '<noscript><p>' . $text(Craft::t('quick-shop-stripe', 'Paying here needs JavaScript. Please turn it on, or choose another way to pay.')) . '</p></noscript>',
            dirname(__DIR__) . '/web/stripe.js',
        );
    }

    public function start(PaymentRequest $request): PaymentStart
    {
        $mayHave = $request->customerId !== null && $this->settings->saveCards;
        try {
            $intent = $this->intent($request, $mayHave ? $this->customer((int)$request->customerId) : null, "start-$request->key");
        } catch (PaymentProblem $e) {
            if (!$mayHave || !Client::isMissing($e)) {
                throw $e;
            }
            // Somebody deleted the customer at Stripe.
            $this->notes->forget($this->customerNote((int)$request->customerId));
            $intent = $this->intent($request, $this->customer((int)$request->customerId), "start-again-$request->key");
        }

        // Without scripts there's no form: customers go back to where they were and choose another way to pay.
        return new PaymentStart(self::text($intent, 'id'), $request->cancelUrl, ['clientSecret' => self::text($intent, 'client_secret')]);
    }

    /**
     * @return array<string, mixed>
     */
    private function intent(PaymentRequest $request, ?string $customer, string $key): array
    {
        return $this->client()->post('payment_intents', array_filter([
            'amount' => $request->amount * self::units($request->currency),
            'currency' => strtolower($request->currency),
            'automatic_payment_methods' => ['enabled' => true],
            'capture_method' => $this->settings->hold ? 'manual' : 'automatic_async',
            'customer' => $customer,
            'description' => mb_substr(trim("$request->shopName $request->orderNumber"), 0, 500),
            'metadata' => ['order' => mb_substr($request->orderNumber, 0, 500), 'payment' => $request->key],
            'shipping' => self::shipping($request->shipping),
        ], static fn(mixed $value): bool => $value !== null), $key);
    }

    public function look(string $id): PaymentState
    {
        return $this->state($this->client()->get('payment_intents/' . rawurlencode($id), ['expand' => ['latest_charge']]));
    }

    public function settle(string $id, string $key): PaymentState
    {
        // The browser confirms the payment, and Stripe takes the money then. There's nothing left to do.
        return $this->look($id);
    }

    public function capture(string $id, string $reference, int $amount, string $currency, string $key): PaymentState
    {
        $this->client()->post('payment_intents/' . rawurlencode($id) . '/capture', ['amount_to_capture' => $amount * self::units($currency)], $key);

        return $this->look($id);
    }

    public function release(string $id, ?string $reference): void
    {
        try {
            $this->client()->post('payment_intents/' . rawurlencode($id) . '/cancel', ['cancellation_reason' => 'abandoned'], "release-$id");
        } catch (PaymentProblem $e) {
            // It's no problem when it was cancelled already.
            if ($e->temporary || $this->look($id)->status !== PaymentState::CANCELLED) {
                throw $e;
            }
        }
    }

    public function refund(string $id, string $reference, int $amount, string $currency, string $key): RefundState
    {
        return self::refundState($this->client()->post('refunds', ['payment_intent' => $id, 'amount' => $amount * self::units($currency), 'metadata' => ['refund' => $key]], $key));
    }

    /**
     * Stripe signs its messages, but the shop would have to keep another secret for that. It asks Stripe for the event
     * instead: what isn't there, Stripe never said. With a secret in the settings, the signature has to be right first.
     */
    public function hear(PaymentMessage $message): array
    {
        $secret = $this->settings->webhookSecret();
        if ($secret !== '' && !self::isSigned($message, $secret, time())) {
            throw new PaymentProblem('A message isn’t signed by Stripe.');
        }
        $said = json_decode($message->body, true);
        $id = is_array($said) ? self::text($said, 'id') : '';
        if (preg_match('/^evt_\w{8,100}$/D', $id) !== 1) {
            throw new PaymentProblem('A message isn’t from Stripe.');
        }
        try {
            $event = $this->client()->get("events/$id");
        } catch (PaymentProblem $e) {
            if (Client::isMissing($e)) {
                throw new PaymentProblem('Stripe knows nothing of a message.');
            }
            throw $e;
        }
        if (!in_array(self::text($event, 'type'), self::EVENTS, true)) {
            return [];
        }
        $object = (array)($event['data']['object'] ?? []);
        $payment = ($object['object'] ?? null) === 'payment_intent' ? self::text($object, 'id') : self::text($object, 'payment_intent');

        return $payment !== '' ? [$payment] : [];
    }

    /**
     * Whether a message has one of Stripe's signatures and isn't an old one sent again.
     */
    public static function isSigned(PaymentMessage $message, string $secret, int $now): bool
    {
        $time = '';
        $signatures = [];
        foreach (explode(',', $message->header('stripe-signature')) as $part) {
            [$name, $value] = explode('=', trim($part), 2) + ['', ''];
            if ($name === 't') {
                $time = $value;
            } elseif ($name === 'v1') {
                $signatures[] = $value;
            }
        }
        if (!ctype_digit($time) || abs($now - (int)$time) > 300) {
            return false;
        }
        $expected = hash_hmac('sha256', "$time.$message->body", $secret);

        return array_filter($signatures, static fn(string $signature): bool => hash_equals($expected, $signature)) !== [];
    }

    public function connect(string $messageUrl, array $hosts): Connection
    {
        $problem = $this->settings->problem();
        if ($problem !== '') {
            throw new PaymentProblem($problem);
        }
        // Asks for something small, to see that the key works.
        $this->client()->get('payment_intents', ['limit' => 1]);
        $notes = [];
        if ($messageUrl !== '') {
            try {
                $this->subscribe($messageUrl);
            } catch (PaymentProblem $e) {
                $notes[] = Craft::t('quick-shop-stripe', 'Stripe can’t tell the shop about payments yet: {problem}', ['problem' => $e->getMessage()]);
            }
        }
        foreach ($hosts as $host) {
            try {
                // Apple Pay and Google Pay are only shown on sites that Stripe has been told of.
                $this->client()->post('payment_method_domains', ['domain_name' => $host]);
            } catch (PaymentProblem $e) {
                $notes[] = Craft::t('quick-shop-stripe', 'Apple Pay and Google Pay can’t be used on {host} yet: {problem}', ['host' => $host, 'problem' => $e->getMessage()]);
            }
        }
        $this->notes->set($this->settings->account(), ['messages' => $notes === [] || $this->isSubscribed($messageUrl) ? $messageUrl : '', 'notes' => $notes]);

        return $this->connection($messageUrl);
    }

    public function connection(string $messageUrl): Connection
    {
        $known = $this->notes->get($this->settings->account());
        $problem = $this->settings->problem();

        return new Connection(
            name: 'Stripe',
            isOn: $this->settings->enabled,
            isTest: $this->settings->isTest(),
            hearsMessages: $messageUrl !== '' && ($known['messages'] ?? '') === $messageUrl,
            notes: array_values(array_filter([$problem, ...array_filter((array)($known['notes'] ?? []), is_string(...))])),
            settings: 'settings/plugins/quick-shop-stripe',
        );
    }

    /**
     * Has Stripe send messages to the shop, once.
     */
    private function subscribe(string $url): void
    {
        foreach ((array)($this->client()->get('webhook_endpoints', ['limit' => 100])['data'] ?? []) as $endpoint) {
            if (is_array($endpoint) && ($endpoint['url'] ?? null) === $url) {
                if (($endpoint['status'] ?? '') !== 'enabled' || array_diff(self::EVENTS, (array)($endpoint['enabled_events'] ?? [])) !== []) {
                    $this->client()->post('webhook_endpoints/' . rawurlencode(self::text($endpoint, 'id')), ['enabled_events' => self::EVENTS, 'disabled' => false]);
                }

                return;
            }
        }
        $this->client()->post('webhook_endpoints', ['url' => $url, 'enabled_events' => self::EVENTS, 'api_version' => Client::VERSION, 'description' => 'Quick Shop']);
    }

    private function isSubscribed(string $url): bool
    {
        try {
            return $url !== '' && in_array($url, array_column((array)($this->client()->get('webhook_endpoints', ['limit' => 100])['data'] ?? []), 'url'), true);
        } catch (PaymentProblem) {
            return false;
        }
    }

    /**
     * Forgets a customer at Stripe, and the cards saved there.
     */
    public function forget(int $customerId): void
    {
        $note = $this->customerNote($customerId);
        $id = $this->notes->get($note)['id'] ?? null;
        if (is_string($id) && $this->settings->secretKey() !== '') {
            try {
                $this->client()->delete('customers/' . rawurlencode($id));
            } catch (PaymentProblem $e) {
                if (!Client::isMissing($e)) {
                    // It's shown with the shop's add-ons, for somebody to do it there.
                    throw new PaymentProblem("The customer $id has to be deleted at Stripe by hand: {$e->getMessage()}", $e->temporary);
                }
            }
        }
        $this->notes->forget($note);
    }

    private function isReady(): bool
    {
        return $this->settings->enabled && $this->settings->problem() === '';
    }

    private function client(): Client
    {
        return new Client($this->settings->secretKey());
    }

    /**
     * What a customer is called at Stripe. Only those who signed in have one: cards are saved with it. Stripe gets no
     * more than the shop's number for them.
     */
    private function customer(int $customerId): string
    {
        $note = $this->customerNote($customerId);
        $id = $this->notes->get($note)['id'] ?? null;
        if (!is_string($id)) {
            $id = self::text($this->client()->post('customers', ['metadata' => ['shop_customer' => (string)$customerId]]), 'id');
            $this->notes->set($note, ['id' => $id]);
        }

        return $id;
    }

    private function customerNote(int $customerId): string
    {
        return "customer-$customerId-" . $this->settings->account();
    }

    /**
     * What lets the form show a customer's saved cards, and offer to save one; '' for guests.
     */
    private function session(?int $customerId): string
    {
        if ($customerId === null || !$this->settings->saveCards) {
            return '';
        }
        $key = 'quick-shop-stripe:session:' . $this->customerNote($customerId);
        $kept = Craft::$app->getCache()->get($key);
        if (is_string($kept)) {
            return $kept;
        }
        try {
            $secret = $this->askSession($customerId);
        } catch (PaymentProblem $e) {
            // The form works without.
            Craft::warning("Saved cards can’t be shown: {$e->getMessage()}", 'quick-shop');
            $secret = '';
        }
        // A failure isn't tried again with every page.
        Craft::$app->getCache()->set($key, $secret, $secret !== '' ? self::SESSION : 60);

        return $secret;
    }

    private function askSession(int $customerId, bool $isAgain = false): string
    {
        try {
            return self::text($this->client()->post('customer_sessions', [
                'customer' => $this->customer($customerId),
                'components' => ['payment_element' => ['enabled' => true, 'features' => [
                    'payment_method_redisplay' => 'enabled',
                    'payment_method_save' => 'enabled',
                    'payment_method_save_usage' => 'on_session',
                    'payment_method_remove' => 'enabled',
                ]]],
            ]), 'client_secret');
        } catch (PaymentProblem $e) {
            if ($isAgain || !Client::isMissing($e)) {
                throw $e;
            }
            // Somebody deleted the customer at Stripe.
            $this->notes->forget($this->customerNote($customerId));

            return $this->askSession($customerId, true);
        }
    }

    /**
     * @param array<string, mixed> $intent
     */
    private function state(array $intent): PaymentState
    {
        $currency = strtoupper(self::text($intent, 'currency'));
        $amount = self::amount($intent['amount'] ?? null, $currency);
        $charge = is_array($intent['latest_charge'] ?? null) ? $intent['latest_charge'] : [];
        $reference = self::text($charge, 'id') ?: null;
        $problem = is_array($intent['last_payment_error'] ?? null) ? trim(self::text($intent['last_payment_error'], 'decline_code') . ' ' . self::text($intent['last_payment_error'], 'message')) : '';
        switch (self::text($intent, 'status')) {
            case 'succeeded':
                $id = self::text($intent, 'id');

                return new PaymentState(PaymentState::PAID, self::amount($intent['amount_received'] ?? null, $currency), $currency, $reference, $this->refunds($id), disputes: ($charge['disputed'] ?? false) === true ? $this->disputes($id) : []);
            case 'requires_capture':
                $until = $charge['payment_method_details']['card']['capture_before'] ?? null;

                return new PaymentState(PaymentState::HELD, self::amount($intent['amount_capturable'] ?? null, $currency), $currency, $reference, until: is_int($until) ? new DateTimeImmutable("@$until") : null);
            case 'processing':
                return new PaymentState(PaymentState::PENDING, $amount, $currency, $reference);
            case 'canceled':
                return new PaymentState(PaymentState::CANCELLED, $amount, $currency, problem: self::text($intent, 'cancellation_reason'));
            default:
                // Waits for the customer, who can try again with another card.
                return new PaymentState(PaymentState::OPEN, $amount, $currency, problem: $problem);
        }
    }

    /**
     * @return RefundState[]
     */
    private function refunds(string $id): array
    {
        $rows = (array)($this->client()->get('refunds', ['payment_intent' => $id, 'limit' => 100])['data'] ?? []);

        return array_values(array_map(self::refundState(...), array_filter($rows, is_array(...))));
    }

    /**
     * @param array<string, mixed> $refund
     */
    private static function refundState(array $refund): RefundState
    {
        return new RefundState(match (self::text($refund, 'status')) {
            'succeeded' => RefundState::DONE,
            'failed', 'canceled' => RefundState::FAILED,
            default => RefundState::PENDING,
        }, self::text($refund, 'id'), self::amount($refund['amount'] ?? null, strtoupper(self::text($refund, 'currency'))), self::text((array)($refund['metadata'] ?? []), 'refund'), self::text($refund, 'failure_reason'));
    }

    /**
     * @return DisputeState[]
     */
    private function disputes(string $id): array
    {
        $disputes = [];
        foreach ((array)($this->client()->get('disputes', ['payment_intent' => $id, 'limit' => 100])['data'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $due = $row['evidence_details']['due_by'] ?? null;
            $disputes[] = new DisputeState(match (self::text($row, 'status')) {
                'won', 'warning_closed', 'prevented' => DisputeState::WON,
                'lost' => DisputeState::LOST,
                'needs_response', 'warning_needs_response', 'appeal_needs_response' => DisputeState::OPEN,
                default => DisputeState::WAITING,
            }, self::text($row, 'id'), self::amount($row['amount'] ?? null, strtoupper(self::text($row, 'currency'))), self::text($row, 'reason'), is_int($due) ? new DateTimeImmutable("@$due") : null, 'https://dashboard.stripe.com/' . ($this->settings->isTest() ? 'test/' : '') . 'disputes/' . rawurlencode(self::text($row, 'id')));
        }

        return $disputes;
    }

    /**
     * By how much Stripe's smallest unit is smaller than the shop's.
     */
    private static function units(string $currency): int
    {
        return in_array(strtoupper($currency), self::HUNDREDTHS, true) ? 100 : 1;
    }

    private static function amount(mixed $value, string $currency): int
    {
        return is_int($value) ? intdiv($value, self::units($currency)) : 0;
    }

    /**
     * @param array<string, string> $address With the fields of Craft's addresses
     * @return array<string, mixed>|null
     */
    private static function shipping(array $address): ?array
    {
        $name = trim($address['fullName'] ?? '') ?: trim($address['organization'] ?? '');
        if ($name === '' || ($address['addressLine1'] ?? '') === '') {
            return null;
        }

        return ['name' => $name, 'address' => array_filter([
            'line1' => $address['addressLine1'],
            'line2' => $address['addressLine2'] ?? '',
            'postal_code' => $address['postalCode'] ?? '',
            'city' => $address['locality'] ?? '',
            'state' => $address['administrativeArea'] ?? '',
            'country' => $address['countryCode'] ?? '',
        ], static fn(string $value): bool => $value !== '')];
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function text(array $data, string $name): string
    {
        return is_string($data[$name] ?? null) ? $data[$name] : '';
    }
}
