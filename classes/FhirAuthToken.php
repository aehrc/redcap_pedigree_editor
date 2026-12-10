<?php

namespace AEHRC\PedigreeEditorExternalModule;

/**
 * The FHIR terminology server's client-credentials token, checked before it goes into the
 * "Authorization: Bearer" header of every request (same check as the FHIR ontology modules'
 * FhirRequestPolicy::bearerToken).
 */
class FhirAuthToken
{
    /**
     * Whether a lookup's answer shows the Ontology Server accepted the client-credentials token it
     * carried: a result, or a refusal that comes after the token was checked (a 403, a 404 for an
     * unknown code, a 400 or 422 for a bad request). Not a 401, nor a proxy's 407 or a gateway's
     * 408 or 429, which can come before any token check; a timeout, a connection or certificate
     * failure, a 5xx, or no lookup at all (null) shows nothing either.
     *
     * @param string|false|null $result
     */
    public static function wasAccepted($result, ?int $status): bool
    {
        return is_string($result) || ($result === false && $status !== null && $status >= 400 && $status < 500
            && !in_array($status, [401, 407, 408, 429], true));
    }

    /**
     * The access token a token endpoint returned, if it can be sent in an Authorization header,
     * else null: printable ASCII with no spaces or control characters, so above all no CR/LF to
     * inject headers into every FHIR request. (Looser than RFC 6750's b64token on purpose: real
     * servers issue tokens with ! # | and the like, which can't inject anything. \z, not $: $
     * also matches before a trailing newline.)
     *
     * @param mixed $value
     * @psalm-taint-escape header
     */
    public static function bearerToken($value): ?string
    {
        // (a JSON-number token - unusual, but it worked before this check - is its digits)
        if (is_int($value)) {
            $value = (string) $value;
        }
        return (is_string($value) && preg_match('/^[\x21-\x7E]+\z/', $value) === 1) ? $value : null;
    }
}
