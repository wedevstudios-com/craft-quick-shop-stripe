<?php

namespace wedevstudios\quickshopstripe\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;

/**
 * The add-on's settings. Keys aren't in them, only the names of the environment variables that have them.
 */
class Settings extends Model
{
    public bool $enabled = false;
    public string $publishableKey = '$STRIPE_PUBLISHABLE_KEY';
    public string $secretKey = '$STRIPE_SECRET_KEY';

    /** Only for those who want signatures checked as well; see {@see \wedevstudios\quickshopstripe\payments\Stripe::hear()}. */
    public string $webhookSecret = '';

    /** Whether money is only held when somebody orders, and taken when the shop says so. */
    public bool $hold = false;

    /** Whether customers who signed in can save cards with Stripe for the next time. */
    public bool $saveCards = true;

    /** What it's called at the checkout; '' for “Card and more”. */
    public string $label = '';
    public string $text = '';

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [['enabled', 'hold', 'saveCards'], 'boolean'],
            [['publishableKey', 'secretKey'], 'required'],
            // Nobody who may change settings gets to read the site's other secrets, or puts a key into project config.
            [['publishableKey', 'secretKey', 'webhookSecret'], 'match', 'pattern' => '/^\$STRIPE_\w{1,100}$/D', 'message' => Craft::t('quick-shop-stripe', 'Enter the name of an environment variable that begins with {prefix}, not the key itself.', ['prefix' => '$STRIPE_'])],
            [['label', 'text'], 'string', 'max' => 255],
        ];
    }

    public function publishableKey(): string
    {
        // It's on the page for everybody to see, so it can't be the other one by mistake.
        $key = self::value($this->publishableKey);

        return preg_match('/^pk_(test|live)_\w+$/D', $key) === 1 ? $key : '';
    }

    public function secretKey(): string
    {
        $key = self::value($this->secretKey);

        return preg_match('/^[sr]k_(test|live)_\w+$/D', $key) === 1 ? $key : '';
    }

    public function webhookSecret(): string
    {
        return self::value($this->webhookSecret);
    }

    /**
     * Whether the keys are for play money. Which it is, is in the keys themselves.
     */
    public function isTest(): bool
    {
        return !str_contains(substr($this->secretKey(), 0, 8), '_live_');
    }

    /**
     * Which account and mode the keys are for, without giving them away.
     */
    public function account(): string
    {
        return ($this->isTest() ? 'test-' : 'live-') . substr(hash('sha256', $this->publishableKey()), 0, 16);
    }

    /**
     * What's wrong with the keys; '' when nothing is.
     */
    public function problem(): string
    {
        return match (true) {
            $this->publishableKey() === '' => Craft::t('quick-shop-stripe', '{variable} has no publishable key from Stripe in it on this site.', ['variable' => $this->publishableKey]),
            $this->secretKey() === '' => Craft::t('quick-shop-stripe', '{variable} has no secret or restricted key from Stripe in it on this site.', ['variable' => $this->secretKey]),
            str_starts_with($this->publishableKey(), 'pk_test_') !== $this->isTest() => Craft::t('quick-shop-stripe', 'One key is for test mode and the other for real money.'),
            $this->webhookSecret !== '' && $this->webhookSecret() === '' => Craft::t('quick-shop-stripe', '{variable} isn’t set on this site.', ['variable' => $this->webhookSecret]),
            default => '',
        };
    }

    private static function value(string $name): string
    {
        return preg_match('/^\$STRIPE_\w+$/D', $name) === 1 ? trim((string)App::env(substr($name, 1))) : '';
    }
}
