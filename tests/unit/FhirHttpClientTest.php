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
    /** @var list<array{url: string, options: array<string, mixed>}> */
    public array $streamRequests = [];

    /** @var array{0: string|false, 1: list<string>} */
    public array $streamResponse = [false, []];

    public bool $curl = false;

    #[\Override]
    protected function curlAvailable(): bool
    {
        return $this->curl;
    }

    #[\Override]
    protected function streamRequest(string $fullUrl, array $httpOptions): array
    {
        $this->streamRequests[] = ['url' => $fullUrl, 'options' => $httpOptions];
        return $this->streamResponse;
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
        $this->assertStringContainsString('not following a redirect from https://ts.example.test/fhir/ValueSet/$expand?url=x'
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
            . ' redirects to (the better fix), or tick "' . FhirHttpClient::FOLLOW_SETTING_NAME . '"', $client->refusedRedirectAdvice());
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
        $this->assertSame('', $client->refusedRedirectAdvice());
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
        $this->assertSame(CURL_REDIR_POST_ALL, $options[CURLOPT_POSTREDIR]);
        $this->assertSame('POST', $options[CURLOPT_CUSTOMREQUEST]);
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
        $this->assertStringContainsString("redirects could not be followed to the end", $client->refusedRedirectAdvice('/metadata'));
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
        $this->assertArrayNotHasKey(CURLOPT_PROXY, FakeCurl::last());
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
        $this->assertStringContainsString('could not be followed to the end', $client->refusedRedirectAdvice('/metadata'));
    }

    public function testTheFallbackRefusesARedirectEvenWhenTheSettingIsTicked(): void
    {
        $client = new FallbackFhirHttpClient(10, true);
        $client->streamResponse = ['', ['HTTP/1.1 301 Moved Permanently', 'Location: /r4/metadata?x=1']];

        $this->assertFalse($client->get('http://ts.example.test/fhir/metadata'));
        $this->assertSame('http://ts.example.test/r4/metadata?x=1', $client->lastRefusedRedirect(), 'resolved against the request');
        $this->assertStringContainsString('never follows redirects', $this->logged());
        $advice = $client->refusedRedirectAdvice('/metadata');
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
            . FhirHttpClient::FOLLOW_SETTING_NAME . '"', $client->refusedRedirectAdvice('/metadata'));
    }

    public function testTheAdviceOnlyTrimsTheProbesOwnPath(): void
    {
        FakeCurl::$httpCode = 301;
        FakeCurl::$redirectUrl = 'https://ts.example.test/r4';
        $client = new FhirHttpClient(10, false);
        $client->get('http://ts.example.test/fhir/metadata');

        $this->assertStringContainsString("to 'https://ts.example.test/r4',", $client->refusedRedirectAdvice('/metadata'));
    }

    public function testTheAdviceEscapesTheTarget(): void
    {
        FakeCurl::$httpCode = 302;
        FakeCurl::$redirectUrl = 'https://elsewhere.test/"><script>alert(1)</script>';
        $client = new FhirHttpClient(10, false);
        $client->get(self::SERVER . '/metadata');

        $advice = $client->refusedRedirectAdvice('/metadata');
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

        $this->assertStringContainsString("to 'https://elsewhere.test/o'brien/fhir',", $client->refusedRedirectAdvice('/metadata'));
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
}
