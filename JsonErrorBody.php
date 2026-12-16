<?php

namespace AEHRC\PedigreeEditorExternalModule;

/**
 * JSON for the module's endpoints (TerminologyService.php, PedigreeInstrumentService.php, and the
 * module's FHIR proxy). An error description can echo request parameters, and other bodies carry
 * values people typed, so besides being JSON, HTML-significant characters (< > & ' ") are escaped
 * as \u003C-style sequences - the same JSON once decoded, and safe even if a browser renders the
 * body as HTML. Invalid UTF-8 is replaced rather than failing the encoding.
 *
 * The flags are literal in each call so Psalm can see JSON_HEX_TAG | JSON_HEX_AMP remove the html
 * taint itself. It doesn't model the quote flags; where that matters, CI's Psalm plugin
 * (psalm/ExplicitTaintEscapes.php) says what these functions escape, not an annotation here, which
 * REDCap's module scan would reject.
 *
 * @param mixed $body
 * @throws \JsonException
 */
function json_for_response($body): string
{
    return json_encode(
        $body,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
}

/**
 * The JSON body of an endpoint's error response: as json_for_response, pretty-printed, and never
 * throwing (an error response is already being sent).
 *
 * @param array<string, mixed> $body
 */
function json_error_body(array $body): string
{
    return (string) json_encode(
        $body,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    );
}

/**
 * A response body from the FHIR server, made safe to send on to the browser, or null if it isn't
 * JSON. The text is passed on as the server sent it (numbers keep their precision: 2.50 stays
 * 2.50), except that < > & and ' become \u003C-style escapes. In valid JSON those characters can
 * only be inside strings, where the escape decodes to the same character, so the editor gets the
 * same JSON, but nothing in it can run as script even if a browser renders it as HTML. Invalid
 * UTF-8 is replaced.
 *
 */
function fhir_response_for_browser(string $body): ?string
{
    $decoded = json_decode($body, false, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
        return null;
    }
    // (a stray non-UTF-8 byte, accepted above, is replaced rather than passed on)
    return strtr(mb_convert_encoding($body, 'UTF-8', 'UTF-8'), ['<' => '\u003C', '>' => '\u003E', '&' => '\u0026', "'" => '\u0027']);
}
