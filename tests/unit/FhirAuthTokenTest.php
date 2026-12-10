<?php

namespace AEHRC\PedigreeEditorExternalModule\Tests;

use AEHRC\PedigreeEditorExternalModule\FhirAuthToken;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../classes/FhirAuthToken.php';

/** The terminology server's token goes into an Authorization header: what may go there. */
class FhirAuthTokenTest extends TestCase
{
    public function testBearerTokenAcceptsTokensThatCanGoInAHeader(): void
    {
        // (RFC 6750 b64tokens, and real-world ones outside it - e.g. Salesforce's contain !)
        foreach (['tok-1', 'abc.def.ghi', 'eyJhbGciOiJIUzI1NiJ9.e30.sig_-~+/', 'YWJj==', 'A',
                  '00Dxx0000001gPL!AQ4AQFO.x', 'tok;x=1', 'a#b|c^d'] as $token) {
            $this->assertSame($token, FhirAuthToken::bearerToken($token), $token);
        }
    }

    public function testBearerTokenRefusesAnythingThatCouldInjectAHeader(): void
    {
        foreach (["tok\r\nX-Injected: 1", "tok\n", "tok\r", "tok\t1", 'tok with space', "tok\x7f", "t\u{00F6}k", '', null, 4.2, true, ['tok']] as $value) {
            $this->assertNull(FhirAuthToken::bearerToken($value), var_export($value, true));
        }
    }

    public function testBearerTokenAcceptsAJsonNumberTokenAsItsDigits(): void
    {
        $this->assertSame('123456789', FhirAuthToken::bearerToken(123456789));
    }

    public function testWasAcceptedOnlyWhenTheServerAnsweredAfterCheckingTheToken(): void
    {
        $this->assertTrue(FhirAuthToken::wasAccepted('{}', null));
        $this->assertTrue(FhirAuthToken::wasAccepted(false, 403));
        $this->assertTrue(FhirAuthToken::wasAccepted(false, 404));
        $this->assertTrue(FhirAuthToken::wasAccepted(false, 400));
        $this->assertTrue(FhirAuthToken::wasAccepted(false, 499));
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 401));
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 407), "a proxy's");
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 408), "a gateway's");
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 429), "a gateway's");
        $this->assertTrue(FhirAuthToken::wasAccepted(false, 422));
        $this->assertFalse(FhirAuthToken::wasAccepted(false, null), 'a timeout or a connection failure');
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 500));
        $this->assertFalse(FhirAuthToken::wasAccepted(false, 399));
        $this->assertFalse(FhirAuthToken::wasAccepted(null, 404), 'the new token could not be fetched');
    }
}
