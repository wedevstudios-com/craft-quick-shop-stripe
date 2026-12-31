<?php

namespace wedevstudios\quickshopstripe\tests\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use wedevstudios\quickshopstripe\payments\Client;

/**
 * Stripe as the shop sees it: answers like its test mode, keeps what it was told, and does each thing once per
 * idempotency key. What it knows is in a file, so the tests and their web server talk to the same one. Without the file,
 * nothing can be reached.
 */
final class FakeStripe
{
    private static function file(): string
    {
        return getenv('QSHOP_TEST_RUN') . '/stripe.json';
    }

    public static function start(): self
    {
        file_put_contents(self::file(), json_encode(['next' => 1, 'payment_intents' => [], 'refunds' => [], 'disputes' => [], 'customers' => [], 'webhook_endpoints' => [], 'payment_method_domains' => [], 'events' => [], 'done' => [], 'fail' => [], 'lose' => [], 'log' => [], 'refund' => 'succeeded']));

        return self::use();
    }

    public static function use(): self
    {
        return Client::$handler = new self();
    }

    public static function stop(): void
    {
        @unlink(self::file());
    }

    /** @return array<string, mixed> */
    public function know(): array
    {
        return json_decode((string)file_get_contents(self::file()), true);
    }

    /** @param array<string, mixed> $values */
    public function set(array $values): void
    {
        $this->with(static fn(array &$all) => $all = $values + $all);
    }

    /** @param array<string, mixed> $values */
    public function change(string $kind, string $id, array $values): void
    {
        $this->with(static fn(array &$all) => $all[$kind][$id] = $values + ($all[$kind][$id] ?? []));
    }

    /** The customer fills in the form and confirms, which ends as asked for. */
    public function pay(string $intent, string $status = 'succeeded'): void
    {
        $this->with(static function(array &$all) use ($intent, $status): void {
            $payment = &$all['payment_intents'][$intent];
            if ($status === 'declined') {
                $payment = ['status' => 'requires_payment_method', 'last_payment_error' => ['code' => 'card_declined', 'decline_code' => 'generic_decline', 'message' => 'Your card was declined.']] + $payment;

                return;
            }
            if ($status === 'succeeded' && $payment['capture_method'] === 'manual') {
                $status = 'requires_capture';
            }
            $payment = [
                'status' => $status,
                'amount_received' => $status === 'succeeded' ? $payment['amount'] : 0,
                'amount_capturable' => $status === 'requires_capture' ? $payment['amount'] : 0,
                'last_payment_error' => null,
                'latest_charge' => ['id' => 'ch_test' . $all['next']++, 'object' => 'charge', 'disputed' => false, 'payment_method_details' => ['card' => ['capture_before' => $status === 'requires_capture' ? time() + 7 * 86400 : null]]],
            ] + $payment;
        });
    }

    /** @return string[] Requests as "METHOD path" */
    public function log(string $pattern = '//'): array
    {
        return array_values(preg_grep($pattern, $this->know()['log']) ?: []);
    }

    /** @param array<string, mixed> $options */
    public function __invoke(RequestInterface $request, array $options): PromiseInterface
    {
        if (!is_file(self::file())) {
            throw new \RuntimeException("A test tried to open {$request->getUri()}.");
        }
        $lost = false;
        [$status, $data] = $this->with(function(array &$all) use ($request, &$lost): array {
            $what = $request->getMethod() . ' ' . substr($request->getUri()->getPath(), 4);
            $all['log'][] = $what;
            foreach (['fail', 'lose'] as $kind) {
                foreach ($all[$kind] as $pattern => $times) {
                    if ($times > 0 && preg_match($pattern, $what) === 1) {
                        $all[$kind][$pattern]--;
                        if ($kind === 'fail') {
                            return self::no(500, 'api_error', 'Something went wrong.');
                        }
                        $lost = true;
                    }
                }
            }
            if (!str_starts_with((string)$request->getUri(), 'https://api.stripe.com/v1/') || $request->getHeaderLine('Stripe-Version') !== Client::VERSION) {
                return self::no(400, 'unexpected', 'Not what the add-on should send.');
            }
            $token = substr($request->getHeaderLine('Authorization'), 7);
            if ($token !== getenv('STRIPE_TEST_SECRET')) {
                return self::no(401, 'api_key_invalid', "Invalid API Key provided: $token");
            }
            parse_str($request->getMethod() === 'GET' ? $request->getUri()->getQuery() : (string)$request->getBody(), $data);
            $key = $request->getHeaderLine('Idempotency-Key');
            if ($key !== '' && isset($all['done'][$key])) {
                return $all['done'][$key][0] === [$what, $data] ? $all['done'][$key][1] : self::no(400, 'idempotency_error', 'The key was used for something else.');
            }
            $answer = self::answer($all, $what, $data);
            if ($key !== '') {
                $all['done'][$key] = [[$what, $data], $answer];
            }

            return $answer;
        });
        if ($lost) {
            throw new ConnectException('The line went dead.', $request);
        }

        return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], (string)json_encode($data)));
    }

    /** @return array{int, array<string, mixed>} */
    private static function no(int $status, string $code, string $message): array
    {
        return [$status, ['error' => ['code' => $code, 'message' => $message, 'type' => 'invalid_request_error']]];
    }

    /**
     * @param array<string, mixed> $all
     * @param array<string, mixed> $data
     * @return array{int, array<string, mixed>}
     */
    private static function answer(array &$all, string $what, array $data): array
    {
        [$method, $path] = explode(' ', $what);
        [$kind, $id, $do] = explode('/', $path) + ['', '', ''];
        $missing = self::no(404, 'resource_missing', "No such $kind: '$id'");
        $new = static function(string $prefix, array $values) use (&$all, $kind): array {
            $id = sprintf('%s_test%08d', $prefix, $all['next']++);

            return [200, $all[$kind][$id] = ['id' => $id] + $values];
        };
        if ($method === 'GET' && $id === '') {
            $rows = array_values(array_filter($all[$kind], static fn(array $row): bool => !isset($data['payment_intent']) || $row['payment_intent'] === $data['payment_intent']));

            return [200, ['object' => 'list', 'data' => $rows, 'has_more' => false]];
        }
        if ($id !== '' && !isset($all[$kind][$id])) {
            return $missing;
        }
        if ($method === 'GET') {
            return [200, $all[$kind][$id]];
        }
        if ($method === 'DELETE') {
            unset($all[$kind][$id]);

            return [200, ['id' => $id, 'deleted' => true]];
        }
        if (isset($data['customer']) && !isset($all['customers'][$data['customer']])) {
            return self::no(400, 'resource_missing', "No such customer: '{$data['customer']}'");
        }
        switch ("$kind/$do") {
            case 'payment_intents/':
                if ((int)$data['amount'] < 50) {
                    return self::no(400, 'amount_too_small', 'Amount must be at least €0.50.');
                }
                [$status, $payment] = $new('pi', ['object' => 'payment_intent', 'status' => 'requires_payment_method', 'latest_charge' => null, 'amount_received' => 0, 'amount' => (int)$data['amount']] + $data);
                $payment['client_secret'] = $payment['id'] . '_secret_test';

                return [$status, $all[$kind][$payment['id']] = $payment];
            case 'payment_intents/capture':
                if ($all[$kind][$id]['status'] !== 'requires_capture') {
                    return self::no(400, 'payment_intent_unexpected_state', 'It can’t be captured.');
                }
                $all[$kind][$id] = ['status' => 'succeeded', 'amount_received' => (int)$data['amount_to_capture']] + $all[$kind][$id];

                return [200, $all[$kind][$id]];
            case 'payment_intents/cancel':
                if (in_array($all[$kind][$id]['status'], ['succeeded', 'canceled', 'processing'], true)) {
                    return self::no(400, 'payment_intent_unexpected_state', 'It can’t be cancelled.');
                }
                $all[$kind][$id] = ['status' => 'canceled', 'cancellation_reason' => $data['cancellation_reason']] + $all[$kind][$id];

                return [200, $all[$kind][$id]];
            case 'refunds/':
                $payment = $all['payment_intents'][$data['payment_intent']] ?? null;
                $back = array_sum(array_map(static fn(array $refund): int => $refund['payment_intent'] === $data['payment_intent'] && $refund['status'] !== 'failed' ? $refund['amount'] : 0, $all['refunds']));
                if ($payment === null || $back + (int)$data['amount'] > $payment['amount_received']) {
                    return self::no(400, 'charge_already_refunded', 'That’s more than was paid.');
                }

                return $new('re', ['object' => 'refund', 'status' => $all['refund'], 'currency' => $payment['currency'], 'amount' => (int)$data['amount']] + $data);
            case 'customers/':
                return $new('cus', $data);
            case 'customer_sessions/':
                return [200, ['client_secret' => "cuss_secret_{$data['customer']}_" . $all['next']++]];
            case 'webhook_endpoints/':
                if ($id !== '') {
                    return [200, $all[$kind][$id] = ['status' => 'enabled'] + $data + $all[$kind][$id]];
                }

                return $new('we', ['status' => 'enabled'] + $data);
            case 'payment_method_domains/':
                return $new('pmd', $data);
        }

        return $missing;
    }

    private function with(callable $work): mixed
    {
        $file = fopen(self::file(), 'c+');
        flock($file, LOCK_EX);
        $all = json_decode((string)stream_get_contents($file), true);
        try {
            return $work($all);
        } finally {
            ftruncate($file, 0);
            rewind($file);
            fwrite($file, (string)json_encode($all));
            fclose($file);
        }
    }
}
