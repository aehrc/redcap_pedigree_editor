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
     * carried: a result, or a refusal other than 401 (a 403, or a 404 for an unknown code, came
     * after the token was checked). A timeout, a connection or certificate failure, a 5xx, or no
     * lookup at all (null) shows nothing.
     *
     * @param string|false|null $result
     */
    public static function wasAccepted($result, ?int $status): bool
    {
        return is_string($result) || ($result === false && $status !== null && $status >= 400 && $status < 500 && $status !== 401);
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
