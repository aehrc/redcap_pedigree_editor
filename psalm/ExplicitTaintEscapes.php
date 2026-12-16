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
 * Each entry is a claim about what the function guarantees; its docblock says why it holds:
 * - json_error_body(): JSON for the module's application/json error responses, with
 *   JSON_HEX_APOS | JSON_HEX_QUOT, so no ' or " from the data. (Psalm sees the
 *   JSON_HEX_TAG | JSON_HEX_AMP flags remove the html taint itself.)
 * - fhir_response_for_browser(): a FHIR server's JSON passed on with < > & ' escaped as \u003C
 *   and the like, re-checked to be JSON.
 *
 * Only these two: without them Psalm reports TaintedTextWithQuotes where json_error_body() is
 * echoed (PedigreeInstrumentService.php, TerminologyService.php) and TaintedHtml /
 * TaintedTextWithQuotes where the FHIR proxy echoes its body. json_for_response() and
 * FhirAuthToken::bearerToken() needed no entry (checked 2026-12-16: Psalm reports nothing without one).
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
