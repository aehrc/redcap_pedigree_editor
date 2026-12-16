<?php

namespace AEHRC\PedigreeEditorExternalModule {

    /**
     * Stands in for curl in FhirHttpClient's tests: records each request's options and returns a
     * canned response, status and redirect_url.
     *
     * PHP looks for an unqualified function in the current namespace before the global one, so
     * the functions below shadow the real curl_*() and REDCap's sameHostUrl() for code in this
     * namespace only. Load this file before FhirHttpClient makes its first request: PHP remembers
     * which function a call resolved to.
     */
    class FakeCurl
    {
        /** @var list<array<int, mixed>> each request's curl options */
        public static array $requests = [];

        /** @var string|false */
        public static $response = '{"resourceType":"CapabilityStatement"}';

        public static int $httpCode = 200;

        public static string $redirectUrl = '';

        /** curl_getinfo()'s redirect_count: how many redirects curl followed. */
        public static int $redirectCount = 0;

        /** curl_errno(): e.g. CURLE_OPERATION_TIMEDOUT with an http_code of 0. */
        public static int $errno = 0;

        public static bool $sameHost = false;

        /** curl_getinfo(CURLINFO_HTTP_CONNECTCODE): a proxy's answer to an https CONNECT. */
        public static int $connectCode = 0;

        /**
         * Answers for the next requests, in order, each [body, http_code], [body, http_code, errno] or [body, http_code, errno, redirect_count]:
         * a request takes the first, and the static $response/$httpCode (and $errno, when given)
         * report it. Empty = always $response/$httpCode.
         *
         * @var list<array{0: string|false, 1: int, 2?: int}>
         */
        public static array $queue = [];

        /** curl_getinfo()'s total_time: seconds the request took, for the CA bundle retry's time left. */
        public static float $totalTime = 0.0;

        public static function reset(): void
        {
            self::$requests = [];
            self::$response = '{"resourceType":"CapabilityStatement"}';
            self::$httpCode = 200;
            self::$redirectUrl = '';
            self::$redirectCount = 0;
            self::$errno = 0;
            self::$sameHost = false;
            self::$connectCode = 0;
            self::$queue = [];
            self::$totalTime = 0.0;
        }

        /** @return array<int, mixed> the latest request's options */
        public static function last(): array
        {
            return self::$requests[count(self::$requests) - 1] ?? [];
        }
    }

    class FakeCurlHandle
    {
        /** @var array<int, mixed> */
        public array $options = [];
    }

    if (!defined(__NAMESPACE__ . '\PROXY_HOSTNAME')) {
        define(__NAMESPACE__ . '\PROXY_HOSTNAME', 'http://proxy.example.test:3128');
        define(__NAMESPACE__ . '\PROXY_USERNAME_PASSWORD', 'proxyuser:proxypass');
    }

    function curl_init(): FakeCurlHandle
    {
        return new FakeCurlHandle();
    }

    /** @param mixed $value */
    function curl_setopt(FakeCurlHandle $handle, int $option, $value): bool
    {
        $handle->options[$option] = $value;
        return true;
    }

    /** @return string|false */
    function curl_exec(FakeCurlHandle $handle)
    {
        FakeCurl::$requests[] = $handle->options;
        if (FakeCurl::$queue !== []) {
            $answer = array_shift(FakeCurl::$queue);
            [FakeCurl::$response, FakeCurl::$httpCode] = $answer;
            if (isset($answer[2])) {
                FakeCurl::$errno = $answer[2];
            }
            FakeCurl::$redirectCount = $answer[3] ?? 0;
        }
        return FakeCurl::$response;
    }

    /**
     * @return array<string, mixed>
     * @psalm-suppress UnusedParam
     */
    /**
     * @psalm-suppress UnusedParam
     * @return array<string, mixed>|int
     */
    function curl_getinfo(FakeCurlHandle $handle, ?int $option = null)
    {
        if ($option === CURLINFO_HTTP_CONNECTCODE) {
            return FakeCurl::$connectCode;
        }
        return ['http_code' => FakeCurl::$httpCode, 'redirect_url' => FakeCurl::$redirectUrl, 'redirect_count' => FakeCurl::$redirectCount,
            'total_time' => FakeCurl::$totalTime];
    }

    /** @psalm-suppress UnusedParam */
    function curl_errno(FakeCurlHandle $handle): int
    {
        return FakeCurl::$errno;
    }

    /** @psalm-suppress UnusedParam */
    function sameHostUrl(string $url): bool
    {
        return FakeCurl::$sameHost;
    }
}
