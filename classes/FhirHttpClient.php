<?php

namespace AEHRC\PedigreeEditorExternalModule;

/**
 * Sends the module's requests to the Ontology Server and the OAuth2 token endpoint.
 *
 * Its curl path copies REDCap core's http_get()/http_post() (Config/init_functions.php) option
 * for option, with these differences:
 * - CURLOPT_TIMEOUT bounds the whole request, not just the connection, and a request that runs
 *   out of time isn't sent again on the fallback.
 * - Redirects, which core always follows, are followed only when the admin ticks "Follow HTTP
 *   redirects from the Ontology Server and token endpoint". Otherwise a redirect is a failed
 *   request, so the module only ever talks to the URLs it was configured with.
 * - No CURLOPT_AUTOREFERER: a followed redirect isn't told the URL (and search) it came from.
 * - When curl is missing or can't connect (http_code 0, not a timeout), the fallback is this
 *   class's own file_get_contents, which never follows a redirect (core's follows, and the stream
 *   wrapper would send the Authorization header to wherever one points).
 * - A POST's headers are built once (core's second CURLOPT_HTTPHEADER call drops its Content-Type).
 * If core's own curl handling changes, this copy doesn't follow it.
 *
 * curl_*(), sameHostUrl() and the PROXY_* constants are used unqualified so unit tests can stand in
 * for them in this namespace.
 */
class FhirHttpClient
{
    public const FOLLOW_SETTING_NAME = 'Follow HTTP redirects from the Ontology Server and token endpoint';

    /** @var mixed */
    private $timeout;

    private bool $followRedirects;

    /** Where the latest request was redirected, if it wasn't followed ('' if it named nowhere). */
    private ?string $lastRefusedRedirect = null;

    private bool $lastRefusalByFallback = false;

    /** Whether the latest request followed redirects but curl stopped on one it couldn't follow. */
    private bool $lastRedirectIncomplete = false;

    /**
     * @param mixed $timeout seconds; bounds both the connection and the whole request
     */
    public function __construct($timeout, bool $followRedirects)
    {
        $this->timeout = $timeout;
        $this->followRedirects = $followRedirects;
    }

    /**
     * @param list<string> $headers
     * @return string|false the response body, or false if the request failed
     */
    public function get(string $fullUrl, array $headers = [])
    {
        $this->resetRedirectState();
        $result = $this->curlRequest($fullUrl, $headers, null, null);
        if ($result !== null) {
            return $result;
        }
        $headerText = '';
        foreach ($headers as $header) {
            $headerText .= $header . "\r\n";
        }
        $httpOptions = ['method' => 'GET', 'header' => $headerText];
        [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $httpOptions);
        if ($content !== false && self::isRedirectResponse($responseHeaders)) {
            $this->refuseFallbackRedirect($fullUrl, $responseHeaders);
            return false;
        }
        return $content;
    }

    /**
     * @param array<string, mixed>|string $postData
     * @param list<string> $headers
     * @return string|false the response body, or false if the request failed
     */
    public function post(string $fullUrl, $postData, string $contentType, array $headers = [])
    {
        $this->resetRedirectState();
        if (!is_array($postData)) {
            $paramString = $postData;
        } elseif ($contentType === 'application/json') {
            $paramString = (string) json_encode($postData);
        } else {
            $paramString = http_build_query($postData, '', '&');
        }
        $result = $this->curlRequest($fullUrl, $headers, $paramString, $contentType);
        if ($result !== null) {
            return $result;
        }
        $headerText = '';
        foreach ($headers as $header) {
            $headerText .= $header . "\r\n";
        }
        $httpOptions = [
            'method' => 'POST',
            'header' => "Content-type: $contentType\r\n" . $headerText . 'Content-Length: ' . strlen($paramString) . "\r\n",
            'content' => $paramString,
        ];
        [$content, $responseHeaders] = $this->fallbackRequest($fullUrl, $httpOptions);
        if ($content !== false && self::isRedirectResponse($responseHeaders)) {
            $this->refuseFallbackRedirect($fullUrl, $responseHeaders);
            return false;
        }
        if ($content !== false) {
            return $content;
        }
        // (no content: as core, check whether it's hiding in the headers)
        if (empty($responseHeaders)) {
            return false;
        }
        $content = implode('', $responseHeaders);
        return (substr($content, 0, 5) === 'HTTP/') ? false : $content;
    }

    /** Where the latest request was redirected, if the redirect wasn't followed ('' if it named nowhere), else null. */
    public function lastRefusedRedirect(): ?string
    {
        return $this->lastRefusedRedirect;
    }

    /** Whether the latest request failed because of a redirect: refused, or a chain that didn't finish. */
    public function failedOnRedirect(): bool
    {
        return $this->lastRefusedRedirect !== null || $this->lastRedirectIncomplete;
    }

    /**
     * For a settings-check error: if the latest request failed because of a redirect, where it
     * pointed and how to fix it (starting " - "), else ''. $probeSuffix is the path the check added
     * to the configured URL (e.g. '/metadata'): it is taken off the target, so the URL shown is the
     * one to enter. The target comes from the remote server, so it is escaped.
     */
    public function refusedRedirectAdvice(string $probeSuffix = ''): string
    {
        if ($this->lastRedirectIncomplete) {
            return " - the server's redirects could not be followed to the end (more than 10, to a URL that is not http"
                . ' or https, or to a server that did not answer). Enter the URL they end at';
        }
        if ($this->lastRefusedRedirect === null) {
            return '';
        }
        $target = self::withoutQuery($this->lastRefusedRedirect);
        $suffixAt = strlen($target) - strlen($probeSuffix);
        if ($probeSuffix !== '' && $suffixAt > 0 && substr($target, $suffixAt) === $probeSuffix) {
            $target = substr($target, 0, $suffixAt);
        }
        $advice = ' - the server redirected the request' . ($target !== '' ? " to '" . self::forDialog($target) . "'" : '');
        if ($this->lastRefusalByFallback) {
            return $advice . ", and redirects are never followed when PHP's curl extension is unavailable or can't"
                . ' complete the request. Enter the URL it redirects to';
        }
        return $advice . ', and redirects are not followed. Enter the URL it redirects to (the better fix), or tick "'
            . self::FOLLOW_SETTING_NAME . '"';
    }

    /**
     * The curl path: see the class docblock.
     *
     * @param list<string> $headers
     * @param string|null $paramString the body, for a POST; null for a GET
     * @return string|false|null the body; false on a definite failure (404, 407, 5xx, or a redirect
     *   not followed); null if curl is unavailable or couldn't complete the request (http_code 0),
     *   so the caller falls back, as core does
     */
    private function curlRequest(string $fullUrl, array $headers, ?string $paramString, ?string $contentType)
    {
        if (!$this->curlAvailable()) {
            return null;
        }
        $isPost = $paramString !== null;
        $curl = curl_init();
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, $this->followRedirects);
        if ($this->followRedirects) {
            curl_setopt($curl, CURLOPT_MAXREDIRS, 10);
            // (http and https only - not ftp and the like, which libcurl would otherwise follow too)
            if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
                curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS_STR, 'http,https');
            } else {
                curl_setopt($curl, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            if ($isPost) {
                // (a POST stays a POST, body and all: on a 301/302/303 libcurl would otherwise drop the
                // body but keep CURLOPT_CUSTOMREQUEST's POST, so a token request would arrive empty)
                curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_ALL);
            }
        }
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        if ($isPost) {
            curl_setopt($curl, CURLOPT_CUSTOMREQUEST, 'POST');
            curl_setopt($curl, CURLOPT_POSTFIELDS, $paramString);
        } else {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        }
        if (!sameHostUrl($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, PROXY_HOSTNAME);
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($this->timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
        }
        $finalHeaders = ($isPost && $contentType && $contentType !== 'application/x-www-form-urlencoded')
            ? ["Content-Type: $contentType", 'Content-Length: ' . strlen($paramString)]
            : [];
        $finalHeaders = array_merge($finalHeaders, $headers);
        if (!empty($finalHeaders)) {
            curl_setopt($curl, CURLOPT_HTTPHEADER, $finalHeaders);
        }
        $response = curl_exec($curl);
        $info = curl_getinfo($curl);
        $error = curl_errno($curl);

        $status = is_array($info) && isset($info['http_code']) ? (int) $info['http_code'] : 0;
        if (self::isRedirectStatus($status)) {
            if (!$this->followRedirects) {
                $this->refuseRedirect($fullUrl, $info['redirect_url'] ?? null,
                    'configure the URL it points to, or tick "' . self::FOLLOW_SETTING_NAME . '"', false);
                return false;
            }
            // (still a redirect after following: more than 10, to a scheme other than http/https, or
            // somewhere curl couldn't reach)
            $this->lastRedirectIncomplete = true;
            error_log('PedigreeEditorExternalModule: could not follow the redirects from ' . self::urlForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        if ($status === 404 || $status === 407 || $status >= 500) {
            return false;
        }
        if ($status !== 0) {
            return is_string($response) ? $response : false;
        }
        if ($error === CURLE_OPERATION_TIMEDOUT) {
            // (the timeout is the whole request's: not spent again on the fallback)
            error_log('PedigreeEditorExternalModule: no answer from ' . self::urlForLogging($fullUrl) . ' within ' . $this->timeout . ' seconds');
            return false;
        }
        if ($this->followRedirects && (int) ($info['redirect_count'] ?? 0) > 0) {
            // (redirected, then the next server didn't answer: the fallback would only refuse the first redirect)
            $this->lastRedirectIncomplete = true;
            error_log('PedigreeEditorExternalModule: could not follow the redirects from ' . self::urlForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        return null;
    }

    /** Whether PHP's curl extension is there. (A seam for tests.) */
    protected function curlAvailable(): bool
    {
        return function_exists('curl_init');
    }

    /**
     * The file_get_contents fallback, which never follows a redirect (follow_location 0), whatever
     * the setting says: the stream wrapper would send the Authorization header with it.
     *
     * @param array<string, mixed> $httpOptions the stream context's http options so far
     * @return array{0: string|false, 1: list<string>} the body (false on failure) and the response's header lines
     */
    private function fallbackRequest(string $fullUrl, array $httpOptions): array
    {
        if (!ini_get('allow_url_fopen')) {
            return [false, []];
        }
        $httpOptions['timeout'] = $this->timeout;
        $httpOptions['follow_location'] = 0;
        if (!sameHostUrl($fullUrl) && PROXY_HOSTNAME != '') {
            $httpOptions['proxy'] = str_replace(['http://', 'https://'], ['tcp://', 'tcp://'], PROXY_HOSTNAME);
            $httpOptions['request_fulluri'] = true;
            if (PROXY_USERNAME_PASSWORD != '') {
                $httpOptions['header'] = ($httpOptions['header'] ?? '')
                    . 'Proxy-Authorization: Basic ' . base64_encode(PROXY_USERNAME_PASSWORD) . "\r\n";
            }
        }
        return $this->streamRequest($fullUrl, $httpOptions);
    }

    /**
     * file_get_contents() with these stream context http options. (A seam for tests.)
     *
     * @param array<string, mixed> $httpOptions
     * @return array{0: string|false, 1: list<string>} the body (false on failure) and the response's header lines
     */
    protected function streamRequest(string $fullUrl, array $httpOptions): array
    {
        $content = @file_get_contents($fullUrl, false, stream_context_create(['http' => $httpOptions]));
        return [$content, $http_response_header ?? []];
    }

    private function resetRedirectState(): void
    {
        $this->lastRefusedRedirect = null;
        $this->lastRefusalByFallback = false;
        $this->lastRedirectIncomplete = false;
    }

    /** @param list<string> $responseHeaders */
    private function refuseFallbackRedirect(string $fullUrl, array $responseHeaders): void
    {
        $this->refuseRedirect($fullUrl, self::redirectLocation($responseHeaders),
            'configure the URL it points to (the file_get_contents fallback, used when curl is unavailable or'
            . ' cannot complete the request, never follows redirects)', true);
    }

    /**
     * Record and log a redirect that wasn't followed.
     *
     * @param mixed $target where the response pointed (curl's redirect_url, or the Location header)
     */
    private function refuseRedirect(string $fromUrl, $target, string $why, bool $byFallback): void
    {
        $this->lastRefusalByFallback = $byFallback;
        $resolved = (is_string($target) && $target !== '') ? self::resolveLocation($target, $fromUrl) : null;
        $this->lastRefusedRedirect = ($resolved !== null && $resolved !== '') ? self::urlForLogging($resolved) : '';
        error_log('PedigreeEditorExternalModule: not following a redirect from ' . self::urlForLogging($fromUrl)
            . ' to ' . ($this->lastRefusedRedirect !== '' ? json_encode($this->lastRefusedRedirect, JSON_UNESCAPED_SLASHES) : '(no Location)')
            . ' - ' . $why);
    }

    /**
     * Whether a checkbox setting is ticked. The EM config dialog saves a checkbox as a JSON
     * boolean; never saved is null. Strict, so a stray string such as "false" isn't ticked.
     *
     * @param mixed $value
     */
    public static function isTicked($value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * Whether an HTTP status is a redirect: any 3xx but 304 Not Modified, which sends you nowhere.
     * (libcurl follows a Location on any of them, 300 Multiple Choices included.)
     *
     * @param mixed $status
     */
    public static function isRedirectStatus($status): bool
    {
        $status = (int) $status;
        return $status >= 300 && $status <= 399 && $status !== 304;
    }

    /**
     * Whether a stream-wrapper response (its $http_response_header lines) is a redirect.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function isRedirectResponse(array $responseHeaders): bool
    {
        if (!isset($responseHeaders[0]) || preg_match('#^HTTP/\S+\s+(\d{3})\b#', (string) $responseHeaders[0], $m) !== 1) {
            return false;
        }
        return self::isRedirectStatus($m[1]);
    }

    /**
     * Where a stream-wrapper response's redirect points: its Location header (the last, if there
     * are several), or null if it has none.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function redirectLocation(array $responseHeaders): ?string
    {
        $location = null;
        foreach ($responseHeaders as $line) {
            if (preg_match('/^Location:\s*(.*?)\s*$/i', (string) $line, $m) === 1 && $m[1] !== '') {
                $location = $m[1];
            }
        }
        return $location;
    }

    /**
     * A redirect's Location made absolute against the URL that was requested: an absolute URL is
     * returned as is, '//host/path' takes the request's scheme, '/path' its origin, a '?query' its
     * path, an empty Location or a '#fragment' its path and query (RFC 3986 5.2.2), and any other
     * relative reference its directory (dot segments are left as they are). Null if the request
     * URL can't be parsed.
     */
    public static function resolveLocation(string $location, string $requestUrl): ?string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1) {
            return $location;
        }
        $base = parse_url($requestUrl);
        if (!is_array($base) || !isset($base['scheme'], $base['host'])) {
            return null;
        }
        if (strpos($location, '//') === 0) {
            return $base['scheme'] . ':' . $location;
        }
        $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        if (strpos($location, '/') === 0) {
            return $origin . $location;
        }
        $path = $base['path'] ?? '/';
        if ($location === '' || $location[0] === '#') {
            return $origin . $path . (isset($base['query']) ? '?' . $base['query'] : '') . $location;
        }
        if ($location[0] === '?') {
            return $origin . $path . $location;
        }
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /** A URL without its query string and fragment. */
    public static function withoutQuery(string $url): string
    {
        return preg_replace('/[?#].*$/s', '', $url) ?? $url;
    }

    /**
     * $url with any embedded userinfo (user:pass@) stripped, for log messages. Falls back to the
     * original value if it can't be parsed as a URL.
     *
     * @param mixed $url
     */
    public static function urlForLogging($url): string
    {
        if (!is_string($url) || '' === $url) {
            return (string) $url;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || (!isset($parts['user']) && !isset($parts['pass']))) {
            return $url;
        }
        $result = '';
        if (isset($parts['scheme'])) {
            $result .= $parts['scheme'] . '://';
        }
        if (isset($parts['host'])) {
            $result .= $parts['host'];
        }
        if (isset($parts['port'])) {
            $result .= ':' . $parts['port'];
        }
        if (isset($parts['path'])) {
            $result .= $parts['path'];
        }
        if (isset($parts['query'])) {
            $result .= '?' . $parts['query'];
        }
        return $result;
    }

    /**
     * Text from a setting or a remote server, for a settings-check error. REDCap shows the error in
     * a plain-text alert, but sends it as text/html, so < and > are escaped (no markup can form
     * without them) and nothing else: a URL's & and ' still read as they are.
     *
     * @param mixed $text
     */
    public static function forDialog($text): string
    {
        return str_replace(['<', '>'], ['&lt;', '&gt;'], (string) $text);
    }
}
