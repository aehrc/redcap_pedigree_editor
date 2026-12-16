<?php

declare(strict_types=1);

namespace AEHRC\PedigreeEditorExternalModule\Psalm;

use Psalm\Plugin\EventHandler\Event\AddRemoveCallTaintsEvent;
use Psalm\Plugin\EventHandler\RemoveCallTaintsInterface;
use Psalm\Type\TaintKind;

/**
 * CI's Psalm only (export-ignored, so not in the release zip): the taints a few of the module's
 * own functions remove, which Psalm can't see for itself. This used to be @psalm-taint-escape on
 * each function, but REDCap's External Module scan reports every such annotation as an error
 * (ExternalModules.Misc.PsalmAttribute), and the scan judges the code without this plugin.
 *
 * Each entry is a claim, not something Psalm can check:
 * - html, for fhir_response_for_browser(): a FHIR server's JSON passed on with < > & ' escaped as
 *   \u003C and the like, re-checked to be JSON, so no markup can come from it. (Psalm sees the
 *   JSON_HEX_TAG | JSON_HEX_AMP flags of json_error_body() remove html by itself.)
 * - has_quotes, for both: about where the output goes, not what it holds. Any JSON has " in its
 *   syntax (which is why Psalm keeps this taint for every json_encode()), and
 *   fhir_response_for_browser() passes on the server's " as they are. It's safe because each of
 *   these is only ever echoed as the whole body of an application/json response, never put
 *   inside an HTML attribute or other quoted context. Using either in such a context would need
 *   escaping that this plugin hides from Psalm.
 *
 * Only these two: without them Psalm reports TaintedTextWithQuotes where json_error_body() is
 * echoed (PedigreeInstrumentService.php, TerminologyService.php) and TaintedHtml /
 * TaintedTextWithQuotes where the FHIR proxy echoes its body. json_for_response() needs no entry
 * (Psalm sees its JSON_HEX_* flags), and nor does FhirAuthToken::bearerToken(): Psalm 7.29 sees its
 * preg_match() check remove the header taint by itself, and reports the token's two header sinks
 * if the check is taken out (checked 2026-12-16).
 * Keep the list exact: a function added here is one Psalm stops checking that way.
 */
final class ExplicitTaintEscapes implements RemoveCallTaintsInterface
{
    /** What each function's return value can't carry, keyed by Psalm's function id (lower case). */
    private const ESCAPES = [
        'aehrc\\pedigreeeditorexternalmodule\\json_error_body' => TaintKind::INPUT_HAS_QUOTES,
        'aehrc\\pedigreeeditorexternalmodule\\fhir_response_for_browser' => TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES,
    ];

    public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
    {
        // null: what the call returns, as @psalm-taint-escape did (not what goes into it)
        if ($event->getArgumentOffset() !== null) {
            return 0;
        }
        return self::ESCAPES[strtolower(ltrim($event->getFunctionId(), '\\'))] ?? 0;
    }
}
