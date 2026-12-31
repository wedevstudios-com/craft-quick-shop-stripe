<?php

namespace wedevstudios\quickshopstripe\payments;

use Craft;
use GuzzleHttp\Exception\GuzzleException;
use wedevstudios\quickshop\api\PaymentProblem;

/**
 * Talks to Stripe's API. Every request says which version of it is meant, so nothing changes when the account's does.
 */
final class Client
{
    public const VERSION = '2026-12-16.endive';
    private const URL = 'https://api.stripe.com/v1/';

    /** @var callable|null Answers instead of Stripe, in tests */
    public static $handler = null;

    public function __construct(private readonly string $secretKey)
    {
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws PaymentProblem
     */
    public function get(string $path, array $params = []): array
    {
        return $this->ask('GET', $path, ['query' => self::encoded($params)]);
    }

    /**
     * @param array<string, mixed> $params
     * @param string $key Stripe does something once per key, however often it's asked
     * @return array<string, mixed>
     * @throws PaymentProblem
     */
    public function post(string $path, array $params = [], string $key = ''): array
    {
        return $this->ask('POST', $path, ['body' => self::encoded($params), 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'] + ($key !== '' ? ['Idempotency-Key' => $key] : [])]);
    }

    /**
     * @throws PaymentProblem
     */
    public function delete(string $path): void
    {
        $this->ask('DELETE', $path, []);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function ask(string $method, string $path, array $options): array
    {
        $options['headers'] = ($options['headers'] ?? []) + ['Authorization' => "Bearer $this->secretKey", 'Stripe-Version' => self::VERSION, 'Accept' => 'application/json'];
        $options += ['http_errors' => false, 'allow_redirects' => false, 'connect_timeout' => 5, 'timeout' => 20];
        try {
            $response = Craft::createGuzzleClient(self::$handler !== null ? ['handler' => self::$handler] : [])->request($method, self::URL . $path, $options);
        } catch (GuzzleException $e) {
            // Its message can have the whole address in it, and the address an ID.
            throw new PaymentProblem('Stripe can’t be reached (' . (new \ReflectionClass($e))->getShortName() . ').', true);
        }
        $status = $response->getStatusCode();
        $data = json_decode((string)$response->getBody(), true);
        if ($status >= 200 && $status < 300 && is_array($data)) {
            return $data;
        }
        $error = is_array($data) && is_array($data['error'] ?? null) ? $data['error'] : [];
        $text = static fn(string $name): string => is_string($error[$name] ?? null) ? $error[$name] : '';
        $message = trim("Stripe answered with $status " . implode(' ', array_filter([$text('code'), $text('decline_code'), $text('message')])));
        // 409: the same thing is being done already. 429: too much at once.
        $temporary = $status >= 500 || in_array($status, [408, 409, 429], true) || !is_array($data);

        throw new PaymentProblem((string)preg_replace('/\b([a-z]{2,5}_(?:test|live)_)[\w*]+/', '$1…', $message), $temporary, self::forCustomer($text('code')));
    }

    /**
     * Whether what was asked for isn't there, in this account or in this mode.
     */
    public static function isMissing(PaymentProblem $problem): bool
    {
        return str_contains($problem->getMessage(), 'resource_missing');
    }

    private static function forCustomer(string $code): string
    {
        return match ($code) {
            'amount_too_small' => Craft::t('quick-shop-stripe', 'This amount is too small to pay by card. Please choose another way to pay.'),
            'amount_too_large' => Craft::t('quick-shop-stripe', 'This amount is too large to pay by card. Please choose another way to pay.'),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function encoded(array $params): string
    {
        array_walk_recursive($params, static function(mixed &$value): void {
            $value = is_bool($value) ? ($value ? 'true' : 'false') : $value;
        });

        return http_build_query($params);
    }
}
