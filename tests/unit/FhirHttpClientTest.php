<?php

namespace AEHRC\PedigreeEditorExternalModule\Tests;

use AEHRC\PedigreeEditorExternalModule\FakeCurl;
use AEHRC\PedigreeEditorExternalModule\FhirHttpClient;
use PHPUnit\Framework\TestCase;

// (the fakes first: see FakeCurl's docblock)
require_once __DIR__ . '/../support/FakeCurl.php';
require_once __DIR__ . '/../../classes/FhirHttpClient.php';

/** A client whose curl can't complete a request (http_code 0), so it falls back to the stream wrapper. */
class FallbackFhirHttpClient extends FhirHttpClient
{
    /** @var list<array{url: string, options: array<string, mixed>, ssl: array<string, mixed>}> */
    public array $streamRequests = [];

    /** @var array{0: string|false, 1: list<string>} */
    public array $streamResponse = [false, []];

    public bool $curl = false;

    #[\Override]
    protected function curlAvailable(): bool
    {
        return $this->curl;
    }

    /** @var list<string> the stream wrapper's warnings for the canned response */
    public array $streamWarnings = [];

    #[\Override]
    protected function streamRequest(string $fullUrl, array $httpOptions, array $sslOptions): array
    {
        $this->streamRequests[] = ['url' => $fullUrl, 'options' => $httpOptions, 'ssl' => $sslOptions];
        return [$this->streamResponse[0], $this->streamResponse[1], $this->streamWarnings];
    }

    /** @return array{0: string|false, 1: list<string>, 2: list<string>} */
    public function realStreamRequest(string $fullUrl): array
    {
        return parent::streamRequest($fullUrl, ['timeout' => 1], []);
    }
}

/**
 * A client whose REDCap-side inputs are set by the test: REDCap's CA bundle (null: the Control Center
 * setting is off), core's shouldUseProxy() (null: this REDCap hasn't got one) and the proxy host.
 * Fallback requests are answered from $streamResponses, in order, once $curl is false.
 */
class SeamedFhirHttpClient extends FallbackFhirHttpClient
{
    public ?string $bundle = null;

    public ?\Closure $coreRule = null;

    public ?string $proxyHost = null;

    /** @var list<array{0: string|false, 1: list<string>, 2: list<string>}> */
    public array $streamResponses = [];

    #[\Override]
    protected function redcapCaBundle(): ?string
    {
        return $this->bundle;
    }

    #[\Override]
    protected function coreProxyRule(): ?callable
    {
        return $this->coreRule;
    }

    #[\Override]
    protected function proxyHostname(): string
    {
        return $this->proxyHost ?? parent::proxyHostname();
    }

    #[\Override]
    protected function streamRequest(string $fullUrl, array $httpOptions, array $sslOptions): array
    {
        $this->streamRequests[] = ['url' => $fullUrl, 'options' => $httpOptions, 'ssl' => $sslOptions];
        return array_shift($this->streamResponses) ?? [false, [], []];
    }
}

/** Whether the module follows redirects from the Ontology Server and token endpoint, and how it reports them. */
class FhirHttpClientTest extends TestCase
{
    private const SERVER = 'https://ts.example.test/fhir';

    private string $log = '';

    private string $previousLog = '';

    #[\Override]
    protected function setUp(): void
    {
        FakeCurl::reset();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'fhirhttp');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    #[\Override]
    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog);
        @unlink($this->log);
    }

    private function logged(): string
    {
        return (string) file_get_contents($this->log);
    }

    // --- not following (the default) ---

    public function testByDefaultCurlIsToldNotToFollowRedirects(): void
    {
        $body = (new FhirHttpClient(7, false))->get(self::SERVER . '/metadata', ['Authorization: Bearer t']);

        $this->assertSame(FakeCurl::$response, $body);
        $options = FakeCurl::last();
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertArrayNotHasKey(CURLOPT_MAXREDIRS, $options);
        $this->assertArrayNotHasKey(CURLOPT_POSTREDIR, $options);
        $this->assertTrue($options[CURLOPT_HTTPGET]);
        $this->assertSame(self::SERVER . '/metadata', $options[CURLOPT_URL]);
        $this->assertSame(['Authorization: Bearer t'], $options[CURLOPT_HTTPHEADER]);
    }

    public function testTheTimeoutBoundsTheWholeRequestNotJustTheConnection(): void
    {
        (new FhirHttpClient(7, false))->get(self::SERVER . '/metadata');

        $this->assertSame(7, FakeCurl::last()[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(7, FakeCurl::last()[CURLOPT_TIMEOUT]);
    }

    public function testARedirectIsAFailedRequestThatNamesWhereItPointed(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'http://169.254.169.254/latest/meta-data/';
        $client = new FhirHttpClient(10, false);

        $this->assertFalse($client->get(self::SERVER . '/ValueSet/$expand?url=x'));
        $this->assertSame('http://169.254.169.254/latest/meta-data/', $client->lastRefusedRedirect());
        $this->assertTrue($client->failedOnRedirect());
        $this->assertStringContainsString('not following a redirect from https://ts.example.test/fhir/ValueSet/$expand'
            . ' to "http://169.254.169.254/latest/meta-data/"', $this->logged());
        $this->assertStringContainsString(FhirHttpClient::FOLLOW_SETTING_NAME, $this->logged());
    }

    public function testATokenRequestThatIsRedirectedFails(): void
    {
        FakeCurl::$httpCode = 307;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/token';
        $client = new FhirHttpClient(10, false);

        $this->assertFalse($client->post('https://auth.example.test/token', ['grant_type' => 'client_credentials'],
            'application/x-www-form-urlencoded', ['Authorization: Basic eDp5']));
        $this->assertSame('https://elsewhere.test/token', $client->lastRefusedRedirect());
        $this->assertFalse(FakeCurl::last()[CURLOPT_FOLLOWLOCATION]);
        $this->assertArrayNotHasKey(CURLOPT_POSTREDIR, FakeCurl::last());
    }

    public function testEvery3xxButNotModifiedIsARedirect(): void
    {
        foreach ([300, 301, 302, 303, 305, 307, 308, 399] as $status) {
            FakeCurl::$httpCode = $status;
            $client = new FhirHttpClient(10, false);
            $this->assertFalse($client->get(self::SERVER . '/metadata'), (string) $status);
            $this->assertNotNull($client->lastRefusedRedirect(), (string) $status);
        }
    }

    public function testNotModifiedIsNotARefusedRedirect(): void
    {
        FakeCurl::$httpCode = 304;
        $client = new FhirHttpClient(10, false);

        $client->get(self::SERVER . '/metadata');

        $this->assertNull($client->lastRefusedRedirect());
        $this->assertFalse($client->failedOnRedirect());
    }

    public function testTheTargetsCredentialsAreNotRecordedOrLogged(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://user:secret@elsewhere.test/fhir';
        $client = new FhirHttpClient(10, false);

        $client->get(self::SERVER . '/metadata');

        $this->assertSame('https://elsewhere.test/fhir', $client->lastRefusedRedirect());
        $this->assertStringNotContainsString('secret', $this->logged());
    }

    public function testARedirectThatNamesNowhereIsStillRefused(): void
    {
        FakeCurl::$httpCode = 302;
        $client = new FhirHttpClient(10, false);

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertSame('', $client->lastRefusedRedirect());
        $this->assertStringContainsString('(no Location)', $this->logged());
        $this->assertSame(' - the server redirected the request, and redirects are not followed. Enter the URL it'
            . ' redirects to (the better fix), or tick "' . FhirHttpClient::FOLLOW_SETTING_NAME . '"', $client->requestFailureAdvice());
    }

    public function testTheNextRequestStartsWithNoRefusedRedirect(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/';
        $client = new FhirHttpClient(10, false);
        $client->get(self::SERVER . '/metadata');

        FakeCurl::$httpCode = 200;
        $client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded');

        $this->assertNull($client->lastRefusedRedirect());
        $this->assertFalse($client->failedOnRedirect());
        $this->assertSame('', $client->requestFailureAdvice());
    }

    public function testOtherFailuresAreNotRedirects(): void
    {
        foreach ([404, 407, 500, 503] as $status) {
            FakeCurl::$httpCode = $status;
            $client = new FhirHttpClient(10, false);
            $this->assertFalse($client->get(self::SERVER . '/metadata'), (string) $status);
            $this->assertFalse($client->failedOnRedirect(), (string) $status);
        }
    }

    // --- following, when the admin ticks the setting ---

    public function testTickedCurlFollowsUpToTenRedirectsOverHttpOrHttpsOnly(): void
    {
        (new FhirHttpClient(10, true))->get(self::SERVER . '/metadata');

        $options = FakeCurl::last();
        $this->assertTrue($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(10, $options[CURLOPT_MAXREDIRS]);
        $this->assertArrayNotHasKey(CURLOPT_AUTOREFERER, $options, 'a redirect target is not told the URL, and search, it came from');
        if (defined('CURLOPT_REDIR_PROTOCOLS_STR')) {
            $this->assertSame('http,https', $options[CURLOPT_REDIR_PROTOCOLS_STR]);
        } else {
            $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
        }
        $this->assertArrayNotHasKey(CURLOPT_POSTREDIR, $options, 'only a POST needs it');
    }

    public function testTickedATokenRequestKeepsItsPostAndBodyAcrossARedirect(): void
    {
        (new FhirHttpClient(10, true))->post('https://auth.example.test/token', ['grant_type' => 'client_credentials'],
            'application/x-www-form-urlencoded', ['Authorization: Basic eDp5']);

        $options = FakeCurl::last();
        $this->assertTrue($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURL_REDIR_POST_301 | CURL_REDIR_POST_302, $options[CURLOPT_POSTREDIR], 'a 303 makes it a GET');
        $this->assertTrue($options[CURLOPT_POST]);
        $this->assertArrayNotHasKey(CURLOPT_CUSTOMREQUEST, $options, 'a custom POST method would stay POST after a 303');
        $this->assertSame('grant_type=client_credentials', $options[CURLOPT_POSTFIELDS]);
        $this->assertSame(['Authorization: Basic eDp5'], $options[CURLOPT_HTTPHEADER]);
    }

    public function testTickedARedirectCurlCouldNotFollowToTheEndIsReported(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'ftp://elsewhere.test/';
        $client = new FhirHttpClient(10, true);

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertNull($client->lastRefusedRedirect());
        $this->assertTrue($client->failedOnRedirect());
        $this->assertStringContainsString('could not follow the redirects from https://ts.example.test/fhir/metadata to the end', $this->logged());
        $this->assertStringContainsString("redirects could not be followed to the end", $client->requestFailureAdvice('/metadata'));
    }

    // --- the request itself ---

    public function testAJsonPostSendsItsContentType(): void
    {
        (new FhirHttpClient(10, false))->post(self::SERVER . '/x', ['a' => 1], 'application/json', ['Authorization: Bearer t']);

        $this->assertSame('{"a":1}', FakeCurl::last()[CURLOPT_POSTFIELDS]);
        $this->assertSame(['Content-Type: application/json', 'Content-Length: 7', 'Authorization: Bearer t'],
            FakeCurl::last()[CURLOPT_HTTPHEADER]);
    }

    public function testAnotherHostGoesThroughTheProxyAndThisOneDoesNot(): void
    {
        (new FhirHttpClient(10, false))->get(self::SERVER . '/metadata');
        $this->assertSame('http://proxy.example.test:3128', FakeCurl::last()[CURLOPT_PROXY]);

        FakeCurl::$sameHost = true;
        (new FhirHttpClient(10, false))->get(self::SERVER . '/metadata');
        $this->assertSame('', FakeCurl::last()[CURLOPT_PROXY], 'direct, not via a proxy from the environment');
    }

    // --- the fallback, which never follows ---

    public function testWhenCurlCannotCompleteTheRequestTheFallbackIsToldNotToFollow(): void
    {
        FakeCurl::$httpCode = 0;
        $client = new FallbackFhirHttpClient(7, true);
        $client->curl = true;
        $client->streamResponse = ['{"ok":true}', ['HTTP/1.1 200 OK']];

        $this->assertSame('{"ok":true}', $client->get(self::SERVER . '/metadata', ['Authorization: Bearer t']));
        $this->assertCount(1, FakeCurl::$requests, 'curl first');
        $options = $client->streamRequests[0]['options'];
        $this->assertSame(0, $options['follow_location']);
        $this->assertSame(7, $options['timeout']);
        $this->assertSame('GET', $options['method']);
        $this->assertStringContainsString("Authorization: Bearer t\r\n", $options['header']);
        $this->assertSame('tcp://proxy.example.test:3128', $options['proxy']);
    }

    public function testARequestThatRunsOutOfTimeIsNotSentAgainOnTheFallback(): void
    {
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = CURLE_OPERATION_TIMEDOUT;
        $client = new FallbackFhirHttpClient(7, false);
        $client->curl = true;

        $this->assertFalse($client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded'));
        $this->assertSame([], $client->streamRequests);
        $this->assertFalse($client->failedOnRedirect());
        $this->assertStringContainsString('no answer from https://auth.example.test/token within 7 seconds', $this->logged());
    }

    public function testARedirectChainThatStopsPartWayIsUnfinishedNotAFallbackRefusal(): void
    {
        // (ticked; curl followed a redirect to a server that didn't answer)
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 7;
        FakeCurl::$redirectCount = 1;
        $client = new FallbackFhirHttpClient(10, true);
        $client->curl = true;
        $client->streamResponse = ['', ['HTTP/1.1 302 Found', 'Location: https://down.test/fhir/metadata']];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertSame([], $client->streamRequests);
        $this->assertNull($client->lastRefusedRedirect());
        $this->assertStringContainsString('could not be followed to the end', $client->requestFailureAdvice('/metadata'));
    }

    public function testTheFallbackRefusesARedirectEvenWhenTheSettingIsTicked(): void
    {
        $client = new FallbackFhirHttpClient(10, true);
        $client->streamResponse = ['', ['HTTP/1.1 301 Moved Permanently', 'Location: /r4/metadata?x=1']];

        $this->assertFalse($client->get('http://ts.example.test/fhir/metadata'));
        $this->assertSame('http://ts.example.test/r4/metadata?x=1', $client->lastRefusedRedirect(), 'resolved against the request');
        $this->assertStringContainsString('never follows redirects', $this->logged());
        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringContainsString("redirected the request to 'http://ts.example.test/r4',", $advice);
        $this->assertStringContainsString("curl extension is unavailable or can't complete the request", $advice);
        $this->assertStringNotContainsString('tick', $advice);
    }

    public function testTheFallbackPostIsToldNotToFollowAndRefusesARedirect(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = ['', ['HTTP/1.1 302 Found', 'Location: https://elsewhere.test/token']];

        $this->assertFalse($client->post('https://auth.example.test/token', ['grant_type' => 'client_credentials'],
            'application/x-www-form-urlencoded', ['Authorization: Basic eDp5']));
        $options = $client->streamRequests[0]['options'];
        $this->assertSame(0, $options['follow_location']);
        $this->assertSame('POST', $options['method']);
        $this->assertSame('grant_type=client_credentials', $options['content']);
        $this->assertSame('https://elsewhere.test/token', $client->lastRefusedRedirect());
    }

    public function testTheFallbackPassesOnNotModified(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = ['', ['HTTP/1.1 304 Not Modified']];

        $this->assertSame('', $client->get(self::SERVER . '/metadata'));
        $this->assertNull($client->lastRefusedRedirect());
    }

    // --- what the settings check says ---

    public function testTheAdviceNamesTheUrlToEnterAndBothFixes(): void
    {
        FakeCurl::$httpCode = 301;
        FakeCurl::$redirectUrl = 'https://ts.example.test/fhir/metadata?_format=json';
        $client = new FhirHttpClient(10, false);
        $client->get('http://ts.example.test/fhir/metadata');

        $this->assertSame(" - the server redirected the request to 'https://ts.example.test/fhir', and redirects are not"
            . ' followed. Enter the URL it redirects to (the better fix), or tick "'
            . FhirHttpClient::FOLLOW_SETTING_NAME . '"', $client->requestFailureAdvice('/metadata'));
    }

    public function testTheAdviceOnlyTrimsTheProbesOwnPath(): void
    {
        FakeCurl::$httpCode = 301;
        FakeCurl::$redirectUrl = 'https://ts.example.test/r4';
        $client = new FhirHttpClient(10, false);
        $client->get('http://ts.example.test/fhir/metadata');

        $this->assertStringContainsString("to 'https://ts.example.test/r4',", $client->requestFailureAdvice('/metadata'));
    }

    public function testTheAdviceEscapesTheTarget(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/"><script>alert(1)</script>';
        $client = new FhirHttpClient(10, false);
        $client->get(self::SERVER . '/metadata');

        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringNotContainsString('<', $advice);
        $this->assertStringContainsString('"&gt;&lt;script&gt;', $advice);
    }

    public function testTheAdviceShowsAUrlsAmpersandsAndApostrophesAsTheyAre(): void
    {
        // (REDCap shows the error in a plain-text alert: &amp; would show as it's written)
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = "https://elsewhere.test/o'brien/fhir/metadata";
        $client = new FhirHttpClient(10, false);
        $client->get(self::SERVER . '/metadata');

        $this->assertStringContainsString("to 'https://elsewhere.test/o'brien/fhir',", $client->requestFailureAdvice('/metadata'));
        $this->assertSame('a=1&b=2 &lt;b&gt;', FhirHttpClient::forDialog('a=1&b=2 <b>'));
    }

    // --- helpers ---

    public function testIsTicked(): void
    {
        foreach ([true, 1, '1', 'true'] as $value) {
            $this->assertTrue(FhirHttpClient::isTicked($value), var_export($value, true));
        }
        foreach ([false, null, 0, '0', '', 'false', 'yes', [true]] as $value) {
            $this->assertFalse(FhirHttpClient::isTicked($value), var_export($value, true));
        }
    }

    public function testIsRedirectStatus(): void
    {
        foreach ([300, 301, '302', 307, 308, 399] as $status) {
            $this->assertTrue(FhirHttpClient::isRedirectStatus($status), (string) $status);
        }
        foreach ([200, 299, 304, 400, 404, 0, '', null] as $status) {
            $this->assertFalse(FhirHttpClient::isRedirectStatus($status), var_export($status, true));
        }
    }

    public function testIsRedirectResponse(): void
    {
        foreach (['HTTP/1.1 302 Found', 'HTTP/1.0 301 Moved Permanently', 'HTTP/2 307', 'HTTP/1.1 300 Multiple Choices'] as $status) {
            $this->assertTrue(FhirHttpClient::isRedirectResponse([$status, 'Location: https://elsewhere.test/']), $status);
        }
        foreach ([['HTTP/1.1 200 OK'], ['HTTP/1.1 304 Not Modified'], ['HTTP/1.1 404 Not Found'], ['HTTP/1.1 3000 Odd'], [], ['Location: x']] as $headers) {
            $this->assertFalse(FhirHttpClient::isRedirectResponse($headers), var_export($headers, true));
        }
    }

    public function testRedirectLocation(): void
    {
        $this->assertSame('https://b.test/', FhirHttpClient::redirectLocation(['HTTP/1.1 302 Found', 'location:  https://a.test/ ',
            'HTTP/1.1 302 Found', 'Location: https://b.test/']));
        $this->assertNull(FhirHttpClient::redirectLocation(['HTTP/1.1 302 Found', 'Location:']));
        $this->assertNull(FhirHttpClient::redirectLocation([]));
    }

    public function testResolveLocation(): void
    {
        $from = 'http://ts.example.test:8080/fhir/metadata?x=1';
        $this->assertSame('https://other.test/a', FhirHttpClient::resolveLocation('https://other.test/a', $from));
        $this->assertSame('http://cdn.test/a', FhirHttpClient::resolveLocation('//cdn.test/a', $from));
        $this->assertSame('http://ts.example.test:8080/r4/metadata', FhirHttpClient::resolveLocation('/r4/metadata', $from));
        $this->assertSame('http://ts.example.test:8080/fhir/other', FhirHttpClient::resolveLocation('other', $from));
        $this->assertSame('http://ts.example.test:8080/fhir/metadata?y=2', FhirHttpClient::resolveLocation('?y=2', $from));
        $this->assertSame('http://ts.example.test:8080/fhir/metadata?x=1#f', FhirHttpClient::resolveLocation('#f', $from));
        $this->assertSame('http://ts.example.test:8080/fhir/metadata?x=1', FhirHttpClient::resolveLocation('', $from));
        $this->assertSame('https://h.test/p#f', FhirHttpClient::resolveLocation('#f', 'https://h.test/p'));
        $this->assertNull(FhirHttpClient::resolveLocation('/r4', 'not a url'));
    }

    public function testWithoutQuery(): void
    {
        $this->assertSame('https://a.test/fhir', FhirHttpClient::withoutQuery('https://a.test/fhir?x=1#y'));
        $this->assertSame('https://a.test/fhir', FhirHttpClient::withoutQuery('https://a.test/fhir#y?x'));
        $this->assertSame('https://a.test/fhir', FhirHttpClient::withoutQuery('https://a.test/fhir'));
    }

    public function testUrlForLoggingStripsCredentials(): void
    {
        $this->assertSame('https://a.test:8443/p?q=1', FhirHttpClient::urlForLogging('https://u:p@a.test:8443/p?q=1'));
        $this->assertSame('https://a.test/p', FhirHttpClient::urlForLogging('https://a.test/p'));
        $this->assertSame('', FhirHttpClient::urlForLogging(null));
    }

    // --- TLS certificate checks, refusals ---

    public function testByDefaultCurlChecksTheCertificateAndHostName(): void
    {
        (new FhirHttpClient(10, false))->get(self::SERVER . '/metadata');
        $this->assertTrue(FakeCurl::last()[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, FakeCurl::last()[CURLOPT_SSL_VERIFYHOST]);

        (new FhirHttpClient(10, false))->post('https://auth.example.test/token', ['grant_type' => 'client_credentials'],
            'application/x-www-form-urlencoded');
        $this->assertTrue(FakeCurl::last()[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, FakeCurl::last()[CURLOPT_SSL_VERIFYHOST]);
    }

    public function testWhenSkipIsTickedCurlDoesNotCheckTheCertificate(): void
    {
        (new FhirHttpClient(10, false, true))->get(self::SERVER . '/metadata');

        $this->assertFalse(FakeCurl::last()[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(0, FakeCurl::last()[CURLOPT_SSL_VERIFYHOST]);
    }

    public function testTheFallbackChecksTheCertificateUnlessSkipped(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = ['{}', ['HTTP/1.1 200 OK']];
        $client->get(self::SERVER . '/metadata');
        $this->assertSame(['verify_peer' => true, 'verify_peer_name' => true], $client->streamRequests[0]['ssl']);

        $skipping = new FallbackFhirHttpClient(10, false, true);
        $skipping->streamResponse = ['{}', ['HTTP/1.1 200 OK']];
        $skipping->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded');
        $this->assertSame(['verify_peer' => false, 'verify_peer_name' => false], $skipping->streamRequests[0]['ssl']);
    }

    public function testACertificateFailureIsNotRetriedOnTheFallbackAndIsExplained(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->curl = true;
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertSame([], $client->streamRequests, 'not sent again on the fallback');
        $this->assertTrue($client->failedOnCertificate());
        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringStartsWith(" - the server's TLS certificate could not be verified", $advice);
        $this->assertStringContainsString("PHP's CA bundle", $advice);
        $this->assertStringContainsString('"' . FhirHttpClient::SKIP_TLS_SETTING_NAME . '"', $advice);
        $this->assertSame(' - the TLS certificate of the Ontology Server could not be verified.', $client->failureReason('Ontology Server'));
        $this->assertTrue($client->failureNeedsAdmin());
        $this->assertStringContainsString('could not be verified', $this->logged());
    }

    public function testAFallbackCertificateFailureIsRecognised(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        // (the warnings PHP 8.3 gives for a self-signed certificate: the last one doesn't name it)
        $client->streamWarnings = [
            "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
            'file_get_contents(): Failed to enable crypto',
            'file_get_contents(https://ts.example.test/fhir/metadata): Failed to open stream: operation failed',
        ];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertTrue($client->failedOnCertificate());
    }

    public function testTheFallbackCollectsEveryWarningAndLeavesTheErrorHandlerAsItWas(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $before = set_error_handler(null);
        restore_error_handler();

        [$content, , $warnings] = $client->realStreamRequest('file:///nonexistent/pedigree-test');

        $this->assertFalse($content);
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('Failed to open stream', (string) end($warnings));
        $after = set_error_handler(null);
        restore_error_handler();
        $this->assertSame($before, $after);
    }

    public function testEveryStatusFrom400IsAFailureAndIsNamed(): void
    {
        FakeCurl::$response = '{"resourceType":"OperationOutcome"}';
        $client = new FhirHttpClient(10, false);
        foreach ([400, 401, 403, 404, 407, 410, 422, 500, 503] as $status) {
            FakeCurl::$httpCode = $status;
            $this->assertFalse($client->get(self::SERVER . '/metadata'), (string) $status);
            $this->assertSame($status, $client->refusedWithStatus());
        }
        FakeCurl::$httpCode = 401;
        $client->get(self::SERVER . '/metadata');
        $this->assertSame(' - the server answered HTTP 401 (check the authentication settings)', $client->requestFailureAdvice('/metadata'));
        $this->assertSame(' - the Ontology Server refused the request (HTTP 401).', $client->failureReason('Ontology Server'));
        $this->assertTrue($client->failureNeedsAdmin());

        foreach ([403, 407] as $status) {
            FakeCurl::$httpCode = $status;
            $client->get(self::SERVER . '/metadata');
            $this->assertTrue($client->failureNeedsAdmin(), (string) $status);
        }

        // (Ontoserver: an unknown code; a search too broad to expand)
        foreach ([404, 422, 400] as $status) {
            FakeCurl::$httpCode = $status;
            $client->get(self::SERVER . '/CodeSystem/$lookup');
            $this->assertSame(" - the Ontology Server could not answer the request (HTTP $status).", $client->failureReason('Ontology Server'));
            $this->assertFalse($client->failureNeedsAdmin(), (string) $status);
        }

        FakeCurl::$httpCode = 200;
        $this->assertSame('{"resourceType":"OperationOutcome"}', $client->get(self::SERVER . '/metadata'));
        $this->assertNull($client->refusedWithStatus(), 'reset by the next request');
        $this->assertSame('', $client->failureReason('Ontology Server'));
        $this->assertFalse($client->failureNeedsAdmin());
    }

    public function testAFallbackRefusalIsRecorded(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = [false, ['HTTP/1.1 403 Forbidden']];

        $this->assertFalse($client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded'));
        $this->assertSame(403, $client->refusedWithStatus());
    }

    public function testEachRequestStartsWithoutTheLastOnesCertificateFailure(): void
    {
        $client = new FhirHttpClient(10, false);
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        $client->get(self::SERVER . '/metadata');

        FakeCurl::reset();
        $client->get(self::SERVER . '/metadata');
        $this->assertFalse($client->failedOnCertificate());
    }

    public function testCertificateErrorsAndWarnings(): void
    {
        foreach ([60, 51] as $errno) {
            $this->assertTrue(FhirHttpClient::isCertificateError($errno), (string) $errno);
        }
        foreach ([0, 6, 7, 28, 35, 58, 77] as $errno) {
            $this->assertFalse(FhirHttpClient::isCertificateError($errno), (string) $errno);
        }
        $this->assertTrue(FhirHttpClient::isCaBundleError(77));
        $this->assertFalse(FhirHttpClient::isCaBundleError(60));
        $this->assertTrue(FhirHttpClient::isCertificateWarning(["file_get_contents(): Peer certificate CN=`*.badssl.com' did not match expected CN=`wrong.host.badssl.com'"]));
        $this->assertFalse(FhirHttpClient::isCertificateWarning(['file_get_contents(): Failed to enable crypto']));
        $this->assertSame(401, FhirHttpClient::responseStatus(['HTTP/1.1 401 Unauthorized']));
        $this->assertNull(FhirHttpClient::responseStatus([]));
    }

    public function testARefusedRedirectNeedsAnAdmin(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/fhir/metadata';
        $client = new FhirHttpClient(10, false);
        $client->get(self::SERVER . '/metadata');

        $this->assertSame(' - the Ontology Server redirected the request, and the module did not follow the redirect to the end.',
            $client->failureReason('Ontology Server'));
        $this->assertTrue($client->failureNeedsAdmin());
    }

    public function testAMissingCaBundleIsNotBlamedOnTheServer(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->curl = true;
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 77;

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertSame([], $client->streamRequests, 'the fallback would use the same bundle');
        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $advice);
        $this->assertStringNotContainsString(FhirHttpClient::SKIP_TLS_SETTING_NAME, $advice, 'turning checks off is not the fix');
        $this->assertTrue($client->failureNeedsAdmin());
        $this->assertStringContainsString("PHP's CA bundle", $client->failureReason('Ontology Server'));
    }

    public function testTheLogLeavesOutTheQueryAUserTyped(): void
    {
        $client = new FhirHttpClient(10, false);
        FakeCurl::$response = '{}';
        FakeCurl::$httpCode = 404;
        $client->get(self::SERVER . '/ValueSet/$expand?url=x&filter=asthma');
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = CURLE_OPERATION_TIMEDOUT;
        $client->get(self::SERVER . '/ValueSet/$expand?url=x&filter=asthma');
        FakeCurl::$errno = 60;
        $client->get(self::SERVER . '/ValueSet/$expand?url=x&filter=asthma');
        FakeCurl::$errno = 0;
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/fhir';
        $client->get(self::SERVER . '/ValueSet/$expand?url=x&filter=asthma');

        $this->assertSame(4, substr_count($this->logged(), self::SERVER . '/ValueSet/$expand'));
        $this->assertStringNotContainsString('asthma', $this->logged());
    }

    // --- review fixes, second round ---

    public function testARefusedTokenRequestsOauthErrorIsKeptAndEscapedInTheAdvice(): void
    {
        FakeCurl::$response = '{"error":"invalid_client","error_description":"Client <b>authentication</b> failed"}';
        FakeCurl::$httpCode = 401;
        $client = new FhirHttpClient(10, false);

        $this->assertFalse($client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded'));

        $this->assertSame(': invalid_client - Client <b>authentication</b> failed', $client->oauthError());
        $this->assertSame(' - the server answered HTTP 401 (check the authentication settings): invalid_client - Client &lt;b&gt;authentication&lt;/b&gt; failed',
            $client->requestFailureAdvice());

        FakeCurl::$response = '{"resourceType":"OperationOutcome"}';
        $client->get(self::SERVER . '/metadata');
        $this->assertSame('', $client->oauthError(), 'not an OAuth2 error');
    }

    public function testARedirectTargetsQueryIsNotLogged(): void
    {
        FakeCurl::$httpCode = 301;
        FakeCurl::$redirectUrl = 'https://other.example.test/fhir/ValueSet/$expand?url=x&filter=asthma';

        (new FhirHttpClient(10, false))->get(self::SERVER . '/ValueSet/$expand?url=x&filter=asthma');

        $this->assertStringContainsString('"https://other.example.test/fhir/ValueSet/$expand"', $this->logged());
        $this->assertStringNotContainsString('asthma', $this->logged());
    }

    public function testATimeoutIsNamedAndDoesNotOutliveItsRequest(): void
    {
        $client = new FhirHttpClient(7, false);
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = CURLE_OPERATION_TIMEDOUT;
        $client->get(self::SERVER . '/metadata');
        $this->assertStringStartsWith(' - no answer within 7 seconds', $client->requestFailureAdvice('/metadata'));

        FakeCurl::$errno = 0;
        FakeCurl::$response = '';
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = self::SERVER . '/metadata';
        $client->get(self::SERVER . '/metadata');
        $this->assertStringContainsString('redirected the request', $client->requestFailureAdvice('/metadata'));
    }

    public function testACertificateFailureAfterARedirectNamesTheRedirect(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        FakeCurl::$redirectCount = 1;
        $client = new FhirHttpClient(10, true);

        $client->get(self::SERVER . '/metadata');

        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringContainsString('the TLS certificate of the server it led to could not be verified', $advice);
        $this->assertStringNotContainsString(FhirHttpClient::SKIP_TLS_SETTING_NAME, $advice);
    }

    public function testAProxyRefusalNamesTheProxy(): void
    {
        FakeCurl::$httpCode = 407;
        $client = new FhirHttpClient(10, false);

        $client->get(self::SERVER . '/metadata');

        $this->assertStringStartsWith(' - the proxy refused the request (HTTP 407)', $client->requestFailureAdvice('/metadata'));
    }

    public function testAnOauthErrorOn400StillPointsAtTheAuthenticationSettings(): void
    {
        FakeCurl::$response = '{"error":"unauthorized_client"}';
        FakeCurl::$httpCode = 400;
        $client = new FhirHttpClient(10, false);

        $client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded');

        $this->assertSame(' - the server answered HTTP 400 (check the authentication settings): unauthorized_client', $client->requestFailureAdvice());
    }

    public function testAProxyRefusingAnHttpsConnectIsNamedAndNotRetriedOnTheFallback(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->curl = true;
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 56;
        FakeCurl::$connectCode = 407;

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertSame([], $client->streamRequests);
        $this->assertStringStartsWith(' - the proxy refused the request (HTTP 407)', $client->requestFailureAdvice('/metadata'));
        $this->assertTrue($client->failureNeedsAdmin());
    }

    public function testATimeoutIsNamedForTheBrowserAndIsNotAnAdminProblem(): void
    {
        $client = new FhirHttpClient(7, false);
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = CURLE_OPERATION_TIMEDOUT;

        $client->get(self::SERVER . '/metadata');

        $this->assertTrue($client->timedOut());
        $this->assertSame(' - the Ontology Server did not answer within 7 seconds.', $client->failureReason('Ontology Server'));
        $this->assertFalse($client->failureNeedsAdmin());
    }

    // --- a refused cached token, URLs that aren't http(s), the fallback's refusals ---

    /** @return list<string> the Bearer token each request carried, or '-' */
    private static function bearersSent(): array
    {
        return array_map(static function (array $options): string {
            foreach ($options[CURLOPT_HTTPHEADER] ?? [] as $header) {
                if (str_starts_with($header, 'Authorization: Bearer ')) {
                    return substr($header, 22);
                }
            }
            return '-';
        }, FakeCurl::$requests);
    }

    public function testARefusedCachedTokenIsReplacedAndTheLookupSentOnceMore(): void
    {
        FakeCurl::$queue = [['{}', 401], ['{"resourceType":"Parameters"}', 200]];
        $fetched = 0;

        $result = (new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/CodeSystem/$lookup', ['Accept: application/fhir+json'],
            'old', true, function () use (&$fetched) {
                $fetched++;
                return 'new';
            });

        $this->assertSame('{"resourceType":"Parameters"}', $result);
        $this->assertSame(1, $fetched);
        $this->assertSame(['old', 'new'], self::bearersSent());
        $this->assertContains('Accept: application/fhir+json', FakeCurl::last()[CURLOPT_HTTPHEADER]);
        $this->assertStringContainsString('refused the cached access token', $this->logged());
    }

    public function testAFreshTokenA403AndNoTokenAreNotRetried(): void
    {
        $never = function () {
            $this->fail('no new token');
        };
        FakeCurl::$httpCode = 401;
        $this->assertFalse((new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/metadata', [], 'fresh', false, $never));
        FakeCurl::$httpCode = 403;
        $this->assertFalse((new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/metadata', [], 'old', true, $never));
        FakeCurl::$httpCode = 401;
        $this->assertFalse((new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/metadata', [], null, true, $never));

        $this->assertSame(['fresh', 'old', '-'], self::bearersSent());
    }

    public function testNoSecondLookupWhenTheNewTokenCannotBeFetched(): void
    {
        FakeCurl::$httpCode = 401;

        $result = (new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/metadata', [], 'old', true, fn () => false);

        $this->assertNull($result);
        $this->assertSame(['old'], self::bearersSent());
    }

    public function testALookupSendsAtMostTwoRequests(): void
    {
        FakeCurl::$httpCode = 401;

        $this->assertFalse((new FhirHttpClient(10, false))->getWithTokenRetry(self::SERVER . '/metadata', [], 'old', true, fn () => 'new'));

        $this->assertSame(['old', 'new'], self::bearersSent());
    }

    /** @return list<array{0: string}> */
    public static function urlsThatAreNotHttp(): array
    {
        return [[''], ['/token'], ['file:///etc/passwd'], ['ftp://auth.example.test/token'], ['https://'], ['http:/token'], ['mailto:a@example.test'],
            ['javascript:alert(1)']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('urlsThatAreNotHttp')]
    public function testAUrlThatIsNotAnAbsoluteHttpUrlIsNotRequested(string $url): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->curl = true;
        FakeCurl::$httpCode = 0;

        $this->assertFalse($client->post($url, ['grant_type' => 'client_credentials'], 'application/x-www-form-urlencoded'));
        $this->assertFalse($client->get($url));

        $this->assertSame([], FakeCurl::$requests);
        $this->assertSame([], $client->streamRequests);
        $this->assertSame(' - the token endpoint\'s URL is missing or is not an http(s) URL.', $client->failureReason('token endpoint'));
        $this->assertSame(' - the URL is missing or is not an http(s) URL', $client->requestFailureAdvice());
        $this->assertTrue($client->failureNeedsAdmin());
    }

    public function testAnHttpUrlIsStillRequestedAfterARefusedOne(): void
    {
        $client = new FhirHttpClient(10, false);
        $client->get('');

        $this->assertNotFalse($client->get('HTTPS://ts.example.test/fhir/metadata'));
        $this->assertSame('', $client->failureReason('Ontology Server'));
    }

    public function testTheFallbackKeepsARefusalsBodyForTheOauthError(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = ['{"error":"invalid_client","error_description":"Bad secret"}', ['HTTP/1.1 401 Unauthorized']];

        $this->assertFalse($client->post('https://auth.example.test/token', 'grant_type=client_credentials', 'application/x-www-form-urlencoded'));

        $this->assertTrue($client->streamRequests[0]['options']['ignore_errors']);
        $this->assertSame(': invalid_client - Bad secret', $client->oauthError());
        $this->assertSame(401, $client->refusedWithStatus());
    }

    public function testTheFallbackNeverReturnsARefusalsBodyAsAResult(): void
    {
        $client = new FallbackFhirHttpClient(10, false);
        $client->streamResponse = ['<html>Service Unavailable</html>', ['HTTP/1.1 503 Service Unavailable']];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertFalse($client->post(self::SERVER . '/ValueSet/$expand', '{}', 'application/json'));
    }

    public function testAUrlWithNoSchemeIsSentAsHttpAsCurlAlwaysAssumed(): void
    {
        $client = new FhirHttpClient(10, false);

        $this->assertNotFalse($client->get('tx.ontoserver.csiro.au/fhir/metadata'));

        $this->assertSame('http://tx.ontoserver.csiro.au/fhir/metadata', FakeCurl::last()[CURLOPT_URL]);

        $client->get('localhost:8080/fhir/metadata');
        $this->assertSame('http://localhost:8080/fhir/metadata', FakeCurl::last()[CURLOPT_URL], 'a port, not a scheme');
        $client->get('localhost:8080?x=1');
        $this->assertSame('http://localhost:8080?x=1', FakeCurl::last()[CURLOPT_URL], 'a port before a query');
        $client->get('https://ts.example.test/fhir/metadata');
        $this->assertSame('https://ts.example.test/fhir/metadata', FakeCurl::last()[CURLOPT_URL], 'a scheme is kept');
    }

    // --- REDCap's CA bundle and core's proxy rule ---

    private const BUNDLE = '/var/www/redcap/redcap_v17.6.10/Resources/misc/cacert.pem';

    /** The warnings PHP 8.3's stream wrapper gives for a certificate it can't verify. */
    private const CERTIFICATE_WARNINGS = [
        "file_get_contents(): SSL operation failed with code 1. OpenSSL Error messages:\nerror:0A000086:SSL routines::certificate verify failed",
        'file_get_contents(): Failed to enable crypto',
    ];

    private function seamed($timeout = 10, bool $follow = false, bool $skipTls = false, ?string $bundle = self::BUNDLE): SeamedFhirHttpClient
    {
        $client = new SeamedFhirHttpClient($timeout, $follow, $skipTls);
        $client->curl = true;
        $client->bundle = $bundle;
        return $client;
    }

    /** @return list<mixed> each curl request's CURLOPT_CAINFO (null: none) */
    private static function caFilesSent(): array
    {
        return array_map(static fn (array $options) => $options[CURLOPT_CAINFO] ?? null, FakeCurl::$requests);
    }

    public function testACertificateTheServersStoreCantVerifyIsRetriedWithRedcapsBundle(): void
    {
        FakeCurl::$queue = [[false, 0, 60], ['{"resourceType":"CapabilityStatement"}', 200, 0]];
        $client = $this->seamed();

        $this->assertSame('{"resourceType":"CapabilityStatement"}', $client->get(self::SERVER . '/metadata'));

        $this->assertSame([null, self::BUNDLE], self::caFilesSent());
        $this->assertTrue(FakeCurl::last()[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, FakeCurl::last()[CURLOPT_SSL_VERIFYHOST]);
        $this->assertFalse($client->failedOnCertificate());
        $this->assertStringContainsString("was verified with REDCap's CA bundle", $this->logged());
    }

    public function testAStoreThatCantBeLoadedIsRetriedWithRedcapsBundle(): void
    {
        FakeCurl::$queue = [[false, 0, 77], ['{}', 200, 0]];

        $this->assertSame('{}', $this->seamed()->post(self::SERVER . '/ValueSet/$expand', '{}', 'application/json'));
        $this->assertSame([null, self::BUNDLE], self::caFilesSent());
    }

    public function testAnInternalCaInTheServersStoreIsNotRetried(): void
    {
        $this->seamed()->get(self::SERVER . '/metadata');
        $this->assertSame([null], self::caFilesSent());
    }

    public function testNoRetryWhenRedcapsBundleSettingIsOffOrTheFileIsMissing(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        $client = $this->seamed(10, false, false, null);

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertCount(1, FakeCurl::$requests);
        $this->assertStringNotContainsString("REDCap's CA bundle", $client->requestFailureAdvice('/metadata'));
    }

    public function testNoRetryWhenTheCheckIsSkipped(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;

        $this->seamed(10, false, true)->get(self::SERVER . '/metadata');
        $this->assertCount(1, FakeCurl::$requests);
    }

    public function testNoRetryAfterAFollowedRedirect(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        FakeCurl::$redirectCount = 1;

        $this->seamed(10, true)->post('https://auth.example.test/token', ['grant_type' => 'client_credentials'], 'application/x-www-form-urlencoded');
        $this->assertCount(1, FakeCurl::$requests, 'the first server already had the POST');
    }

    public function testATokenRequestIsSentOnceOnTheRetry(): void
    {
        FakeCurl::$queue = [[false, 0, 60], ['{"access_token":"t"}', 200, 0]];

        $this->assertSame('{"access_token":"t"}', $this->seamed()->post('https://auth.example.test/token',
            ['grant_type' => 'client_credentials'], 'application/x-www-form-urlencoded'));
        $this->assertSame([null, self::BUNDLE], self::caFilesSent());
    }

    public function testALookupWithATokenRetryRetriesTheCertificateToo(): void
    {
        FakeCurl::$queue = [[false, 0, 60], ['{"resourceType":"Parameters"}', 200, 0]];

        $result = $this->seamed()->getWithTokenRetry(self::SERVER . '/CodeSystem/$lookup', [], 'tok', true,
            static fn () => 'never');

        $this->assertSame('{"resourceType":"Parameters"}', $result);
        $this->assertSame([null, self::BUNDLE], self::caFilesSent());
        $this->assertSame(['tok', 'tok'], self::bearersSent(), 'the same token: a certificate is not a 401');
    }

    public function testTheRetryGetsOnlyTheTimeLeft(): void
    {
        FakeCurl::$queue = [[false, 0, 60], ['{}', 200, 0]];
        FakeCurl::$totalTime = 2.5;

        $this->seamed(10)->get(self::SERVER . '/metadata');

        $this->assertSame(10, FakeCurl::$requests[0][CURLOPT_TIMEOUT]);
        $this->assertArrayNotHasKey(CURLOPT_TIMEOUT_MS, FakeCurl::$requests[0]);
        $this->assertSame(7500, FakeCurl::$requests[1][CURLOPT_TIMEOUT_MS]);
        $this->assertSame(7500, FakeCurl::$requests[1][CURLOPT_CONNECTTIMEOUT_MS]);
    }

    public function testNoRetryWhenTheTimeIsUsedUp(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        FakeCurl::$totalTime = 4.95;

        $this->seamed(5)->get(self::SERVER . '/metadata');
        $this->assertCount(1, FakeCurl::$requests);
    }

    public function testBundleRetryTimeLeft(): void
    {
        $this->assertNull(FhirHttpClient::bundleRetryTimeLeft(false, 0, 10, 0.0), 'no bundle');
        $this->assertNull(FhirHttpClient::bundleRetryTimeLeft(true, 1, 10, 0.0), 'after a redirect');
        $this->assertSame(INF, FhirHttpClient::bundleRetryTimeLeft(true, 0, null, 3.0), 'no timeout');
        $this->assertSame(6.0, FhirHttpClient::bundleRetryTimeLeft(true, 0, '10', 4.0));
        $this->assertEqualsWithDelta(0.15, FhirHttpClient::bundleRetryTimeLeft(true, 0, 1, 0.85), 1e-9, 'just enough');
        $this->assertNull(FhirHttpClient::bundleRetryTimeLeft(true, 0, 1, 0.95), 'not enough');
    }

    public function testWhenBothStoresFailTheAdviceSaysRedcapsBundleWasTried(): void
    {
        FakeCurl::$response = false;
        FakeCurl::$httpCode = 0;
        FakeCurl::$errno = 60;
        $client = $this->seamed();

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertCount(2, FakeCurl::$requests);
        $this->assertSame([], $client->streamRequests, 'still not sent on the fallback');
        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringStartsWith(" - the server's TLS certificate could not be verified", $advice);
        $this->assertStringContainsString('"' . FhirHttpClient::SKIP_TLS_SETTING_NAME . '"', $advice);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $advice);
        $this->assertTrue($client->failedOnCertificate());
    }

    public function testTheFallbackRetriesWithRedcapsBundle(): void
    {
        $client = $this->seamed();
        $client->curl = false;
        $client->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $client->get(self::SERVER . '/metadata'));

        $this->assertCount(2, $client->streamRequests);
        $this->assertArrayNotHasKey('cafile', $client->streamRequests[0]['ssl']);
        $this->assertSame(self::BUNDLE, $client->streamRequests[1]['ssl']['cafile']);
        $this->assertTrue($client->streamRequests[1]['ssl']['verify_peer']);
        $this->assertLessThanOrEqual(10.0, $client->streamRequests[1]['options']['timeout']);
        $this->assertGreaterThan(9.0, $client->streamRequests[1]['options']['timeout']);
    }

    public function testTheFallbackDoesNotRetryWithoutRedcapsBundle(): void
    {
        $client = $this->seamed(10, false, false, null);
        $client->curl = false;
        $client->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS]];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertCount(1, $client->streamRequests);
    }

    public function testASuccessWithRedcapsBundleIsLoggedOncePerSessionPerHost(): void
    {
        $_SESSION = [];
        try {
            for ($i = 0; $i < 3; $i++) {
                FakeCurl::$queue = [[false, 0, 60], ['{}', 200, 0]];
                $this->seamed()->get(self::SERVER . '/metadata');
            }
            FakeCurl::$queue = [[false, 0, 60], ['{}', 200, 0]];
            $this->seamed()->get('https://other.example.test/fhir/metadata');
        } finally {
            unset($_SESSION);
        }

        $this->assertSame(1, substr_count($this->logged(), self::SERVER . "/metadata was verified with REDCap's CA bundle"));
        $this->assertSame(1, substr_count($this->logged(), "https://other.example.test/fhir/metadata was verified with REDCap's CA bundle"));
    }

    public function testCoresProxyRuleDecidesWhereItExists(): void
    {
        $asked = [];
        $client = $this->seamed();
        $client->coreRule = static function (string $url) use (&$asked): bool {
            $asked[] = $url;
            return true;
        };
        // (REDCap's own host: core's rule, with "proxy same host" on, still sends it via the proxy)
        FakeCurl::$sameHost = true;

        $client->get(self::SERVER . '/metadata');
        $client->post(self::SERVER . '/ValueSet/$expand', '{}', 'application/json');

        $this->assertSame(['http://proxy.example.test:3128', 'http://proxy.example.test:3128'],
            array_map(static fn (array $options) => $options[CURLOPT_PROXY] ?? null, FakeCurl::$requests));
        $this->assertSame([self::SERVER . '/metadata', self::SERVER . '/ValueSet/$expand'], $asked);
    }

    public function testCoresProxyRuleCanSendARequestDirect(): void
    {
        $client = $this->seamed();
        $client->coreRule = static fn (string $url): bool => false;

        $client->get(self::SERVER . '/metadata');
        $this->assertSame('', FakeCurl::last()[CURLOPT_PROXY], 'direct, not via a proxy from the environment');
    }

    public function testNoProxyIsSetWhenNoneIsConfigured(): void
    {
        $client = $this->seamed();
        $client->proxyHost = '';
        $client->get(self::SERVER . '/metadata');
        $this->assertSame('', FakeCurl::last()[CURLOPT_PROXY], 'curl: none, not one from the environment');

        $client->curl = false;
        $client->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];
        $client->get(self::SERVER . '/metadata');
        $this->assertArrayNotHasKey('proxy', $client->streamRequests[0]['options'], 'the fallback');
    }

    public function testTheFallbackFollowsCoresProxyRule(): void
    {
        $client = $this->seamed();
        $client->curl = false;
        $client->coreRule = static fn (string $url): bool => true;
        FakeCurl::$sameHost = true;
        $client->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];

        $client->get(self::SERVER . '/metadata');

        $options = $client->streamRequests[0]['options'];
        $this->assertSame('tcp://proxy.example.test:3128', $options['proxy']);
        $this->assertTrue($options['request_fulluri']);
        $this->assertStringContainsString('Proxy-Authorization: Basic ' . base64_encode('proxyuser:proxypass'), $options['header']);
    }

    public function testAFailedRetryReportsTheFirstFailureAndIsNotSentOnTheFallback(): void
    {
        // (the server's store couldn't be loaded; the retry then ran out of the time left)
        FakeCurl::$queue = [[false, 0, 77], [false, 0, CURLE_OPERATION_TIMEDOUT]];
        $client = $this->seamed();

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertCount(2, FakeCurl::$requests);
        $this->assertSame([], $client->streamRequests, 'not sent on the fallback');
        $this->assertFalse($client->timedOut());
        $advice = $client->requestFailureAdvice('/metadata');
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $advice);
        $this->assertStringContainsString("REDCap's CA bundle (Control Center, CA certificates) was tried as well", $advice);
    }

    public function testAFallbackRetryThatFailsAgainStillReportsTheCertificate(): void
    {
        $client = $this->seamed();
        $client->curl = false;
        $client->streamResponses = [[false, [], self::CERTIFICATE_WARNINGS], [false, [], ['file_get_contents(): read timed out']]];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertCount(2, $client->streamRequests);
        $this->assertTrue($client->failedOnCertificate());
        $this->assertStringContainsString('was tried as well', $client->requestFailureAdvice('/metadata'));
    }

    public function testTheBundleLogLineLeavesOutTheSearchAUserTyped(): void
    {
        FakeCurl::$queue = [[false, 0, 60], ['{}', 200, 0]];

        $this->seamed()->get(self::SERVER . '/ValueSet/$expand?filter=private-search-text');

        $this->assertStringContainsString("was verified with REDCap's CA bundle", $this->logged());
        $this->assertStringNotContainsString('private-search-text', $this->logged());
    }

    public function testCoresProxyRuleNeedsAProxyToBeSet(): void
    {
        $client = $this->seamed();
        $client->proxyHost = '';
        $client->coreRule = static fn (string $url): bool => true;

        $client->get(self::SERVER . '/metadata');
        $this->assertSame('', FakeCurl::last()[CURLOPT_PROXY]);

        $client->curl = false;
        $client->streamResponses = [['{}', ['HTTP/1.1 200 OK'], []]];
        $client->get(self::SERVER . '/metadata');
        $this->assertArrayNotHasKey('proxy', $client->streamRequests[0]['options'], 'the fallback');
        $this->assertArrayNotHasKey('request_fulluri', $client->streamRequests[0]['options']);
    }

    /** The warnings PHP 8.3's stream wrapper gives when openssl.cafile names a missing file. */
    private const CA_FILE_WARNINGS = [
        "failed loading cafile stream: `/etc/ssl/missing.pem'",
        'file_get_contents(): Failed to enable crypto',
    ];

    public function testTheFallbackRetriesWithRedcapsBundleWhenPhpsCaFileCantBeLoaded(): void
    {
        $client = $this->seamed();
        $client->curl = false;
        $client->streamResponses = [[false, [], self::CA_FILE_WARNINGS], ['{}', ['HTTP/1.1 200 OK'], []]];

        $this->assertSame('{}', $client->get(self::SERVER . '/metadata'));
        $this->assertSame(self::BUNDLE, $client->streamRequests[1]['ssl']['cafile']);
    }

    public function testAFallbackCaFileFailureIsReportedAsThisServersSetup(): void
    {
        $client = $this->seamed(10, false, false, null);
        $client->curl = false;
        $client->streamResponses = [[false, [], self::CA_FILE_WARNINGS]];

        $this->assertFalse($client->get(self::SERVER . '/metadata'));
        $this->assertCount(1, $client->streamRequests);
        $this->assertStringContainsString("PHP's CA bundle on the REDCap server could not be loaded", $client->requestFailureAdvice('/metadata'));
        $this->assertTrue($client->failureNeedsAdmin());
    }

    public function testIsCaFileWarning(): void
    {
        $this->assertTrue(FhirHttpClient::isCaFileWarning(self::CA_FILE_WARNINGS));
        $this->assertTrue(FhirHttpClient::isCaFileWarning(["no valid certs found cafile stream: `/etc/ssl/empty.pem'"]));
        $this->assertFalse(FhirHttpClient::isCaFileWarning(self::CERTIFICATE_WARNINGS));
    }

    public function testARetryThatFindsTheCertificateUntrustedIsReportedWhenPhpsStoreCouldntBeLoaded(): void
    {
        FakeCurl::$queue = [[false, 0, 77], [false, 0, 60]];
        $client = $this->seamed();

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertTrue($client->failedOnCertificate());
        $this->assertStringNotContainsString("PHP's CA bundle on the REDCap server could not be loaded", $client->requestFailureAdvice('/metadata'));
    }

    public function testARetryThatGotPastTheCertificateIsWhatIsReported(): void
    {
        // (verified with REDCap's bundle, then redirected to a server whose certificate fails)
        FakeCurl::$queue = [[false, 0, 60], [false, 0, 60, 1]];
        $client = $this->seamed(10, true);

        $this->assertFalse($client->get(self::SERVER . '/metadata'));

        $this->assertCount(2, FakeCurl::$requests);
        $this->assertSame([], $client->streamRequests, 'not sent on the fallback');
        $this->assertTrue($client->failedOnCertificate());
        $this->assertStringContainsString('redirect', $client->requestFailureAdvice('/metadata'));
    }
}
