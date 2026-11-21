<?php

declare(strict_types=1);

namespace QasimhaDemo;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Psr7\HttpFactory;
use Qasimha\Client;
use Qasimha\Config;

final class Settings
{
    public const USER_AGENT_SUFFIX = 'web-demo-store/0.1.0';
    public const MOCK_API_KEY = 'sk_test_mockdemo';
    public const MOCK_PUBLISHABLE_KEY = 'pk_test_mockdemo';

    /**
     * @param array{success: string, failure: string, cancel: string} $merchantUrl
     * @param array{success: string, failure: string, cancel: string} $appMerchantUrl
     */
    private function __construct(
        public readonly string $mode,
        private readonly string $apiKey,
        public readonly ?string $publicKey,
        public readonly ?string $baseUrl,
        public readonly ?string $plansBaseUrl,
        private readonly ?string $webhookSecret,
        public readonly string $storeOrigin,
        public readonly array $merchantUrl,
        public readonly array $appMerchantUrl,
        public readonly string $repoRoot,
    ) {
    }

    public static function fromEnvironment(string $repoRoot): self
    {
        $storeOrigin = rtrim(self::env('STORE_ORIGIN') ?? 'http://localhost:4200', '/');
        $returnPath = self::env('RETURN_PATH') ?? '/checkout/return';
        $cancelPath = self::env('CANCEL_PATH') ?? '/cart';
        $merchantUrl = [
            'success' => $storeOrigin . $returnPath,
            'failure' => $storeOrigin . $returnPath,
            'cancel' => $storeOrigin . $cancelPath,
        ];
        $appScheme = self::env('APP_RETURN_SCHEME') ?? 'qasimhademo';
        $appMerchantUrl = [
            'success' => $appScheme . '://qasimha/return',
            'failure' => $appScheme . '://qasimha/return',
            'cancel' => $appScheme . '://qasimha/cancel',
        ];
        $webhookSecret = self::env('QASIMHA_WEBHOOK_SECRET');
        $apiKey = self::env('QASIMHA_API_KEY');

        if ($apiKey !== null) {
            $baseUrl = self::env('QASIMHA_BASE_URL');

            return new self(
                'live',
                $apiKey,
                self::env('QASIMHA_PUBLISHABLE_KEY'),
                $baseUrl,
                $baseUrl,
                $webhookSecret,
                $storeOrigin,
                $merchantUrl,
                $appMerchantUrl,
                $repoRoot,
            );
        }

        $mockUrl = rtrim(self::env('MOCK_QASIMHA_URL') ?? 'http://localhost:4301', '/');

        return new self(
            'mock',
            self::MOCK_API_KEY,
            self::MOCK_PUBLISHABLE_KEY,
            $mockUrl,
            $mockUrl,
            $webhookSecret,
            $storeOrigin,
            $merchantUrl,
            $appMerchantUrl,
            $repoRoot,
        );
    }

    /**
     * One client per language: Accept-Language decides the language of the hosted checkout and of
     * API error messages.
     */
    public function client(string $language): Client
    {
        $http = new Guzzle(['timeout' => 30, 'connect_timeout' => 10, 'allow_redirects' => false]);
        $factory = new HttpFactory();
        $options = [
            'language' => $language,
            'userAgentSuffix' => self::USER_AGENT_SUFFIX,
            'httpClient' => $http,
            'requestFactory' => $factory,
            'streamFactory' => $factory,
        ];
        if ($this->baseUrl !== null) {
            $options['baseUrl'] = $this->baseUrl;
        }
        if ($this->webhookSecret !== null) {
            $options['webhookSecret'] = $this->webhookSecret;
        }
        if ($this->mode === 'live') {
            if ($this->publicKey !== null) {
                $options['publishableKey'] = $this->publicKey;
            }
            $options['logger'] = static function (string $level, string $message, array $fields): void {
                Log::write($level, '[sdk] ' . $message, $fields);
            };
        }

        return new Client(Config::fromApiKey($this->apiKey, $options));
    }

    public function catalogueFile(): string
    {
        return $this->repoRoot . '/sdks/demo-catalogue.json';
    }

    public function widgetBundle(): string
    {
        return $this->repoRoot . '/widget/dist/qasimha-widget.js';
    }

    public function fontsDir(): string
    {
        return $this->repoRoot . '/widget/dist/fonts';
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }
}
