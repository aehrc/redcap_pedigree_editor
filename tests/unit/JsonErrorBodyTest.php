<?php

namespace AEHRC\PedigreeEditorExternalModule\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../JsonErrorBody.php';

/**
 * The endpoints' JSON error bodies escape HTML-significant characters, since
 * their descriptions can echo request parameters (Psalm 7's TaintedHtml /
 * TaintedTextWithQuotes findings on the error responses).
 */
class JsonErrorBodyTest extends TestCase
{
    public function testHtmlSignificantCharactersAreEscaped(): void
    {
        $body = \AEHRC\PedigreeEditorExternalModule\json_error_body([
            'error' => 'Invalid Request',
            'error_description' => "Params = <script>alert(\"x\" & 'y')</script>",
        ]);
        foreach (['<', '>', '&', "'"] as $raw) {
            $this->assertStringNotContainsString($raw, $body, "$raw left unescaped");
        }
        // (a double quote only as JSON's own string delimiters, never inside the description)
        $this->assertStringNotContainsString('\\"', $body);
        $this->assertStringContainsString('\\u003Cscript\\u003E', $body);
        $this->assertStringContainsString('\\u0022x\\u0022', $body);
        $this->assertStringContainsString('\\u0026', $body);
        $this->assertStringContainsString('\\u0027y\\u0027', $body);
    }

    public function testInvalidUtf8IsReplacedNotAnEmptyBody(): void
    {
        $body = \AEHRC\PedigreeEditorExternalModule\json_error_body(['error' => 'Invalid Request', 'error_description' => "type \xFF"]);
        $this->assertNotSame('', $body);
        $this->assertSame('Invalid Request', json_decode($body, true)['error']);
        $this->assertSame("type \u{FFFD}", json_decode($body, true)['error_description']);
    }

    public function testSuccessBodiesAreEscapedTheSameWay(): void
    {
        $body = \AEHRC\PedigreeEditorExternalModule\json_for_response([['name' => '<img src=x onerror="y">']]);
        $this->assertStringNotContainsString('<img', $body);
        $this->assertSame([['name' => '<img src=x onerror="y">']], json_decode($body, true));
    }

    public function testTheBodyIsStillTheSameJson(): void
    {
        $data = ['error' => 'Invalid Request', 'error_description' => 'a/b <c> "d"'];
        $this->assertSame($data, json_decode(\AEHRC\PedigreeEditorExternalModule\json_error_body($data), true));
    }

    // --- fhir_response_for_browser(): the FHIR server's response, passed on to the browser ---

    public function testAFhirResponseIsTheSameJsonWithMarkupEscaped(): void
    {
        $from = '{"resourceType":"ValueSet","expansion":{"contains":[{"display":"<img src=x onerror=alert(1)> & \'q\' \\\\<"}]},"meta":{},"tags":[]}';

        $body = \AEHRC\PedigreeEditorExternalModule\fhir_response_for_browser($from);

        $this->assertNotNull($body);
        $this->assertStringNotContainsString('<', $body);
        $this->assertStringNotContainsString('>', $body);
        $this->assertStringNotContainsString('&', $body);
        $this->assertStringNotContainsString("'", $body);
        $this->assertEquals(json_decode($from), json_decode($body), 'the same JSON once decoded');
    }

    public function testAFhirResponseKeepsItsNumbersAsTheServerWroteThem(): void
    {
        $from = '{"valueDecimal":2.50,"one":1.0,"big":12345678901234567890}';

        $this->assertSame($from, \AEHRC\PedigreeEditorExternalModule\fhir_response_for_browser($from));
    }

    public function testAFhirResponseThatIsNotJsonIsNotPassedOn(): void
    {
        foreach (['<html><script>alert(1)</script></html>', '', '{"a":', 'ok'] as $notJson) {
            $this->assertNull(\AEHRC\PedigreeEditorExternalModule\fhir_response_for_browser($notJson), $notJson);
        }
        $this->assertSame('null', \AEHRC\PedigreeEditorExternalModule\fhir_response_for_browser('null'));
        $latin1 = \AEHRC\PedigreeEditorExternalModule\fhir_response_for_browser("{\"display\":\"caf\xE9\"}");
        $this->assertNotNull($latin1, 'a stray Latin-1 byte, as before');
        $this->assertTrue(mb_check_encoding((string) $latin1, 'UTF-8'), 'but replaced, not passed on');
    }
}
