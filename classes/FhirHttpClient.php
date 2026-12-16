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
 * - TLS certificates (peer and host name) are checked, on both paths, unless the admin ticks "Skip
 *   TLS certificate checks for the Ontology Server and token endpoint" (core never checks). A
 *   certificate that can't be verified isn't tried again on the fallback.
 * - Any status of 400 or above is a failure (core's: only 404, 407 and 5xx).
 * - A POST is CURLOPT_POST, so a 303 makes it a GET, as HTTP says.
 * - When curl is missing or can't connect (http_code 0, not a timeout), the fallback is this
 *   class's own file_get_contents, which never follows a redirect (core's follows, and the stream
 *   wrapper would send the Authorization header to wherever one points).
 * - A POST's headers are built once (core's second CURLOPT_HTTPHEADER call drops its Content-Type).
 * - A certificate the web server's CA store can't verify (or a store that can't be loaded) is
 *   checked once more against REDCap's own CA bundle, when the Control Center "CA certificates"
 *   setting says to use it - as core's own FHIR client does, but after the server's store, not
 *   instead of it. See withRedcapCaBundleRetry().
 * - The proxy is used when core's shouldUseProxy() says so (REDCap 17.6+), else as core's
 *   http_get() always did.
 * If core's own curl handling changes, this copy doesn't follow it.
 *
 * curl_*(), sameHostUrl() and the PROXY_* constants are used unqualified so unit tests can stand in
 * for them in this namespace.
 */
class FhirHttpClient
{
    public const FOLLOW_SETTING_NAME = 'Follow HTTP redirects from the Ontology Server and token endpoint';

    public const SKIP_TLS_SETTING_NAME = 'Skip TLS certificate checks for the Ontology Server and token endpoint';

    /** @var mixed */
    private $timeout;

    private bool $followRedirects;

    /** Where the latest request was redirected, if it wasn't followed ('' if it named nowhere). */
    private ?string $lastRefusedRedirect = null;

    private bool $lastRefusalByFallback = false;

    /** Whether the latest request followed redirects but curl stopped on one it couldn't follow. */
    private bool $lastRedirectIncomplete = false;

    private bool $skipTls;

    /** Whether the latest request failed because the server's TLS certificate couldn't be verified. */
    private bool $lastTlsFailure = false;

    /** Whether the latest request wasn't sent: its URL was empty or not an absolute http(s) URL. */
    private bool $lastInvalidUrl = false;

    /** Whether the latest request failed because PHP's CA bundle on this server couldn't be loaded. */
    private bool $lastCaBundleFailure = false;

    /** Whether the latest certificate failure was on a server a redirect led to, not the configured one. */
    private bool $lastTlsAfterRedirect = false;

    /** Whether the latest request was sent again with REDCap's CA bundle after the server's own store failed it. */
    private bool $lastRedcapBundleTried = false;

    /** Below this many seconds left, a retry with REDCap's CA bundle isn't worth sending. */
    public const MIN_BUNDLE_RETRY_SECONDS = 0.1;

    /** Session key: hosts whose certificate REDCap's CA bundle verified, already logged this session. */
    private const REDCAP_BUNDLE_SESSION_KEY = 'PEDIGREE_REDCAP_CA_BUNDLE_USED';

    /** Whether the latest request ran out of time. */
    private bool $lastTimedOut = false;

    /** The start of the latest refused response's body (an OAuth2 error, an OperationOutcome), else null. */
    private ?string $lastErrorBody = null;

    /** The latest request's status, if the server refused it (400 or above), else null. */
    private ?int $lastHttpStatus = null;

    /**
     * @param mixed $timeout seconds; bounds both the connection and the whole request
     * @param bool $skipTls the admin ticked "Skip TLS certificate checks..." (false: check)
     */
    public function __construct($timeout, bool $followRedirects, bool $skipTls = false)
    {
        $this->timeout = $timeout;
        $this->followRedirects = $followRedirects;
        $this->skipTls = $skipTls;
    }

    /**
     * Whether $url is an absolute http(s) URL with a host - anything else (an empty setting, a
     * path, another scheme) is refused before curl or the fallback see it: the fallback's
     * file_get_contents() would throw on an empty one, or open a local file. A URL with no scheme
     * at all (a host and path, e.g. "tx.ontoserver.csiro.au/fhir") gets http://, which is what
     * curl has always assumed for one - so a setting saved that way keeps working.
     */
    private function acceptsUrl(string &$url): bool
    {
        // (no scheme: any "x:" at the start is a port, not a scheme like mailto: - and what isn't
        // a host name, like '' or '/token', still has no host after the http://, so is refused)
        if (preg_match('~^[a-z][a-z0-9+.-]*:(?!\d+([/?#]|$))~i', $url) !== 1) {
            $url = 'http://' . $url;
        }
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        if (($scheme === 'http' || $scheme === 'https') && is_array($parts) && ($parts['host'] ?? '') !== '') {
            return true;
        }
        $this->lastInvalidUrl = true;
        error_log('PedigreeEditorExternalModule: no request sent - ' . ($url === '' ? 'the URL is empty' : json_encode(self::requestForLogging($url), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES)
            . ' is not an http(s) URL'));
        return false;
    }

    /**
     * get() with a client-credentials token, and one retry with a new token when the server
     * answers 401 to one the caller says is worth replacing - a cached token the server has
     * accepted before (revoked since, or signed with a key the server has rotated out). Nothing
     * else is retried: a token fetched for this lookup, one never accepted, or a 403.
     *
     * @param list<string> $headers the request's headers, without the token
     * @param string|null $token the token, or null if the server takes none
     * @param callable(): (string|false) $freshToken drops the cached token and fetches a new one
     * @return string|false|null the body, false if the request failed, or null if the new token
     *     couldn't be fetched (no second request was sent; this client's failure is the token's)
     */
    public function getWithTokenRetry(string $fullUrl, array $headers, ?string $token, bool $retryOnRefusal, callable $freshToken)
    {
        $result = $this->get($fullUrl, $token !== null ? array_merge($headers, ['Authorization: Bearer ' . $token]) : $headers);
        if ($result === false && $token !== null && $retryOnRefusal && $this->lastHttpStatus === 401) {
            error_log('PedigreeEditorExternalModule: the Ontology Server refused the cached access token - fetching a new one');
            $token = $freshToken();
            if ($token === false) {
                return null;
            }
            $result = $this->get($fullUrl, array_merge($headers, ['Authorization: Bearer ' . $token]));
        }
        return $result;
    }

    /**
     * @param list<string> $headers
     * @return string|false the response body, or false if the request failed
     */
    public function get(string $fullUrl, array $headers = [])
    {
        $this->resetRequestState();
        if (!$this->acceptsUrl($fullUrl)) {
            return false;
        }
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
        $this->resetRequestState();
        if (!$this->acceptsUrl($fullUrl)) {
            return false;
        }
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

    /** Whether the latest request failed because the server's TLS certificate couldn't be verified. */
    public function failedOnCertificate(): bool
    {
        return $this->lastTlsFailure;
    }

    /** Whether the latest request ran out of time: worth a retry, not an administrator. */
    public function timedOut(): bool
    {
        return $this->lastTimedOut;
    }

    /** The latest request's status, if the server refused it (400 or above), else null. */
    public function refusedWithStatus(): ?int
    {
        return $this->lastHttpStatus;
    }

    /**
     * For the browser: why the latest request failed (starting " - "), if it was a certificate, a
     * status of 400 or above or a redirect, else ''. See failureNeedsAdmin() for who can fix it.
     */
    public function failureReason(string $server): string
    {
        if ($this->lastInvalidUrl) {
            return " - the $server's URL is missing or is not an http(s) URL.";
        }
        if ($this->lastCaBundleFailure) {
            return " - PHP's CA bundle on the REDCap server could not be loaded, so the $server's certificate could not be checked.";
        }
        if ($this->lastTlsFailure) {
            return " - the TLS certificate of the $server could not be verified.";
        }
        if ($this->lastHttpStatus !== null) {
            return $this->failureNeedsAdmin()
                ? " - the $server refused the request (HTTP {$this->lastHttpStatus})."
                : " - the $server could not answer the request (HTTP {$this->lastHttpStatus}).";
        }
        if ($this->failedOnRedirect()) {
            return " - the $server redirected the request, and the module did not follow the redirect to the end.";
        }
        if ($this->lastTimedOut) {
            return " - the $server did not answer within {$this->timeout} seconds.";
        }
        return '';
    }

    /**
     * Whether the latest request failed in a way only an administrator can fix: a certificate, a
     * redirect, or a 401, 403 or 407 (credentials, proxy). Any other 4xx is the server's answer
     * about that request (Ontoserver: 404 for an unknown code, 422 for a search too broad).
     */
    public function failureNeedsAdmin(): bool
    {
        return $this->lastInvalidUrl || $this->lastTlsFailure || $this->lastCaBundleFailure || $this->failedOnRedirect()
            || in_array($this->lastHttpStatus, [401, 403, 407], true);
    }

    /**
     * The OAuth2 error in the latest refused response's body (RFC 6749 5.2), as ": error - description",
     * or '' if there isn't one. From the remote server: the caller escapes it.
     */
    public function oauthError(): string
    {
        $body = $this->lastErrorBody !== null ? json_decode($this->lastErrorBody, true) : null;
        if (!is_array($body) || !isset($body['error']) || !is_string($body['error'])) {
            return '';
        }
        $description = isset($body['error_description']) && is_string($body['error_description']) ? ' - ' . $body['error_description'] : '';
        return ': ' . substr($body['error'] . $description, 0, 300);
    }

    /**
     * For a settings-check error: why the latest request failed and how to fix it (starting " - "),
     * if it was a redirect, a certificate or a refusal, else ''. $probeSuffix is the path the check
     * added to the configured URL (e.g. '/metadata'): it is taken off a redirect target, so the URL
     * shown is the one to enter. The target comes from the remote server, so it is escaped.
     */
    public function requestFailureAdvice(string $probeSuffix = ''): string
    {
        if ($this->lastInvalidUrl) {
            return ' - the URL is missing or is not an http(s) URL';
        }
        if ($this->lastCaBundleFailure) {
            return " - PHP's CA bundle on the REDCap server could not be loaded, so no certificate can be checked. Point"
                . ' curl.cainfo and openssl.cafile in php.ini at a CA bundle that exists' . $this->redcapBundleAdvice();
        }
        if ($this->lastTlsAfterRedirect) {
            return " - the server redirected the request, and the TLS certificate of the server it led to could not be"
                . ' verified. Check where the redirects lead: if that server is the right one, enter its URL here and fix its'
                . " certificate (a public certificate authority, or its certificate authority in PHP's CA bundle)";
        }
        if ($this->lastTlsFailure) {
            return " - the server's TLS certificate could not be verified (it may be self-signed, from an internal"
                . ' certificate authority, expired, or for another host name). Give the server a certificate from a public'
                . " certificate authority, add its certificate authority to PHP's CA bundle (curl.cainfo / openssl.cafile),"
                . ' or tick "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice();
        }
        if ($this->lastHttpStatus === 407) {
            return " - the proxy refused the request (HTTP 407): check the proxy settings in REDCap's Control Center";
        }
        if ($this->lastHttpStatus !== null) {
            return ' - the server answered HTTP ' . $this->lastHttpStatus
                . ($this->lastHttpStatus === 401 || $this->lastHttpStatus === 403 || $this->oauthError() !== ''
                    ? ' (check the authentication settings)' : '')
                . self::forDialog($this->oauthError());
        }
        if ($this->lastTimedOut) {
            return ' - no answer within ' . $this->timeout . ' seconds (the "Ontology Server request timeout")';
        }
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
     * @return string|false|null the body; false on a definite failure (a status of 400 or above, a
     *   redirect not followed, a timeout, or a certificate that couldn't be verified); null if curl is
     *   unavailable or couldn't connect (http_code 0), so the caller falls back, as core does
     */
    private function curlRequest(string $fullUrl, array $headers, ?string $paramString, ?string $contentType)
    {
        if (!$this->curlAvailable()) {
            return null;
        }
        [$response, $info, $connectCode, $error] = $this->withRedcapCaBundleRetry($fullUrl,
            fn (?string $caFile, float $timeLeft): array => $this->curlAttempt($fullUrl, $headers, $paramString, $contentType, $caFile, $timeLeft));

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
            error_log('PedigreeEditorExternalModule: could not follow the redirects from ' . self::requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        if ($status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($response) ? substr($response, 0, 2000) : null;
            error_log('PedigreeEditorExternalModule: ' . self::requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return false;
        }
        if ($status !== 0) {
            return is_string($response) ? $response : false;
        }
        if ($connectCode === 407) {
            // (the proxy wants credentials: the fallback would go through the same proxy)
            $this->lastHttpStatus = 407;
            error_log('PedigreeEditorExternalModule: the proxy refused the request to ' . self::requestForLogging($fullUrl) . ' (HTTP 407)');
            return false;
        }
        if ($error === CURLE_OPERATION_TIMEDOUT) {
            // (the timeout is the whole request's: not spent again on the fallback)
            $this->lastTimedOut = true;
            error_log('PedigreeEditorExternalModule: no answer from ' . self::requestForLogging($fullUrl) . ' within ' . $this->timeout . ' seconds');
            return false;
        }
        if (self::isCaBundleError($error)) {
            // (this server's own setup, not the remote certificate: the fallback would use the same bundle)
            $this->lastCaBundleFailure = true;
            error_log('PedigreeEditorExternalModule: PHP\'s CA bundle could not be loaded for ' . self::requestForLogging($fullUrl)
                . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            return false;
        }
        if (self::isCertificateError($error)) {
            // (the fallback checks the certificate too, so it would only fail again)
            $this->lastTlsFailure = true;
            $this->lastTlsAfterRedirect = $this->followRedirects && (int) ($info['redirect_count'] ?? 0) > 0;
            error_log('PedigreeEditorExternalModule: the TLS certificate of ' . self::requestForLogging($fullUrl)
                . ' could not be verified - see "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            return false;
        }
        if ($this->followRedirects && (int) ($info['redirect_count'] ?? 0) > 0) {
            // (redirected, then the next server didn't answer: the fallback would only refuse the first redirect)
            $this->lastRedirectIncomplete = true;
            error_log('PedigreeEditorExternalModule: could not follow the redirects from ' . self::requestForLogging($fullUrl)
                . ' to the end (more than 10, to a URL that is not http or https, or to a server that did not answer)');
            return false;
        }
        return null;
    }

    /**
     * One curl request for curlRequest(): with $caFile (REDCap's CA bundle) on a retry, limited to
     * $timeLeft seconds.
     *
     * @param list<string> $headers
     * @return array{0: mixed, 1: mixed, 2: int, 3: int} curl_exec()'s answer, curl_getinfo(), the CONNECT code, curl_errno()
     */
    private function curlAttempt(string $fullUrl, array $headers, ?string $paramString, ?string $contentType, ?string $caFile, float $timeLeft): array
    {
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
                // (a POST stays a POST, body and all, on a 301 or 302, as browsers don't but a token request
                // needs; on a 303 libcurl makes it a GET, as HTTP says; 307 and 308 keep it anyway)
                curl_setopt($curl, CURLOPT_POSTREDIR, CURL_REDIR_POST_301 | CURL_REDIR_POST_302);
            }
        }
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, !$this->skipTls);
        curl_setopt($curl, CURLOPT_SSL_VERIFYHOST, $this->skipTls ? 0 : 2);
        curl_setopt($curl, CURLOPT_VERBOSE, 0);
        curl_setopt($curl, CURLOPT_URL, $fullUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        if ($isPost) {
            // (CURLOPT_POST, not a custom POST method, so libcurl can make a 303 a GET)
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, $paramString);
        } else {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
        }
        if ($this->usesProxy($fullUrl)) {
            curl_setopt($curl, CURLOPT_PROXY, $this->proxyHostname());
            curl_setopt($curl, CURLOPT_PROXYUSERPWD, PROXY_USERNAME_PASSWORD);
        } else {
            // (REDCap's rule says direct: an empty proxy, so libcurl doesn't take one from the
            // http_proxy/https_proxy environment variables instead)
            curl_setopt($curl, CURLOPT_PROXY, '');
        }
        curl_setopt($curl, CURLOPT_FRESH_CONNECT, 1);
        if (is_numeric($this->timeout)) {
            curl_setopt($curl, CURLOPT_CONNECTTIMEOUT, $this->timeout);
            curl_setopt($curl, CURLOPT_TIMEOUT, $this->timeout);
        }
        if ($caFile !== null) {
            // (a retry: REDCap's CA bundle, and only the time the first attempt left - the _MS options
            // replace the two above)
            curl_setopt($curl, CURLOPT_CAINFO, $caFile);
            if (is_finite($timeLeft)) {
                $ms = max(1, (int) ceil($timeLeft * 1000));
                curl_setopt($curl, CURLOPT_CONNECTTIMEOUT_MS, $ms);
                curl_setopt($curl, CURLOPT_TIMEOUT_MS, $ms);
            }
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
        // (a proxy's answer to an https CONNECT isn't the http_code, which stays 0)
        $connectCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CONNECTCODE);
        return [$response, $info, $connectCode, (int) curl_errno($curl)];
    }

    /**
     * Runs $attempt (one curl request) and, when the web server's CA store couldn't verify the
     * certificate or couldn't be loaded, once more with REDCap's CA bundle - see
     * bundleRetryTimeLeft() for when. The store is tried first so an Ontology Server whose internal
     * CA was added to it keeps working; REDCap's bundle is what core's own FHIR client trusts when
     * the Control Center "CA certificates" setting says so.
     *
     * @param callable(?string, float): array{0: mixed, 1: mixed, 2: int, 3: int} $attempt
     * @return array{0: mixed, 1: mixed, 2: int, 3: int}
     */
    private function withRedcapCaBundleRetry(string $fullUrl, callable $attempt): array
    {
        $first = $attempt(null, INF);
        [, $info, , $error] = $first;
        $errnoFirst = $error;
        if ($this->skipTls || (!self::isCertificateError($error) && !self::isCaBundleError($error))) {
            return $first;
        }
        $bundle = $this->redcapCaBundle();
        $timeLeft = self::bundleRetryTimeLeft($bundle !== null,
            is_array($info) ? (int) ($info['redirect_count'] ?? 0) : 0, $this->timeout,
            is_array($info) ? (float) ($info['total_time'] ?? 0) : 0.0);
        if ($bundle === null || $timeLeft === null) {
            return $first;
        }
        $this->lastRedcapBundleTried = true;
        $second = $attempt($bundle, $timeLeft);
        $secondInfo = is_array($second[1]) ? $second[1] : [];
        // (the retry got past the certificate check REDCap's bundle was tried for: an answer, even an
        // error status, or a redirect followed)
        $verified = $second[3] === 0 || (int) ($secondInfo['http_code'] ?? 0) !== 0
            || (int) ($secondInfo['redirect_count'] ?? 0) > 0;
        if ($verified) {
            $this->noteRedcapBundleUsed($fullUrl);
            return $second;
        }
        if (self::isCaBundleError($errnoFirst) && self::isCertificateError($second[3])) {
            // (PHP's store couldn't be loaded, and with REDCap's bundle the certificate itself was
            // found untrusted: that is the failure to fix)
            return $second;
        }
        // (failed again, no further: the first attempt's failure is the one to report - the retry's may
        // be a timeout in what little time was left - and it isn't sent on to the fallback)
        return $first;
    }

    /**
     * Whether a request whose certificate check failed may be sent once more with REDCap's CA
     * bundle, and how long that retry may take: null for no retry, INF when there's no timeout, else
     * the seconds left of $timeout after $elapsed.
     *
     * Only when REDCap's bundle is to be used ($haveBundle: core's "CA certificates" setting is on,
     * the skip setting isn't ticked, the file is there) and the failure came on the first connection
     * ($redirectCount 0). A certificate failure there is in the TLS handshake, before any of the
     * request is sent, so the retry never sends a request twice; after a followed redirect the
     * earlier server already had it.
     *
     * @param mixed $timeout seconds
     */
    public static function bundleRetryTimeLeft(bool $haveBundle, int $redirectCount, $timeout, float $elapsed): ?float
    {
        if (!$haveBundle || $redirectCount > 0) {
            return null;
        }
        if (!is_numeric($timeout) || (float) $timeout <= 0) {
            return INF;
        }
        $left = (float) $timeout - $elapsed;
        return $left >= self::MIN_BUNDLE_RETRY_SECONDS ? $left : null;
    }

    /**
     * REDCap's own CA bundle, if REDCap's Control Center "CA certificates" setting
     * (override_system_bundle_ca) says to use it and the file is there; else null. (A seam for tests.)
     */
    protected function redcapCaBundle(): ?string
    {
        if (!class_exists('\\System') || !method_exists('\\System', 'getConfigVals') || !defined('APP_PATH_DOCROOT')) {
            return null;
        }
        $config = \System::getConfigVals();
        if (!is_array($config) || (string) ($config['override_system_bundle_ca'] ?? '0') !== '1') {
            return null;
        }
        $path = APP_PATH_DOCROOT . 'Resources/misc/cacert.pem';
        return is_readable($path) ? $path : null;
    }

    /**
     * Logs, once a session for each host, that a certificate was verified only with REDCap's CA
     * bundle: the editor sends many lookups, and each would say the same.
     */
    private function noteRedcapBundleUsed(string $fullUrl): void
    {
        $host = strtolower((string) parse_url($fullUrl, PHP_URL_HOST));
        if (isset($_SESSION) && is_array($_SESSION)) {
            if (!empty($_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host])) {
                return;
            }
            $_SESSION[self::REDCAP_BUNDLE_SESSION_KEY][$host] = true;
        }
        error_log('PedigreeEditorExternalModule: the TLS certificate of ' . self::requestForLogging($fullUrl)
            . " was verified with REDCap's CA bundle (Control Center, CA certificates): the web server's own CA store"
            . ' could not verify it');
    }

    /** The settings check's note, when REDCap's CA bundle was tried as well and failed too. */
    private function redcapBundleAdvice(): string
    {
        return $this->lastRedcapBundleTried
            ? ". REDCap's CA bundle (Control Center, CA certificates) was tried as well"
            : '';
    }

    /**
     * Whether a request goes through REDCap's proxy: core's own rule (shouldUseProxy(), REDCap
     * 17.6+, which honours "Use the configured proxy for same-host requests?") where there is one,
     * else the rule core's http_get() used before it: a proxy is set and the host isn't REDCap's.
     */
    private function usesProxy(string $fullUrl): bool
    {
        $coreRule = $this->coreProxyRule();
        if ($coreRule !== null) {
            return $this->proxyHostname() !== '' && (bool) $coreRule($fullUrl);
        }
        return !sameHostUrl($fullUrl) && $this->proxyHostname() !== '';
    }

    /** Core's shouldUseProxy(), if this REDCap has it. (A seam for tests.) */
    protected function coreProxyRule(): ?callable
    {
        return function_exists('shouldUseProxy') ? 'shouldUseProxy' : null;
    }

    /** REDCap's proxy (PROXY_HOSTNAME), '' when none. (A seam for tests.) */
    protected function proxyHostname(): string
    {
        return (string) PROXY_HOSTNAME;
    }

    /** Whether PHP's curl extension is there. (A seam for tests.) */
    protected function curlAvailable(): bool
    {
        return function_exists('curl_init');
    }

    /**
     * The file_get_contents fallback, which never follows a redirect (follow_location 0), whatever
     * the setting says: the stream wrapper would send the Authorization header with it. It checks
     * the certificate unless skipped, and records a refusal (400 or above) or a certificate failure.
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
        if ($this->usesProxy($fullUrl)) {
            $httpOptions['proxy'] = str_replace(['http://', 'https://'], ['tcp://', 'tcp://'], $this->proxyHostname());
            $httpOptions['request_fulluri'] = true;
            if (PROXY_USERNAME_PASSWORD != '') {
                $httpOptions['header'] = ($httpOptions['header'] ?? '')
                    . 'Proxy-Authorization: Basic ' . base64_encode(PROXY_USERNAME_PASSWORD) . "\r\n";
            }
        }
        // (ignore_errors: a refusal's body comes back too, for its OAuth2 error)
        $httpOptions['ignore_errors'] = true;
        $sslOptions = ['verify_peer' => !$this->skipTls, 'verify_peer_name' => !$this->skipTls];
        $started = microtime(true);
        [$content, $responseHeaders, $warnings] = $this->streamRequest($fullUrl, $httpOptions, $sslOptions);
        if ($content === false && !$this->skipTls && (self::isCertificateWarning($warnings) || self::isCaFileWarning($warnings))) {
            // (as curl's: once more with REDCap's CA bundle - see withRedcapCaBundleRetry(); the
            // fallback never follows a redirect, so the failure was on the first connection)
            $bundle = $this->redcapCaBundle();
            $timeLeft = self::bundleRetryTimeLeft($bundle !== null, 0, $this->timeout, microtime(true) - $started);
            if ($bundle !== null && $timeLeft !== null) {
                $this->lastRedcapBundleTried = true;
                $sslOptions['cafile'] = $bundle;
                if (is_finite($timeLeft)) {
                    $httpOptions['timeout'] = $timeLeft;
                }
                $retry = $this->streamRequest($fullUrl, $httpOptions, $sslOptions);
                // (failed again without an answer: the first attempt's certificate failure is the one
                // to report)
                if ($retry[0] !== false || $retry[1] !== []) {
                    [$content, $responseHeaders, $warnings] = $retry;
                    $this->noteRedcapBundleUsed($fullUrl);
                }
            }
        }
        $status = self::responseStatus($responseHeaders);
        if ($status !== null && $status >= 400) {
            $this->lastHttpStatus = $status;
            $this->lastErrorBody = is_string($content) ? substr($content, 0, 2000) : null;
            error_log('PedigreeEditorExternalModule: ' . self::requestForLogging($fullUrl) . ' answered HTTP ' . $status);
            return [false, $responseHeaders];
        }
        if ($content === false) {
            if (self::isCaFileWarning($warnings)) {
                // (this server's setup, not the remote certificate - as curl's errno 77)
                $this->lastCaBundleFailure = true;
                error_log('PedigreeEditorExternalModule: PHP\'s CA bundle could not be loaded for ' . self::requestForLogging($fullUrl)
                    . ' - check curl.cainfo / openssl.cafile in php.ini' . $this->redcapBundleAdvice());
            } elseif (self::isCertificateWarning($warnings)) {
                $this->lastTlsFailure = true;
                error_log('PedigreeEditorExternalModule: the TLS certificate of ' . self::requestForLogging($fullUrl)
                    . ' could not be verified - see "' . self::SKIP_TLS_SETTING_NAME . '"' . $this->redcapBundleAdvice());
            }
        }
        return [$content, $responseHeaders];
    }

    /**
     * file_get_contents() with these stream context http and ssl options, and every warning it
     * raised: a certificate failure is an early one, before "Failed to open stream", so
     * error_get_last() can't see it. (A seam for tests.)
     *
     * @param array<string, mixed> $httpOptions
     * @param array<string, mixed> $sslOptions
     * @return array{0: string|false, 1: list<string>, 2: list<string>} the body (false on failure), the response's header lines, the warnings
     */
    protected function streamRequest(string $fullUrl, array $httpOptions, array $sslOptions): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            $content = file_get_contents($fullUrl, false, stream_context_create(['http' => $httpOptions, 'ssl' => $sslOptions]));
        } finally {
            restore_error_handler();
        }
        return [$content, $http_response_header ?? [], $warnings];
    }

    private function resetRequestState(): void
    {
        $this->lastRefusedRedirect = null;
        $this->lastInvalidUrl = false;
        $this->lastRefusalByFallback = false;
        $this->lastRedirectIncomplete = false;
        $this->lastTlsFailure = false;
        $this->lastCaBundleFailure = false;
        $this->lastTlsAfterRedirect = false;
        $this->lastRedcapBundleTried = false;
        $this->lastTimedOut = false;
        $this->lastHttpStatus = null;
        $this->lastErrorBody = null;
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
        error_log('PedigreeEditorExternalModule: not following a redirect from ' . self::requestForLogging($fromUrl)
            . ' to ' . ($this->lastRefusedRedirect !== '' ? json_encode(self::withoutQuery($this->lastRefusedRedirect), JSON_UNESCAPED_SLASHES) : '(no Location)')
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
        $status = self::responseStatus($responseHeaders);
        return $status !== null && self::isRedirectStatus($status);
    }

    /**
     * The status of a stream-wrapper response (from its first header line), or null if there is none.
     *
     * @param array<int, string> $responseHeaders
     */
    public static function responseStatus(array $responseHeaders): ?int
    {
        if (!isset($responseHeaders[0]) || preg_match('#^HTTP/\S+\s+(\d{3})\b#', (string) $responseHeaders[0], $m) !== 1) {
            return null;
        }
        return (int) $m[1];
    }

    /**
     * Whether a curl error number means the server's TLS certificate couldn't be verified:
     * CURLE_PEER_FAILED_VERIFICATION (60, which absorbed CURLE_SSL_CACERT) or its old number 51.
     */
    public static function isCertificateError(int $errno): bool
    {
        return $errno === 60 || $errno === 51;
    }

    /**
     * Whether a curl error number means PHP's own CA bundle couldn't be loaded (CURLE_SSL_CACERT_BADFILE,
     * 77: curl.cainfo names a file that isn't there or isn't a bundle) - this server's setup, not the
     * remote certificate.
     */
    public static function isCaBundleError(int $errno): bool
    {
        return $errno === 77;
    }

    /**
     * Whether the stream wrapper's warnings say PHP's own CA file couldn't be loaded (openssl.cafile
     * names a file that isn't there, or holds no certificates) - this server's setup, as curl's
     * errno 77 is, not the remote certificate.
     *
     * @param array<int, string> $warnings
     */
    public static function isCaFileWarning(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (stripos($warning, 'failed loading cafile') !== false || stripos($warning, 'no valid certs found cafile') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the stream wrapper's warnings say the server's TLS certificate couldn't be verified:
     * OpenSSL's "certificate verify failed" (untrusted, self-signed, expired), or PHP's own host name
     * check ("Peer certificate CN=... did not match expected CN=..."). Not "Failed to enable crypto"
     * on its own, which any failed handshake gives.
     *
     * @param array<int, string> $warnings
     */
    public static function isCertificateWarning(array $warnings): bool
    {
        foreach ($warnings as $warning) {
            if (stripos($warning, 'certificate verify failed') !== false
                || preg_match('/Peer certificate .* did not match expected/i', $warning) === 1) {
                return true;
            }
        }
        return false;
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

    /** A request URL for the log: no credentials, and no query, which can hold the search a user typed. */
    public static function requestForLogging(string $url): string
    {
        return self::withoutQuery(self::urlForLogging($url));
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
