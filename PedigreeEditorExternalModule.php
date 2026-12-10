<?php
/**
 * @file
 * Provides ExternalModule class for Pedigree Editor.
 */

namespace AEHRC\PedigreeEditorExternalModule;

use ExternalModules\AbstractExternalModule;

// Deployed modules aren't `composer install`-ed, so classes/ can't rely on
// the Composer autoloader (dev/test-only here, see composer.json) - require
// each class explicitly.
require_once __DIR__ . '/JsonErrorBody.php';
require_once __DIR__ . '/classes/FhirUrls.php';
require_once __DIR__ . '/classes/FhirAuthToken.php';
require_once __DIR__ . '/classes/FhirHttpClient.php';
require_once __DIR__ . '/classes/PedigreeFieldTag.php';
require_once __DIR__ . '/classes/BranchingLogicTranslator.php';
require_once __DIR__ . '/classes/OntologyValueSetResolver.php';
require_once __DIR__ . '/classes/QuestionnaireDerivation.php';
require_once __DIR__ . '/classes/RedcapInstrumentReference.php';
require_once __DIR__ . '/classes/RedcapInstrumentSearch.php';
require_once __DIR__ . '/classes/RedcapInstrumentRowImporter.php';
require_once __DIR__ . '/classes/RedcapInstrumentLinkedRows.php';
require_once __DIR__ . '/classes/RedcapInstrumentRowsResponse.php';
require_once __DIR__ . '/classes/RedcapInstrumentGateway.php';
require_once __DIR__ . '/classes/RedcapDataEntryUrl.php';
require_once __DIR__ . '/classes/RedcapInstrumentEventChooser.php';
require_once __DIR__ . '/classes/PedigreeBundleReader.php';
require_once __DIR__ . '/classes/PedigreeRelationships.php';
require_once __DIR__ . '/classes/RelationshipTopologyPlan.php';
require_once __DIR__ . '/classes/RelationshipSettings.php';


/**
 * ExternalModule class for Pedigree Editor.
 */
class PedigreeEditorExternalModule extends AbstractExternalModule {

    /** The latest request's client (see fhirHttpClient()). */
    private ?FhirHttpClient $fhirHttp = null;

    /** Whether the latest getAuthToken() needed a client-credentials token and couldn't get one. */
    private bool $tokenFailed = false;

    /** Whether the latest getAuthToken()'s client-credentials token came from the session cache. */
    private bool $tokenFromCache = false;

    private const NEEDS_ADMIN = ' An administrator needs to check the Ontology Server settings in the Pedigree Editor module'
        . ' settings.';

    public function validateSettings($settings){
        $errors='';
        // (the timeout, the redirect and the TLS settings as submitted, not as stored)
        $http = new FhirHttpClient(self::fhirTimeoutFrom($settings['system_ontology_timeout'] ?? null),
            FhirHttpClient::isTicked($settings['system_follow_redirects'] ?? null),
            FhirHttpClient::isTicked($settings['system_skip_tls_verify'] ?? null));
        $metadataHeaders = [];
        $metadataErrors = '';
        $authType = $settings['authentication_type'];
        if ($authType === 'cc' && trim((string) ($settings['cc_token_endpoint'] ?? '')) === '') {
            $errors .= "The OAuth2 token endpoint is empty: enter the URL client credentials are exchanged at for a token\n";
        } elseif ($authType === 'cc') {
            $authEndpoint = trim((string) $settings['cc_token_endpoint']);
            $clientId = $settings['cc_client_id'];
            $clientSecret = $settings['cc_client_secret'];
            // get the access token
            $params = array('grant_type' => 'client_credentials');
            $headers = ['Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret)];

            try {
                $response = $http->post((string) $authEndpoint, $params, 'application/x-www-form-urlencoded', $headers);

                if ($response === false) {
                    $errors .= "Failed to get Authentication Token for fhir server at '" . FhirHttpClient::forDialog($authEndpoint) . "'"
                        . $http->requestFailureAdvice() . "\n";
                } else {
                    // a false or unparseable response decodes to null, and
                    // array_key_exists(null) is a fatal TypeError on PHP 8
                    $responseJson = is_string($response) ? json_decode($response, true) : null;
                    if (!is_array($responseJson) || !array_key_exists('access_token', $responseJson)) {
                        $errors .= "Failed to get Authentication Token for fhir server at '" . FhirHttpClient::forDialog($authEndpoint) . "' - no access_token in the response: " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT), 0, 500) . "\n";
                    } elseif (FhirAuthToken::bearerToken($responseJson['access_token']) === null) {
                        $errors .= "The Authentication Token from '" . FhirHttpClient::forDialog($authEndpoint) . "' can't be sent in a header (it must be printable ASCII text with no spaces)\n";
                    } else {
                        // (the metadata probe goes with the token, as lookups do: a server may refuse it without)
                        $metadataHeaders[] = 'Authorization: Bearer ' . FhirAuthToken::bearerToken($responseJson['access_token']);
                    }
                }
            } catch (\Exception $e) {
                $errors .= "Failed to get Authentication Token for fhir server at '" . FhirHttpClient::forDialog($authEndpoint) . "' got exception: " . FhirHttpClient::forDialog($e->getMessage()) . "\n";
            }
        }

        // (after the token, which goes with it)
        $systemOntologyServer = $settings['system_ontology_server'];
        if ($systemOntologyServer){
            $strlen = strlen($systemOntologyServer);
            if ('/' === $systemOntologyServer[$strlen - 1]){
                $systemOntologyServer = substr($systemOntologyServer, 0, $strlen - 1);
            }
            $metadata = $http->get($systemOntologyServer . '/metadata', $metadataHeaders);
            // (a 401/403 without the token that failed is the token error, already reported)
            $refusedForNoToken = $errors !== '' && $authType === 'cc' && in_array($http->refusedWithStatus(), [401, 403], true);
            if (($metadata === false || $metadata === '') && !$refusedForNoToken){
                $metadataErrors .= "Failed to get metadata for fhir server at '" . FhirHttpClient::forDialog($systemOntologyServer) . "'/metadata"
                    . $http->requestFailureAdvice('/metadata') . "\n";
            }
        }
        $errors = $metadataErrors . $errors;

        $keyNameLookup = [
            'disorder_system' => 'Disorder System',
            'disorder_valueset' => 'Disorder Valueset',
            'phenotype_system' => 'Phenotype System',
            'phenotype_valueset' => 'Phenotype Valueset',
            'gene_system' => 'Gene System',
            'gene_valueset' => 'Gene Valueset',
        ];
        $regexNameLookup = [
            'disorder_regex' => 'Disorder Regex',
            'phenotype_regex' => 'Phenotype Regex',
            'gene_regex' => 'Gene Regex',
        ];
        $systemDefTerminology = $settings['system_def_terminology'];
        if ($systemDefTerminology === 'CUSTOM'){
            // need to check something has been entered for terminology
            foreach($keyNameLookup as $setting => $name){
                if (!$settings['system_'.$setting]) {
                    $errors .= "Custom " . $name . " is required.\n";
                }
            }
            foreach($regexNameLookup as $setting => $name){
                if (!$settings['system_'.$setting]) {
                    $errors .= "Custom " . $name . " is required.\n";
                } else if (preg_match('/'.$settings['system_'.$setting].'/', '') === false){
                    $errors .= "Custom " . $name . " is not a valid regular expression.\n";
                }
            }
        }
        $projectDefTerminology = $settings['project_def_terminology'];
        if ($projectDefTerminology === 'CUSTOM'){
            // need to check something has been entered for terminology
            foreach($keyNameLookup as $setting => $name){
                if (!$settings['project_'.$setting]) {
                    $errors .= "Custom " . $name . " is required.\n";
                }
            }
            foreach($regexNameLookup as $setting => $name){
                if (!$settings['project_'.$setting]) {
                    $errors .= "Custom " . $name . " is required.\n";
                } else if (preg_match('/'.$settings['project_'.$setting].'/', '') === false){
                    $errors .= "Custom " . $name . " is not a valid regular expression.\n";
                }
            }
        }

        $pedigreeImportInstrument = $settings['project_pedigree_import_instrument'] ?? null;
        if ($pedigreeImportInstrument) {
            $projectId = $this->getProjectId();
            if ($projectId) {
                $isRepeating = RedcapInstrumentGateway::isRepeatingInstrument($projectId, $pedigreeImportInstrument);
                if ($isRepeating === false) {
                    $errors .= "The instrument selected for pedigree-instrument import (\"" . $pedigreeImportInstrument
                        . "\") is not configured as a repeating instrument. Enable repeating instruments for it "
                        . "(Project Setup > Enable optional modules > Repeating Instruments and Events) before selecting it here.\n";
                }
                // Link refs carry no event, so each arm may repeat the instrument in only one
                // event - otherwise one ref could mean a different row per event.
                $crowdedArms = RedcapInstrumentGateway::findArmsWithSeveralRepeatingEvents($projectId, $pedigreeImportInstrument) ?? [];
                foreach ($crowdedArms as $arm => $eventNames) {
                    $errors .= "The instrument selected for pedigree-instrument import (\"" . $pedigreeImportInstrument
                        . "\") repeats in more than one event of arm " . $arm . " (" . implode(', ', $eventNames) . "). "
                        . "Pedigree links can't say which event a row is in, so make it repeat in only one event per arm "
                        . "(Project Setup > Repeating Instruments and Events).\n";
                }
            }
        }

        $errors .= $this->validateRelationshipSettings($settings);

        if (($settings['project_pedigree_questionnaire_mode'] ?? null) === 'ADVANCED') {
            $advancedJson = $settings['project_pedigree_advanced_questionnaire'] ?? '';
            if (!$advancedJson) {
                $errors .= "Questionnaire mode is set to \"Advanced\" but no Questionnaire JSON has been supplied.\n";
            } else {
                $parsed = json_decode($advancedJson, true);
                if (!is_array($parsed)) {
                    $errors .= "The advanced Questionnaire setting is not valid JSON.\n";
                } elseif (($parsed['resourceType'] ?? null) !== 'Questionnaire') {
                    $errors .= "The advanced Questionnaire setting must be a FHIR Questionnaire (resourceType: \"Questionnaire\").\n";
                } else {
                    // open-pedigree 2.0.0 moved its extensions; old URLs would silently lose mappings.
                    foreach (FhirUrls::retiredUrlsInQuestionnaire($parsed) as $retired => $replacement) {
                        $errors .= "The advanced Questionnaire uses $retired, which is no longer read: use $replacement instead.\n";
                    }
                }
            }
        }

        return $errors;
    }

    function redcap_survey_page ( $project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $this->add_pedigree_to_form($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance, true);
    }


    function redcap_data_entry_form ($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance) {
        $this->add_pedigree_to_form($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance);
    }

    /**
     * Relationship topology sync (pedigree-editor-relationship-topology-sync
     * D1): after a save of the form holding the configured source @PEDIGREE
     * field, writes the pedigree's relationships into REDCap. Never lets a
     * failure reach the user's save - REDCap has already committed it.
     */
    function redcap_save_record($project_id, $record, $instrument, $event_id, $group_id = null, $survey_hash = null, $response_id = null, $repeat_instance = 1) {
        // First: it's cheap, and "Create in REDCap" may be asking about it already.
        if ($survey_hash === null) {
            $this->noteLinkedRowSaved((int) $project_id, (string) $record, (string) $instrument, (int) $event_id, $repeat_instance);
        }
        $messages = [];
        try {
            $this->syncRelationships((int) $project_id, (string) $record, (string) $instrument, (int) $event_id, $repeat_instance, $messages);
        } catch (\Throwable $e) {
            $messages[] = 'Relationships were not updated: ' . $e->getMessage();
        }
        if ($messages) {
            $this->logRelationships(implode(' ', $messages), $record);
        }
    }

    /** The module-log message noting a stored save of a linked-instrument row (pedigree-editor-create-row-save-confirmed). */
    const ROW_SAVED_MESSAGE = 'pedigree-row-saved';

    /** How long a row's save note is kept: only saves since a Create in REDCap window opened are asked about. */
    const ROW_SAVED_KEEP_SECONDS = 86400;

    /** Old notes are pruned on about one save in this many, not on every save. */
    const ROW_SAVED_PRUNE_EVERY = 20;

    /**
     * Notes a stored save of a row of the project's linked instrument in the module log - this
     * hook only runs once REDCap has stored the save - so "Create in REDCap" can ask whether
     * this user saved the new row ({@see wasRowSavedSince()}), whichever button saved it. Only
     * data-entry saves (the caller leaves out surveys). Old notes are pruned here now and then.
     * Never lets a failure reach the user's save.
     */
    private function noteLinkedRowSaved($projectId, $record, $instrument, $eventId, $repeatInstance)
    {
        try {
            $linked = $this->getPedigreeImportInstrument($projectId);
            if ($linked === null || $instrument !== $linked) {
                return;
            }
            $this->log(self::ROW_SAVED_MESSAGE, [
                'project_id' => $projectId,
                'record' => $record,
                'event_id' => $eventId,
                'instance' => (int) ($repeatInstance ?: 1),
            ]);
        } catch (\Throwable $e) {
            error_log('[redcap_pedigree_editor] Couldn\'t note a save of ' . $instrument . ': ' . self::describeFailure($e));
            return;
        }
        try {
            if (mt_rand(1, self::ROW_SAVED_PRUNE_EVERY) !== 1) {
                return;
            }
            // The cutoff by the database's clock, which stamps the log (now()), not PHP's.
            $result = $this->query('SELECT NOW() - INTERVAL ? SECOND', [self::ROW_SAVED_KEEP_SECONDS]);
            $row = $result ? $result->fetch_row() : null;
            if (!$row || !$row[0]) {
                return;
            }
            $this->removeLogs('message = ? and project_id = ? and timestamp < ?', [self::ROW_SAVED_MESSAGE, $projectId, $row[0]]);
        } catch (\Throwable $e) {
            error_log('[redcap_pedigree_editor] Couldn\'t prune old save notes: ' . self::describeFailure($e));
        }
    }

    /**
     * Where the module log is now, for "Create in REDCap" to ask later whether the new row was
     * saved since ({@see wasRowSavedSince()}): the latest log id, 0 if there's none. Log ids only
     * go up, so this needs no clock.
     */
    public function getRowSavedMarker($projectId)
    {
        $result = $this->queryLogs('select log_id where project_id = ? order by log_id desc limit 1', [(int) $projectId]);
        $row = $result ? $result->fetch_assoc() : null;
        return $row ? (int) $row['log_id'] : 0;
    }

    /**
     * Whether the current user stored a save of this row of the linked instrument after the
     * marker ({@see getRowSavedMarker()}). The user is the session's, never the request's.
     *
     * @param string $record The record, found by its name as stored (as the import finds it).
     */
    public function wasRowSavedSince($projectId, $record, $eventId, $instance, $marker)
    {
        $record = $this->findStoredRecordName($projectId, $record);
        if ($record === null) {
            return false;
        }
        $username = $this->getUser()->getUsername();
        $result = $this->queryLogs(
            'select log_id where message = ? and project_id = ? and record = ? and event_id = ? and instance = ?'
            . ' and username = ? and log_id > ? limit 1',
            [self::ROW_SAVED_MESSAGE, (int) $projectId, (string) $record, (int) $eventId, (int) $instance, $username, (int) $marker]
        );
        return (bool) ($result && $result->fetch_assoc());
    }

    function add_pedigree_to_form ($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance, $isSurvey = false) {

        // At one stage these things were going to be in the settings for the editor
        // maybe in the future they will be exposed.
        $hpoEditorPage = 'open-pedigree/localEditor.html?mode=HPO';
        $sctEditorPage = 'open-pedigree/localEditor.html?mode=SCT';
        $customEditorPage = 'open-pedigree/localEditor.html?mode=CUSTOM';
        $editorPageLocal = true;
        $hideTextOption = 'HIDE_TEXT';
        $showTextOption = 'SHOW_TEXT';
        $neverCompressOption = 'NEVER_COMPRESS';
        $compressLargeOption = 'COMPRESS_LARGE';
        $alwaysCompressOption = 'ALWAYS_COMPRESS';
        
        $hideText = $this->getSystemSetting('hide_text');
        $systemCompression = $this->getSystemSetting('system_compression');
        $projectCompression = $this->getProjectSetting('project_compression', $project_id);

        $compression = ($projectCompression) ?: $systemCompression;

        $systemDefTerminology = $this->getSystemSetting('system_def_terminology');
        $projectDefTerminology = $this->getProjectSetting('project_def_terminology', $project_id);
        $customTerminology = array();

        $defTerminology = (!$projectDefTerminology || $projectDefTerminology === 'SYSTEM') ? $systemDefTerminology
            : $projectDefTerminology;

        if (!$projectDefTerminology || $projectDefTerminology === 'SYSTEM'){
            if ($defTerminology === 'CUSTOM'){
                $customTerminology['disorderSystem'] = $this->getSystemSetting('system_disorder_system');
                $customTerminology['disorderValueset'] = $this->getSystemSetting('system_disorder_valueset');
                $customTerminology['disorderRegex'] = $this->getSystemSetting('system_disorder_regex');
                $customTerminology['phenotypeSystem'] = $this->getSystemSetting('system_phenotype_system');
                $customTerminology['phenotypeValueset'] = $this->getSystemSetting('system_phenotype_valueset');
                $customTerminology['phenotypeRegex'] = $this->getSystemSetting('system_phenotype_regex');
                $customTerminology['geneSystem'] = $this->getSystemSetting('system_gene_system');
                $customTerminology['geneValueset'] = $this->getSystemSetting('system_gene_valueset');
                $customTerminology['geneRegex'] = $this->getSystemSetting('system_gene_regex');
            }
        } else if ($projectDefTerminology === 'CUSTOM') {
            $customTerminology['disorderSystem'] = $this->getProjectSetting('project_disorder_system', $project_id);
            $customTerminology['disorderValueset'] = $this->getProjectSetting('project_disorder_valueset', $project_id);
            $customTerminology['disorderRegex'] = $this->getProjectSetting('project_disorder_regex', $project_id);
            $customTerminology['phenotypeSystem'] = $this->getProjectSetting('project_phenotype_system', $project_id);
            $customTerminology['phenotypeValueset'] = $this->getProjectSetting('project_phenotype_valueset', $project_id);
            $customTerminology['phenotypeRegex'] = $this->getProjectSetting('project_phenotype_regex', $project_id);
            $customTerminology['geneSystem'] = $this->getProjectSetting('project_gene_system', $project_id);
            $customTerminology['geneValueset'] = $this->getProjectSetting('project_gene_valueset', $project_id);
            $customTerminology['geneRegex'] = $this->getProjectSetting('project_gene_regex', $project_id);
        }



        // Get the data dictionary for the current instrument in array format
        try {
            $dd_array = \REDCap::getDataDictionary($project_id, 'array', false, null, $instrument);
        } catch (\Exception $e) {
            // error reading data dictionary
            return;
        }

        $fieldsOfInterest = array();
        
        foreach ($dd_array as $field_name=>$field_attributes)
        {
            if ($field_attributes['field_type'] === 'notes'){
                // Negative lookahead (?![A-Za-z0-9_]) stops this from matching
                // @PEDIGREE_FIELD (a distinct tag, for repeating-instrument
                // fields - see D3) or any other future @PEDIGREE_XXX tag.
                // Terminology mode is always the project/system default
                // (project_def_terminology/system_def_terminology) - a
                // per-field HPO/SCT override used to be supported here but
                // was removed as redundant with that project setting. For a
                // repeating-instrument-derived Questionnaire, a legend-mapped
                // field's terminology is pinned down per-field by whatever
                // ontology provider is bound to it (D5) regardless of this
                // setting anyway - the override was only ever meaningful for
                // the built-in default Questionnaire's hardcoded legend items.
                if (preg_match(
                    '/@PEDIGREE(?![A-Za-z0-9_])(=(HIDE_TEXT|SHOW_TEXT|NEVER_COMPRESS|COMPRESS_LARGE|ALWAYS_COMPRESS)(,(HIDE_TEXT|SHOW_TEXT|NEVER_COMPRESS|COMPRESS_LARGE|ALWAYS_COMPRESS))?)?/',
                    $field_attributes['field_annotation'], $matches) === 1){

                    $hide = $hideText;
                    $fCompress = $compression;
                    $option1 = $matches[2] ?? '';
                    $option2 = $matches[4] ?? '';
                    if ($option1 === $hideTextOption || $option2 === $hideTextOption){
                        $hide = true;
                    }
                    if ($option1 === $showTextOption || $option2 === $showTextOption){
                        $hide = false;
                    }
                    if ($option1 === $neverCompressOption || $option2 === $neverCompressOption){
                        $fCompress = 'never';
                    }
                    if ($option1 === $compressLargeOption || $option2 === $compressLargeOption){
                        $fCompress = 'large';
                    }
                    if ($option1 === $alwaysCompressOption || $option2 === $alwaysCompressOption){
                        $fCompress = 'always';
                    }

                    $row = array();
                    $row['field'] = $field_name;
                    $row['label'] = $field_attributes['field_label'];
                    $row['mode'] = $defTerminology;
                    $row['hideText'] = $hide;
                    $row['compress'] = $fCompress;
                    $fieldsOfInterest[] = $row;
                }
            }
        }


        if (empty($fieldsOfInterest)) {
            return;
        }
        

        // useApiEndpoint=false (routes through ExternalModules/index.php, not api/?type=module):
        // the api/ endpoint's dispatcher doesn't support GET at all ("requested method is
        // not implemented") and unconditionally requires a redcap_csrf_token for POST
        // regardless of no-auth-pages status - confirmed live. TerminologyService.php is
        // GET-only (see its own doc comment), so it needs the same routing already used for
        // PedigreeInstrumentService.php.
        $ontologyServer = urlencode($this->getUrl('TerminologyService.php', false, false));

        $systemFormat = $this->getSystemSetting('system_format');
        $projectFormat = $this->getProjectSetting('project_format', $project_id);
        $format = ($projectFormat) ?: $systemFormat;

        $systemAllowEdit = $this->getSystemSetting('system_allow_edit');
        $projectAllowEdit = $this->getProjectSetting('project_allow_edit', $project_id);
        $allowEdit = ($projectAllowEdit) ?: $systemAllowEdit;

        $hpoEditorPage = $hpoEditorPage . '&format=' . $format;
        $sctEditorPage = $sctEditorPage . '&format=' . $format;
        $customEditorPage = $customEditorPage . '&format=' . $format;

        if ($ontologyServer){
            $hpoEditorPage = $hpoEditorPage . '&redcapTerminolgyUrl=' . $ontologyServer;
            $sctEditorPage = $sctEditorPage . '&redcapTerminolgyUrl=' . $ontologyServer;
            $customEditorPage = $customEditorPage . '&redcapTerminolgyUrl=' . $ontologyServer;
        }
        if ($customTerminology){
            foreach ($customTerminology as $key=>$val){
                $customEditorPage = $customEditorPage . '&'.$key .'=' . urlencode($val);
            }
        }

        // isPedigreeImportConfigured() (an import instrument is set) and mode === 'ADVANCED'
        // are independent settings - an admin can select "Advanced" and supply a custom
        // Questionnaire without configuring (or while clearing) the import instrument, since
        // they only want a custom form, not record-linking. getPedigreeDerivedQuestionnaire()
        // already returns the advanced Questionnaire regardless of whether an instrument is
        // configured, so pedigreeQuestionnaireUrl must be sent whenever either is true -
        // gating it on isPedigreeImportConfigured() alone silently dropped the admin's custom
        // Questionnaire (falling back to open-pedigree's built-in default) whenever only mode
        // was set to ADVANCED.
        $pedigreeImportConfigured = $this->isPedigreeImportConfigured($project_id);
        $pedigreeQuestionnaireConfigured = $pedigreeImportConfigured || $this->getPedigreeQuestionnaireMode($project_id) === 'ADVANCED';
        if ($pedigreeQuestionnaireConfigured) {
            // useApiEndpoint=false (routes through ExternalModules/index.php, not api/?type=module):
            // open-pedigree's questionnaireUrl option fetches via a plain GET, and the api/
            // endpoint's dispatcher only accepts POST for module passthrough requests.
            // No CSRF token needed here: PedigreeInstrumentService.php is GET-only
            // (every action it supports only reads data), and REDCap only requires
            // redcap_csrf_token for POST requests to module pages - a token embedded
            // in this URL would otherwise end up in server access logs and browser
            // history.
            $pedigreeServiceUrl = $this->getUrl('PedigreeInstrumentService.php', false, false);
            $pedigreeImportParams = '&pedigreeQuestionnaireUrl=' . urlencode($pedigreeServiceUrl . '&type=questionnaire');
            // Search/link/import (RedcapInstrumentPatientProvider) genuinely needs a configured
            // instrument to search/import from - unlike the Questionnaire URL above, this is not
            // meaningful in ADVANCED mode alone.
            //
            // Never on survey pages: the endpoint needs an authenticated REDCap session, which
            // a survey respondent doesn't have, and the record name passed below is an internal
            // ID REDCap otherwise keeps from respondents (it would land in the popup URL,
            // browser history and access logs).
            if ($pedigreeImportConfigured && !$isSurvey) {
                $pedigreeImportParams .= '&pedigreeImportEndpoint=' . urlencode($pedigreeServiceUrl);
                // Evaluated here, from REDCap's own $record for this page, rather than via
                // a separate AJAX check taking a client-supplied record name. Fresh each time
                // the editor is opened from the form (REDCap reloads the form on every save);
                // an editor window left open across a save keeps the value it opened with.
                // It only gates UI (RedcapInstrumentPatientProvider's link/edit/create
                // actions) - nothing server-side writes on the strength of it.
                $storedRecord = $this->findStoredRecordName($project_id, $record);
                $pedigreeImportParams .= '&pedigreeRecordExists=' . ($storedRecord !== null ? '1' : '0');
                // The link picker/import only use this record's rows (see searchPedigreeInstrumentRows()).
                // The stored spelling, not $record as typed in the URL: the data table matches
                // record names case-insensitively, but link refs are compared exactly, so a
                // form opened as id=abc for record "ABC" must still agree with its own rows.
                $pedigreeImportParams .= '&pedigreeRecord=' . urlencode($storedRecord ?? (string) $record);
                // The form's event: search/import pick the instrument's event in its arm from it,
                // exactly as the edit URL below does (resolvePedigreeInstrumentEvent()).
                $formEventId = $event_id !== null ? (int) $event_id : null;
                if ($formEventId !== null) {
                    $pedigreeImportParams .= '&pedigreeEvent=' . $formEventId;
                }
                // "Edit in REDCap" opens this row's native data-entry form; the client adds
                // &instance=. Only for a saved record (the guard refuses the action otherwise),
                // and only if the instrument repeats in exactly one event of this arm.
                if ($storedRecord !== null) {
                    $instrumentEventId = $this->resolvePedigreeInstrumentEvent($project_id, $formEventId)['eventId'];
                    if ($instrumentEventId !== null) {
                        $editUrl = RedcapDataEntryUrl::build(
                            APP_PATH_WEBROOT,
                            (int) $project_id,
                            $this->getPedigreeImportInstrument($project_id),
                            $storedRecord,
                            $instrumentEventId
                        );
                        $pedigreeImportParams .= '&pedigreeEditUrl=' . urlencode($editUrl);
                    }
                }
            }
            $hpoEditorPage = $hpoEditorPage . $pedigreeImportParams;
            $sctEditorPage = $sctEditorPage . $pedigreeImportParams;
            $customEditorPage = $customEditorPage . $pedigreeImportParams;
        }

        // the local url build wants to put a '?' on the end which breaks paramaters, so add one to soak the extra
        $hpoEditorPage = $hpoEditorPage . '&broken=redcap';
        $sctEditorPage = $sctEditorPage . '&broken=redcap';
        $customEditorPage = $customEditorPage . '&broken=redcap';

        $fieldsOfInterestJson = json_encode($fieldsOfInterest);
        if ($editorPageLocal){
            $hpoEditorUrl = $this->getLocalUrl($hpoEditorPage);
            $sctEditorUrl = $this->getLocalUrl($sctEditorPage);
            $customEditorUrl = $this->getLocalUrl($customEditorPage);
        }
        else {
            $hpoEditorUrl = $hpoEditorPage;
            $sctEditorUrl = $sctEditorPage;
            $customEditorUrl = $customEditorPage;
        }
        
        // Config previously PHP-interpolated into an inline script tag's body is
        // now passed as data-* attributes read by js/pedigree-editor-config.js (see
        // pedigree-editor-inline-js-extraction) - each value HTML-attribute-escaped,
        // not JS-string-escaped, since the browser decodes the attribute before
        // js/pedigree-editor-config.js ever sees the raw string.
        $configDataAttrs = [
            'data-fields-of-interest' => $fieldsOfInterestJson,
            'data-hpo-editor-page' => $hpoEditorUrl,
            'data-sct-editor-page' => $sctEditorUrl,
            'data-custom-editor-page' => $customEditorUrl,
            'data-format' => $format,
            'data-allow-edit' => $allowEdit,
        ];
        $configDataAttrsHtml = '';
        foreach ($configDataAttrs as $attrName => $attrValue) {
            // $format/$allowEdit can be null when neither the project nor system
            // setting is configured - htmlspecialchars(null) is deprecated on PHP 8.1+.
            $configDataAttrsHtml .= ' ' . $attrName . '="' . htmlspecialchars((string)$attrValue, ENT_QUOTES) . '"';
        }
        $configScriptSrc = htmlspecialchars($this->getUrl('js/pedigree-editor-config.js'), ENT_QUOTES);

        $dialog = <<<EOD

<script src="{$configScriptSrc}"{$configDataAttrsHtml}></script>

<template id="__pedigree_empty_svg">
<svg  version="1.1" xmlns="http://www.w3.org/2000/svg" style="overflow: hidden; position: relative; top: -0.78125px;" viewBox="-30 134 180 180" width="auto" height="200" xmlns:xlink="http://www.w3.org/1999/xlink" preserveAspectRatio="xMinYMin">
  <defs style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);">
    <linearGradient id="grad1" x1="0" y1="1" x2="1" y2="0" gradientTransform="matrix(1,0,0,1,0,0)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);">
      <stop offset="0%" stop-color="#ffffff" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
      <stop offset="100%" stop-color="#b8b8b8" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
    </linearGradient>
  </defs>
  <rect style="opacity:0.3;fill:#808080;fill-opacity:1;stroke:none;stroke-width:2.01989603" transform="rotate(45)" ry="0" rx="0" height="41.896275" width="41.896275" y="130.93452" x="214.61206" />
  <rect style="opacity:1;fill:url(#grad1);fill-opacity:1;stroke:#333333;stroke-width:3.70329618" transform="rotate(45)" ry="0" rx="0" height="45.249874" width="45.249874" y="127.24451" x="210.91718" />
  <path style="opacity:1;fill:#595959;stroke:none;stroke-width:0.67330515" d="m 26.896757,301.03298 c 0,0 -5.596984,5.5955 -5.596984,5.5955 0,0 2.017491,2.01749 2.017491,2.01749 0,0 5.595503,-5.59624 5.595799,-5.59624 -2.96e-4,0 1.513563,1.51311 1.513563,1.51311 0,0 1.83974,-6.86643 1.83974,-6.86643 0,0 -6.866434,1.83974 -6.866434,1.83974 0,0 1.496825,1.49683 1.496825,1.49645 0,3.8e-4 0,3.8e-4 0,3.8e-4" />
  <text style="font-style:normal;font-weight:normal;font-size:40px;line-height:1.25;font-family:sans-serif;letter-spacing:0px;word-spacing:0px;fill:#000000;fill-opacity:1;stroke:none" x="143.82912" y="175.18643">
    <tspan x="60.762714" y="175.18643" style="text-align:center;text-anchor:middle">Create</tspan>
    <tspan x="60.762714" y="225.18643" style="text-align:center;text-anchor:middle">Diagram</tspan>
  </text>
</svg>
</template>

<template id="__pedigree_with_data_svg">
<svg  version="1.1"  xmlns="http://www.w3.org/2000/svg"  style="overflow: hidden; position: relative; top: -0.78125px;" viewBox="-174 -90 468 452" width="auto" height="auto" xmlns:xlink="http://www.w3.org/1999/xlink" preserveAspectRatio="xMinYMin">
  <defs style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);">
    <linearGradient id="grad1" x1="0" y1="1" x2="1" y2="0" gradientTransform="matrix(1,0,0,1,0,0)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);">
      <stop offset="0%" stop-color="#ffffff" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
      <stop offset="100%" stop-color="#b8b8b8" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
    </linearGradient>
    <linearGradient id="grad2" x1="0" y1="0" x2="1" y2="0" gradientTransform="matrix(1,0,0,1,0,0)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);">
      <stop offset="0%" stop-color="#ffffff" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
      <stop offset="100%" stop-color="#b8b8b8" stop-opacity="1" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></stop>
    </linearGradient>
  </defs>
  <path fill="none" stroke="#333333" d="M60,0L60,128" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></path>
  <path fill="none" stroke="#333333" d="M60,128L60,128" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></path>
  <path fill="none" stroke="#333333" d="M60,128L60,272" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></path>
  <path fill="none" stroke="#333333" d="M-84,0L60,0" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></path>
  <path fill="none" stroke="#333333" d="M60,0L204,0" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></path>
  <rect x="28.88730" y="240.88730" width="62.22539" height="62.22539" rx="0" ry="0" fill="#808080" stroke="none" opacity="0.3" fill-opacity="1" stroke-width="3" transform="matrix(0.7071,0.7071,-0.7071,0.7071,209.9066,41.4832)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 0.3; fill-opacity: 1;"></rect>
  <rect x="28.88730" y="240.88730" width="62.22539" height="62.22539" rx="0" ry="0" fill="url('#grad1')" stroke="#333333" opacity="1" fill-opacity="1" stroke-width="5.09259" transform="matrix(0.7637,0.7637,-0.7637,0.7637,221.8992,18.4598)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 1; fill-opacity: 1;"></rect>
  <path fill="#595959" stroke="none" d="M9.18280,25.3319C9.18280,25.3319,0.870100,33.6424,0.870100,33.6424C0.870100,33.6424,3.866500,36.6388,3.866500,36.6388C3.866500,36.6388,12.17700,28.3272,12.17744,28.3272C12.17700,28.3272,14.42540,30.57450,14.42540,30.57450C14.42540,30.57450,17.1578,20.37640,17.1578,20.37640C17.1578,20.37640,6.95970,23.10880,6.95970,23.10880C6.95970,23.10880,9.18280,25.3319,9.18280,25.33135C9.18280,25.3319,9.18280,25.3319,9.18280,25.3319" opacity="1" transform="matrix(1,0,0,1,2.8873,291.1127)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 1;" stroke-width="1"></path>
  <circle cx="204" cy="0" r="40" fill="#808080" stroke="none" opacity="0.3" fill-opacity="1" stroke-width="3" transform="matrix(1,0,0,1,3,3)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 0.3; fill-opacity: 1;"></circle>
  <circle cx="204" cy="0" r="40" fill="url('#grad2')" stroke="#333333" opacity="1" fill-opacity="1" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 1; fill-opacity: 1;"></circle>
  <rect x="-124" y="-40" width="80" height="80" rx="0" ry="0" fill="#808080" stroke="none" opacity="0.3" fill-opacity="1" stroke-width="3" transform="matrix(1,0,0,1,3,3)" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 0.3; fill-opacity: 1;"></rect>
  <rect x="-124" y="-40" width="80" height="80" rx="0" ry="0" fill="url('#grad2')" stroke="#333333" opacity="1" fill-opacity="1" stroke-width="3" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0); opacity: 1; fill-opacity: 1;"></rect>
  <circle cx="60" cy="0" r="6.5" fill="#dc7868" stroke="#000000" stroke-width="2" style="-webkit-tap-highlight-color: rgba(0, 0, 0, 0);"></circle>
  <text transform="matrix(0.65748443,-0.27101059,0.53587732,1.3000636,0,0)" y="144.3916" x="-285.4653"
     style="font-style:normal;font-weight:normal;font-size:94.25886536px;line-height:1.25;font-family:sans-serif;letter-spacing:0px;word-spacing:0px;fill:#ff0000;fill-opacity:1;stroke:none;stroke-width:2.35647154">
    <tspan style="stroke-width:2.35647154" y="144.3916" x="-285.4653">Placeholder</tspan>
  </text>
</svg>
</template>

EOD;

        echo $dialog;

        $this->includeJs('js/pedigreeEditorEM.js');
        $this->includeJs('js/pako.min.js');
    }
    

    /**
     * Includes a local JS file - uses the API endpoint if auth type is shib
     *
     * @param string $path
     *   The relative path to the js file.
     */
    protected function includeJs($path) {
        // the API endpoint seems to break things, so we won't use it even for shib installations.
        $ext_path = $this->getUrl($path);
        echo '<script src="' . $ext_path . '"></script>';
    }
    
    /**
     *
     * @param string $path
     *   The relative path to the js file.
     */
    protected function getLocalUrl($path) {
        // the API endpoint seems to break things, so we won't use it even for shib installations.
        return $this->getUrl($path);
    }

    /**
     * @param $fullUrl
     */
    private function outputGet($fullUrl)
    {
        $authToken = $this->getAuthToken();
        if ($this->tokenFailed) {
            // (no lookup without the token it needs: it would only be refused)
            $this->outputTokenFailure();
            return;
        }
        // (the token just checked - a second fetch could fail and leave an empty Bearer - and a
        // new one if the server refuses a cached one it has accepted before: one it never has
        // isn't fetched again on every lookup)
        $token = $authToken !== false ? (string) $authToken : null;
        $sent = $token;
        $retry = $token !== null && $this->tokenFromCache && ($_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_ACCEPTED'] ?? null) === $token;
        $client = $this->fhirHttpClient();
        $result = $client->getWithTokenRetry((string) $fullUrl, [], $token, $retry, function () use ($token, &$sent) {
            $this->forgetClientCredentialsToken($token);
            $new = $this->getAuthToken();
            $sent = $new !== false ? (string) $new : null;
            return $new;
        });
        if ($sent !== null && $result !== null && ($result !== false || $client->refusedWithStatus() !== 401)) {
            // (the server took this token: a later 401 to it means it was revoked)
            $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_ACCEPTED'] = $sent;
        }
        if ($result === null) {
            // (fhirHttp is the new token request's client, which says why it failed)
            $this->outputTokenFailure();
            return;
        }
        // (a new token's request had its own client: the lookup's says why the lookup failed)
        $this->fhirHttp = $client;

        if ($result === false) {
            $description = 'Failed to retrieve data from FHIR server - ' . FhirHttpClient::urlForLogging($fullUrl);
            if ($this->fhirHttp !== null) {
                $description .= $this->fhirHttp->failureReason('Ontology Server');
                if ($this->fhirHttp->failureNeedsAdmin()) {
                    // (a redirect, a certificate or a refused login won't go away on a retry: say who can fix it)
                    $description .= self::NEEDS_ADMIN;
                }
            }
            $error = ['error' => 'Internal Error', 'error_description' => $description];
            header('Content-type: application/json');
            http_response_code(400);
            echo json_error_body($error);
            return;
        }
        // (the body goes to the browser: re-encoded so nothing in it can run as script, and not
        // passed on at all if it isn't JSON)
        $body = fhir_response_for_browser($result);
        if ($body === null) {
            error_log('PedigreeEditorExternalModule: the Ontology Server sent a response that is not JSON, from ' . FhirHttpClient::requestForLogging((string) $fullUrl));
            header('Content-type: application/json');
            http_response_code(400);
            echo json_error_body(['error' => 'Internal Error', 'error_description' => 'The FHIR server\'s response was not JSON - ' . FhirHttpClient::urlForLogging($fullUrl)]);
            return;
        }
        header('Content-type: application/json');
        echo $body;
    }

    /** The editor's JSON error when no access token could be obtained, so no lookup was sent. */
    private function outputTokenFailure(): void
    {
        // (whatever the token endpoint said: only an administrator can fix the token settings)
        $why = $this->fhirHttp !== null ? $this->fhirHttp->failureReason('token endpoint') : '';
        header('Content-type: application/json');
        http_response_code(400);
        // (only a timeout is worth a retry: anything else about the token is the settings)
        $timedOut = $this->fhirHttp !== null && $this->fhirHttp->timedOut();
        echo json_error_body(['error' => 'Internal Error', 'error_description' => 'Failed to get an access token for the FHIR server'
            . ($why !== '' ? $why : '.') . ($timedOut ? '' : self::NEEDS_ADMIN)]);
    }

    // Bounds every outbound call to the ontology/FHIR server: the connection and the whole request
    // (see FhirHttpClient).
    private function getFhirTimeout()
    {
        return self::fhirTimeoutFrom($this->getSystemSetting('system_ontology_timeout'));
    }

    /**
     * The timeout setting's value in seconds: 10 unless it's a positive number.
     *
     * @param mixed $timeout
     */
    private static function fhirTimeoutFrom($timeout): int
    {
        return (is_numeric($timeout) && $timeout > 0) ? (int)$timeout : 10;
    }

    private function getFhirServerUri()
    {
        $ontologyServer = $this->getSystemSetting('system_ontology_server');
        if (!$ontologyServer){
            $ontologyServer = 'https://tx.ontoserver.csiro.au/fhir'; // default
        }
        if ($ontologyServer) {
            $strlen = strlen($ontologyServer);
            if ('/' === $ontologyServer[$strlen - 1]) {
                // remove trailing /
                $ontologyServer = substr($ontologyServer, 0, $strlen - 1);
            }
        }
        return $ontologyServer;
    }

    public function lookupTerminologyCode($system, $code){
        $params = ["_format" => "json", "system" => $system, "code" => $code];
        $fullUrl = $this->getFhirServerUri() . '/CodeSystem/$lookup?' . http_build_query($params);
        $this->outputGet($fullUrl);
    }

    public function queryTerminology($valueSet, $filter, $count){

        $params = ["url" => $valueSet, "filter" => $filter, "count" => $count];
        $fullUrl = $this->getFhirServerUri() . '/ValueSet/$expand?' . http_build_query($params);
        $this->outputGet($fullUrl);
    }

    /**
     * Derives the effective Questionnaire from the configured repeating
     * instrument (tasks 2-5) — backs `questionnaireUrl` fetched by
     * `open-pedigree`'s own `_loadQuestionnaireFromUrl()`. Without this,
     * the derivation engine and `RedcapInstrumentPatientProvider` would
     * have no derived fields for a linked-row import to actually land on;
     * the node menu would still show the built-in default Questionnaire.
     *
     * @return array|null The Questionnaire array, or null if no instrument is configured.
     */
    public function getPedigreeDerivedQuestionnaire($project_id)
    {
        $mode = $this->getPedigreeQuestionnaireMode($project_id);

        if ($mode === 'ADVANCED') {
            return $this->getPedigreeAdvancedQuestionnaire($project_id);
        }

        $instrument = $this->getPedigreeImportInstrument($project_id);
        if (!$instrument) {
            return null;
        }
        $dataDictionary = RedcapInstrumentGateway::fetchDataDictionary($project_id, $instrument);
        $answerValueSets = RedcapInstrumentGateway::resolveAnswerValueSets($project_id, array_keys($dataDictionary));

        if ($mode === 'DEFAULT_PLUS_TAGS') {
            $base = $this->loadDefaultQuestionnaire();
            if ($base === null) {
                error_log('[redcap_pedigree_editor] Could not load the built-in default Questionnaire for project ' . $project_id);
                return null;
            }
            $result = QuestionnaireDerivation::deriveWithBaseQuestionnaire($base, $dataDictionary, $instrument, $answerValueSets);
        } else {
            $result = QuestionnaireDerivation::derive($dataDictionary, $instrument, $answerValueSets);
        }

        foreach ($result['warnings'] as $warning) {
            error_log('[redcap_pedigree_editor] Questionnaire derivation (project ' . $project_id . '): ' . $warning);
        }

        return $result['questionnaire'];
    }

    /**
     * @return string One of `TAGS_ONLY` (default) / `DEFAULT_PLUS_TAGS` / `ADVANCED`.
     */
    private function getPedigreeQuestionnaireMode($project_id)
    {
        $mode = $this->getProjectSetting('project_pedigree_questionnaire_mode', $project_id);
        return in_array($mode, ['TAGS_ONLY', 'DEFAULT_PLUS_TAGS', 'ADVANCED'], true) ? $mode : 'TAGS_ONLY';
    }

    /**
     * @return array|null The admin-supplied Questionnaire (mode "advanced"),
     *   or null if unset/invalid.
     */
    private function getPedigreeAdvancedQuestionnaire($project_id)
    {
        $raw = $this->getProjectSetting('project_pedigree_advanced_questionnaire', $project_id);
        if (!$raw) {
            return null;
        }
        $parsed = json_decode($raw, true);
        if (!is_array($parsed) || ($parsed['resourceType'] ?? null) !== 'Questionnaire') {
            error_log('[redcap_pedigree_editor] project_pedigree_advanced_questionnaire (project ' . $project_id . ') is not valid Questionnaire JSON');
            return null;
        }
        // (saved before open-pedigree 2.0.0: still used, but its old URLs are ignored - say so, once)
        $retired = FhirUrls::retiredUrlsInQuestionnaire($parsed);
        if ($retired) {
            error_log('[redcap_pedigree_editor] project_pedigree_advanced_questionnaire (project ' . $project_id
                . ') uses ' . count($retired) . ' URL(s) open-pedigree no longer reads, e.g. ' . array_key_first($retired)
                . ' (now ' . reset($retired) . '): save the module settings to see each one and its replacement');
        }
        return $parsed;
    }

    /**
     * @return array|null `open-pedigree`'s built-in default Questionnaire
     *   (mode "default + tags"), or null if the embedded copy is missing.
     */
    private function loadDefaultQuestionnaire()
    {
        $path = __DIR__ . '/open-pedigree/dist/defaultQuestionnaire.json';
        if (!file_exists($path)) {
            return null;
        }
        $parsed = json_decode(file_get_contents($path), true);
        return is_array($parsed) ? $parsed : null;
    }

    /**
     * @return string|null The configured instrument name, or null if the
     *   project hasn't configured pedigree-instrument import.
     */
    private function getPedigreeImportInstrument($project_id)
    {
        $instrument = $this->getProjectSetting('project_pedigree_import_instrument', $project_id);
        return $instrument ?: null;
    }

    /**
     * @return string[] Field names configured to search/display a row by.
     */
    private function getPedigreeImportSearchFields($project_id)
    {
        $fields = $this->getProjectSetting('project_pedigree_import_search_fields', $project_id);
        return is_array($fields) ? array_values(array_filter($fields)) : [];
    }

    public function isPedigreeImportConfigured($project_id)
    {
        return $this->getPedigreeImportInstrument($project_id) !== null;
    }

    /**
     * The record's name as stored (exact spelling from the data table), or
     * null if it has never been saved. REDCap has no separate "record" row -
     * a record exists only once at least one field value for it is in the
     * data table, on any instrument/event. Checked against the data table
     * rather than trusting `$record` being null/non-null: REDCap 16's
     * data-entry hook does pass `null` for a never-saved record
     * (`DataEntry/index.php`'s `$hidden_edit ? $fetched : null`), but that's
     * a core detail this check deliberately doesn't lean on.
     *
     * Deliberately `REDCap::getDataTable()`, not a hardcoded `redcap_data`:
     * REDCap 14+ spreads projects across `redcap_data`..`redcap_dataN`.
     */
    private function findStoredRecordName($project_id, $record)
    {
        if ($record === null || $record === '') {
            return null;
        }
        // Every saved record has a row for its record-ID field (REDCap writes it on the
        // first save of any instrument), so restricting to it - as core's own
        // Records::recordExists() does - is equivalent to "any row" and lets the lookup
        // use the data table's full proj_record_field (project_id, record, field_name) index.
        $dataTable = \REDCap::getDataTable($project_id);
        $result = $this->query(
            "SELECT record FROM $dataTable WHERE project_id = ? AND record = ? AND field_name = ? LIMIT 1",
            [$project_id, (string) $record, \REDCap::getRecordIdField($project_id)]
        );
        // fetch_row() is null when no row, but StatementResult can also hand back false.
        $row = $result->fetch_row();
        return empty($row) ? null : (string) $row[0];
    }

    /**
     * @return string|int|null The calling user's Data Access Group
     *   (`group_id`), or null if they aren't DAG-restricted. Must be passed
     *   into every `RedcapInstrumentGateway::fetchInstrumentRows()` call so
     *   a DAG-assigned user's search/import results are restricted to their
     *   own group, same as every other REDCap data-export path.
     */
    private function getCurrentUserGroupId($project_id)
    {
        $rights = $this->getUser()->getRights($project_id);
        $groupId = $rights['group_id'] ?? null;
        return ($groupId !== null && $groupId !== '') ? $groupId : null;
    }

    /**
     * Searches the configured repeating instrument's rows (task 6.2/6.4 —
     * backs `RedcapInstrumentPatientProvider.openPicker`'s AJAX call).
     *
     * @param string $record The record the pedigree editor was opened from.
     *   Only that record's rows are searched: a family's person rows live on
     *   the same record as its pedigree. Client-supplied, but it can only
     *   narrow results within what the user could already search (the DAG
     *   restriction still applies), so it grants nothing.
     * @param int $eventId The event to read the instrument's rows from - as
     *   resolvePedigreeInstrumentEvent() picks it from the form's event.
     * @param string[]|null $allowedGenders Gender codes ('M'/'F'/'U') to
     *   restrict results to, or null for no restriction - applied *before*
     *   the result limit (see `RedcapInstrumentSearch::search()`), so an
     *   incompatible-gender row can never crowd a compatible one out of the
     *   returned set.
     * @return array List of `['record', 'instance', 'display', 'ref']`, plus
     *   `'gender'` per match when the instrument has a valid
     *   `mapsTo="gender"` field - see `RedcapInstrumentSearch::search()`.
     */
    public function searchPedigreeInstrumentRows($project_id, $record, $eventId, $query, $allowedGenders = null)
    {
        $instrument = $this->getPedigreeImportInstrument($project_id);
        if (!$instrument) {
            return [];
        }
        $dataDictionary = RedcapInstrumentGateway::fetchDataDictionary($project_id, $instrument);
        $rows = RedcapInstrumentGateway::fetchInstrumentRows(
            $project_id,
            array_keys($dataDictionary),
            $this->getCurrentUserGroupId($project_id),
            [(string) $record],
            $instrument,
            (int) $eventId
        );
        $searchFields = $this->getPedigreeImportSearchFields($project_id);
        $genderField = $this->findMapsToFieldName($dataDictionary, 'gender');
        return RedcapInstrumentSearch::search($rows, $searchFields, (string) $query, 20, $genderField, $allowedGenders,
            RedcapInstrumentSearch::choiceLabels($dataDictionary, $searchFields));
    }

    /**
     * The event link search, import and "Edit in REDCap" read the linked
     * instrument's rows from, picked from the event of the form the editor
     * was opened from (see RedcapInstrumentEventChooser::pick()) - or, if
     * none can be, why, for the editor to show. Settings validation normally
     * prevents that, but a project's events can change after the setting was
     * saved.
     *
     * @param int|null $formEventId The form's event, or null if unknown -
     *   fine while the instrument repeats in one event project-wide.
     * @return array{eventId: int|null, problem: string|null}
     */
    public function resolvePedigreeInstrumentEvent($project_id, $formEventId)
    {
        $instrument = $this->getPedigreeImportInstrument($project_id);
        $picked = $instrument ? RedcapInstrumentGateway::pickRepeatingEvent((int) $project_id, $instrument, $formEventId) : null;
        if ($picked === null) {
            return ['eventId' => null, 'problem' => 'No repeating instrument is configured for pedigree import on this project.'];
        }
        if ($picked['eventId'] !== null) {
            return ['eventId' => $picked['eventId'], 'problem' => null];
        }
        $named = 'The linked instrument ("' . $instrument . '")';
        switch ($picked['reason']) {
            case RedcapInstrumentEventChooser::SEVERAL:
                $problem = $named . ' repeats in more than one event of '
                    . ($formEventId !== null ? 'this arm' : 'an arm') . ' (' . implode(', ', $picked['eventNames'])
                    . '), so a pedigree link can\'t say which row it means. Ask the project designer to make it '
                    . 'repeat in only one event per arm.';
                break;
            case RedcapInstrumentEventChooser::NONE:
                $problem = $named . ' doesn\'t repeat in any event of this form\'s arm, so there are no rows to link.';
                break;
            default: // NOT_AN_EVENT, ARM_UNKNOWN
                $problem = 'Can\'t tell which arm this pedigree belongs to, so ' . lcfirst($named)
                    . ' can\'t be read. Reopen the pedigree editor from the form.';
        }
        return ['eventId' => null, 'problem' => $problem];
    }

    /**
     * @return string|null The REDCap field name whose `@PEDIGREE_FIELD`
     *   tag has a validly-typed `mapsTo="$target"`, or null if none.
     */
    private function findMapsToFieldName($dataDictionary, $target)
    {
        foreach (QuestionnaireDerivation::resolveTaggedFields($dataDictionary) as $resolved) {
            if ($resolved['mapsTo'] === $target) {
                return $resolved['redcapField'];
            }
        }
        return null;
    }

    /**
     * The instance number "Create in REDCap" opens a new linked row at
     * (pedigree-editor-repeating-instrument-sync task 4.1): one past this
     * record's highest saved instance in `$eventId`. REDCap creates the row
     * when the user saves it there.
     *
     * Checks the record exists here rather than trusting the editor's
     * pedigreeRecordExists flag: an auto-numbered record's ID is only a guess
     * until its first save, and a row created on a guess could end up on another
     * record. Checked for the project, not the arm: once saved, the record's ID
     * is fixed, and a row in the form's arm is what REDCap's own "Add new" there
     * would create.
     *
     * @param int $eventId See searchPedigreeInstrumentRows().
     * @return array{instance: int|null, problem: string|null, failed?: bool} The instance, or
     *   why there isn't one, for the editor to show; `failed` when something went wrong (a server
     *   fault, worth trying again) rather than a refusal.
     */
    public function getNextPedigreeInstrumentInstance($project_id, $record, $eventId)
    {
        // Anything that fails on the way (the lookups, the group check, the instance count) is a
        // failure, never "not saved" or "not in your group", which would be untrue.
        try {
            $instrument = $this->getPedigreeImportInstrument($project_id);
            if (!$instrument) {
                return ['instance' => null, 'problem' => 'No repeating instrument is configured for pedigree import on this project.'];
            }
            $storedRecord = $this->findStoredRecordName($project_id, $record);
            if ($storedRecord === null) {
                return ['instance' => null, 'problem' => 'This record hasn\'t been saved yet, so a family member row can\'t '
                    . 'be added to it. Save the form once, then reopen the pedigree editor from it.'];
            }
            $groupId = $this->getCurrentUserGroupId($project_id);
            if ($groupId !== null && !RedcapInstrumentGateway::isRecordInGroup((int) $project_id, $storedRecord, $groupId)) {
                return ['instance' => null, 'problem' => 'This record isn\'t in your Data Access Group, so rows can\'t be added to it.'];
            }
            $instance = RedcapInstrumentGateway::findNextInstance((int) $project_id, $storedRecord, (int) $eventId, $instrument);
        } catch (\Throwable $e) {
            error_log('[redcap_pedigree_editor] Working out the next row for Create in REDCap failed (project '
                . $project_id . '): ' . self::describeFailure($e));
            return ['instance' => null, 'failed' => true,
                'problem' => 'Something went wrong working out where the new row goes. Try again.'];
        }
        if ($instance === null) {
            error_log('[redcap_pedigree_editor] Working out the next row for Create in REDCap failed (project '
                . $project_id . '): the project couldn\'t be resolved');
            return ['instance' => null, 'failed' => true, 'problem' => 'REDCap couldn\'t work out the next row number for this record. Try again.'];
        }
        return ['instance' => $instance, 'problem' => null];
    }

    /**
     * Where an exception was thrown, for a log: its class, code, file and line, never its message,
     * which may quote the record (e.g. in SQL), and a record name may identify someone.
     */
    public static function describeFailure(\Throwable $e): string
    {
        return sprintf('%s (code %s) at %s:%d', get_class($e), $e->getCode(), basename($e->getFile()), $e->getLine());
    }

    /**
     * Reads the rows of the record's linked instrument, each with its `@PEDIGREE_FIELD`-tagged
     * answers as a `linkId`-keyed bag, keyed by its link ref - the one read behind both
     * `type=import` (one row: linking, Edit in REDCap, Create in REDCap) and `type=import-rows`
     * (every row: the check on opening a pedigree). {@see RedcapInstrumentRowsResponse} maps the
     * result to each endpoint's answer, so the two agree about every row.
     *
     * @param int $eventId See searchPedigreeInstrumentRows().
     * @param int|null $instance Only shape this instance's answers (the single import); null for
     *   every row. The record's rows are read either way.
     * @return array{status: string, rows: array, record: string|null, reason: string|null}
     *   `status` is one of RedcapInstrumentRowsResponse's constants; `rows` (for OK) is ref =>
     *   answers, the refs built from the record name as stored, which `record` holds; `reason` says
     *   why it isn't OK, for the server's log (never the record name - it may identify someone).
     */
    public function readPedigreeInstrumentRows($project_id, $record, $eventId, ?int $instance = null): array
    {
        $result = function (string $status, ?string $reason = null, array $rows = [], ?string $storedRecord = null): array {
            return ['status' => $status, 'rows' => $rows, 'record' => $storedRecord, 'reason' => $reason];
        };
        $storedRecord = null;
        try {
            $instrument = $this->getPedigreeImportInstrument($project_id);
            if (!$instrument) {
                return $result(RedcapInstrumentRowsResponse::NOT_CONFIGURED, 'no linked instrument is configured');
            }
            $dataDictionary = RedcapInstrumentGateway::fetchDataDictionary($project_id, $instrument, true);
            if ($dataDictionary === []) {
                return $result(RedcapInstrumentRowsResponse::NOT_CONFIGURED, 'the linked instrument is no longer in the project');
            }
            // Advanced mode without a Questionnaire: nothing to import, but the rows are still read, so
            // a row that exists answers no values and one that doesn't is still missing.
            $resolvedFields = $this->resolvePedigreeImportFields($project_id, $instrument, $dataDictionary) ?? [];
            // The record as stored: an editor window can outlive a rename or delete, and the name it
            // was opened with may differ in case.
            $storedRecord = $this->findStoredRecordName($project_id, $record);
            if ($storedRecord === null) {
                return $result(RedcapInstrumentRowsResponse::RECORD_GONE, 'the record no longer exists');
            }
            $groupId = $this->getCurrentUserGroupId($project_id);
            if ($groupId !== null && !RedcapInstrumentGateway::isRecordInGroup((int) $project_id, $storedRecord, $groupId)) {
                return $result(RedcapInstrumentRowsResponse::NOT_IN_GROUP, 'the record isn\'t in the user\'s Data Access Group', [], $storedRecord);
            }
            $rows = RedcapInstrumentGateway::fetchInstrumentRows(
                $project_id,
                array_keys($dataDictionary),
                $groupId,
                [$storedRecord],
                $instrument,
                (int) $eventId,
                true
            );
            if ($instance !== null) {
                $rows = array_filter($rows, function ($row) use ($instance) {
                    return $row['instance'] === $instance;
                });
            }
            return $result(RedcapInstrumentRowsResponse::OK, null, RedcapInstrumentLinkedRows::answerAll($rows, $resolvedFields), $storedRecord);
        } catch (\Throwable $e) {
            // Anything thrown on the way (getData, the data dictionary, the group check, settings, the
            // database) is a failed read. Its message isn't logged: it may quote the record (e.g. in
            // SQL), and the record name may identify someone. Where it was thrown is enough to look.
            return $result(RedcapInstrumentRowsResponse::READ_FAILED, 'reading the linked rows failed: '
                . self::describeFailure($e), [], $storedRecord);
        }
    }

    /**
     * The instrument's fields to import, as {@see RedcapInstrumentRowImporter::buildAnswers()}
     * takes them, or null in ADVANCED mode without a Questionnaire (nothing is imported).
     */
    private function resolvePedigreeImportFields($project_id, string $instrument, array $dataDictionary): ?array
    {
        $mode = $this->getPedigreeQuestionnaireMode($project_id);
        if ($mode === 'ADVANCED') {
            $advanced = $this->getPedigreeAdvancedQuestionnaire($project_id);
            if ($advanced === null) {
                return null;
            }
            return QuestionnaireDerivation::resolveFieldsFromQuestionnaire($advanced, $instrument, $dataDictionary);
        }
        $answerValueSets = RedcapInstrumentGateway::resolveAnswerValueSets($project_id, array_keys($dataDictionary));
        // In "default + tags" mode the built-in form keeps the legends (see QuestionnaireDerivation::derive()).
        return QuestionnaireDerivation::resolveTaggedFields($dataDictionary, $answerValueSets, $mode === 'DEFAULT_PLUS_TAGS');
    }

    /**
     * @return string Errors from the relationship settings, one per line.
     */
    private function validateRelationshipSettings($settings)
    {
        $projectId = $this->getProjectId();
        if (!$projectId || !RelationshipSettings::isUsed($settings)) {
            return '';
        }
        $people = trim((string) ($settings[RelationshipSettings::PEOPLE_INSTRUMENT] ?? ''));
        $instrument = trim((string) ($settings[RelationshipSettings::INSTRUMENT] ?? ''));
        $format = trim((string) ($settings['project_format'] ?? '')) ?: $this->getSystemSetting('system_format');
        $source = trim((string) ($settings[RelationshipSettings::SOURCE_FIELD] ?? ''));
        $sourceForm = $source !== '' ? RedcapInstrumentGateway::findFieldForm((int) $projectId, $source) : null;
        return RelationshipSettings::validate(
            $settings,
            RedcapInstrumentGateway::fetchFieldDictionary((int) $projectId, RelationshipSettings::fieldNames($settings)),
            $people !== '' ? RedcapInstrumentGateway::findRepeatingEvents((int) $projectId, $people) : null,
            $instrument !== '' ? RedcapInstrumentGateway::findRepeatingEvents((int) $projectId, $instrument) : null,
            is_string($format) && $format !== '' ? $format : null,
            $sourceForm !== null ? RedcapInstrumentGateway::findFormEvents((int) $projectId, $sourceForm) : null
        );
    }

    /**
     * Reads the saved pedigree and brings the relationship rows and
     * relationship-to-proband values in line with it (D2-D7). Writes nothing
     * unless the project is configured, the saved form holds the source
     * field, and the pedigree could be read.
     *
     * @param string[] $messages Out: what went wrong, logged together as one
     *   entry, so that problems which last are one repeated entry, not several
     *   taking turns.
     */
    private function syncRelationships(int $projectId, string $record, string $instrument, int $eventId, $repeatInstance, array &$messages)
    {
        // Runs on every save of every form, so find out cheaply whether this is the pedigree's form first.
        $source = $this->getProjectSetting(RelationshipSettings::SOURCE_FIELD, $projectId);
        if (!is_string($source) || trim($source) === '' || RedcapInstrumentGateway::findFieldForm($projectId, trim($source)) !== $instrument) {
            return;
        }
        $config = RelationshipSettings::read(function ($key) use ($projectId) {
            return $this->getProjectSetting($key, $projectId);
        });
        if ($config === null) {
            return;
        }

        $pedigree = PedigreeBundleReader::read(
            RedcapInstrumentGateway::fetchSavedValue($projectId, $record, $eventId, $instrument, $repeatInstance, $config['source'])
        );
        if (!$pedigree['ok']) {
            // A pedigree not drawn yet is normal (e.g. each page of a survey before the diagram), not worth a log entry.
            if ($pedigree['reason'] !== PedigreeBundleReader::EMPTY) {
                $messages[] = 'Relationships were not updated: ' . $pedigree['reason'] . '.';
            }
            return;
        }
        $peopleEventId = RedcapInstrumentGateway::pickRepeatingEvent($projectId, $config['people'], $eventId)['eventId'] ?? null;
        if ($peopleEventId === null) {
            $messages[] = 'Relationships were not updated: there is no one event of this arm where "' . $config['people'] . '" repeats.';
            return;
        }

        $peopleRows = RedcapInstrumentGateway::fetchInstrumentRows($projectId,
            array_filter([$config['people'] . '_complete', $config['toProband']]), null, [$record], $config['people'], $peopleEventId);
        $linked = PedigreeRelationships::linkedInstances($pedigree, $record, array_column($peopleRows, 'instance'), $duplicates);
        if (!$linked && PedigreeRelationships::hasLinks($pedigree)) {
            // Links, but none to a row of this record: the record was renamed, or its rows couldn't be read. Treated as
            // an unreadable pedigree (D7) - otherwise every relationship and value would be wiped.
            $messages[] = 'Relationships were not updated: the pedigree\'s people are linked, but none to a "' . $config['people']
                . '" row of this record (was the record renamed?).';
            return;
        }
        if ($duplicates) {
            $messages[] = 'More than one person in the pedigree is linked to "' . $config['people'] . '" row'
                . (count($duplicates) > 1 ? 's ' : ' ') . implode(', ', $duplicates) . '; only the first counts.';
        }

        $typeIsChoice = RedcapInstrumentGateway::fetchChoiceCodes($projectId, $config['type']) !== null;
        $this->syncRelationshipRows($projectId, $record, $peopleEventId, $config, PedigreeRelationships::rows($pedigree, $linked), $typeIsChoice, $messages);
        if ($config['toProband'] !== null) {
            $codes = [];
            foreach (PedigreeRelationships::relationshipsToProband($pedigree) as $person => $code) {
                if (isset($linked[$person])) {
                    $codes[$linked[$person]] = $code;
                }
            }
            $plan = RelationshipTopologyPlan::probandValues($peopleRows, $codes, $config['toProband'],
                RedcapInstrumentGateway::fetchChoiceCodes($projectId, $config['toProband']));
            array_push($messages, ...$plan['warnings']);
            if ($plan['writes']) {
                $rows = [];
                foreach ($plan['writes'] as $instance => $value) {
                    $rows[] = ['redcap_repeat_instance' => $instance, $config['toProband'] => $value];
                }
                $errors = RedcapInstrumentGateway::saveInstances($projectId, $record, $peopleEventId, $config['people'], $rows, true);
                if ($errors) {
                    $messages[] = 'Relationship to proband values were not all saved: ' . implode('; ', $errors);
                }
            }
        }
    }

    /**
     * Brings the record's relationship rows in line with the pedigree (D6):
     * adds the relationships with no row, deletes the rows no longer wanted.
     *
     * @param array<int, array{a: int, b: int, type: string}> $desired With KIN codes.
     * @param bool $typeIsChoice Whether the relationship type field is a
     *   dropdown or radio field (see RelationshipSettings::storedKinCode()).
     * @param string[] $messages See syncRelationships().
     */
    private function syncRelationshipRows(int $projectId, string $record, int $eventId, array $config, array $desired, bool $typeIsChoice, array &$messages)
    {
        $desired = array_map(function ($row) use ($typeIsChoice) {
            return ['a' => $row['a'], 'b' => $row['b'], 'type' => RelationshipSettings::storedKinCode($row['type'], $typeIsChoice)];
        }, $desired);
        $current = RedcapInstrumentGateway::fetchInstrumentRows($projectId,
            [$config['a'], $config['b'], $config['type'], $config['instrument'] . '_complete'], null, [$record], $config['instrument'], $eventId);
        $plan = RelationshipTopologyPlan::rows($current, $desired, ['a' => $config['a'], 'b' => $config['b'], 'type' => $config['type']]);
        if (!$plan['delete'] && !$plan['add']) {
            return;
        }
        // The new rows go in first, and the old ones are deleted only once they're saved: saveData() refuses a
        // whole batch over one bad value, and deleting first would then lose rows the pedigree still has.
        // The new rows get instance numbers above the old ones, so they never collide.
        if ($plan['add'] && !$this->addRelationshipRows($projectId, $record, $eventId, $config, $plan['add'], $messages)) {
            return;
        }
        // deleteRecord() ignores locking, so a locked (or e-signed) row is kept, as REDCap would keep it.
        $locked = array_values(array_intersect($plan['delete'],
            RedcapInstrumentGateway::findLockedInstances($projectId, $record, $eventId, $config['instrument'])));
        if ($locked) {
            $messages[] = 'Relationship row' . (count($locked) > 1 ? 's ' : ' ') . implode(', ', $locked)
                . ' no longer in the pedigree ' . (count($locked) > 1 ? 'are' : 'is') . ' locked, so kept.';
        }
        $failed = RedcapInstrumentGateway::deleteInstances($projectId, $record, $eventId, $config['instrument'], array_diff($plan['delete'], $locked));
        if ($failed) {
            $messages[] = 'Old relationship rows ' . implode(', ', $failed) . ' could not be deleted, so they are there'
                . ' alongside the new ones until the pedigree\'s form is next saved.';
        }
    }

    /**
     * @param string[] $messages See syncRelationships().
     * @return bool Whether every row was saved (REDCap saves all or none).
     */
    private function addRelationshipRows(int $projectId, string $record, int $eventId, array $config, array $add, array &$messages)
    {
        $rows = array_map(function ($row) use ($config) {
            return [
                'redcap_repeat_instance' => 'new',
                $config['a'] => (string) $row['a'],
                $config['b'] => (string) $row['b'],
                $config['type'] => $row['type'],
                $config['instrument'] . '_complete' => '2',
            ];
        }, $add);
        $errors = RedcapInstrumentGateway::saveInstances($projectId, $record, $eventId, $config['instrument'], $rows, false);
        if ($errors) {
            $messages[] = 'Relationships were not updated (the rows already there are kept): ' . implode('; ', $errors);
            return false;
        }
        return true;
    }

    /**
     * Logs to the module log (*View Logs*), unless it's the same as the
     * record's last entry: a problem that lasts (a missing choice, another
     * storage format) would otherwise be logged again on every save.
     */
    private function logRelationships($message, $record)
    {
        try {
            // Not the save notes, which come between (noteLinkedRowSaved).
            $last = $this->queryLogs('select message where record = ? and message != ? order by log_id desc limit 1', [(string) $record, self::ROW_SAVED_MESSAGE]);
            $row = $last ? $last->fetch_assoc() : null;
            if (($row['message'] ?? null) === $message) {
                return;
            }
        } catch (\Throwable $e) {
            // Couldn't check: log it anyway.
        }
        try {
            $this->log($message, ['record' => (string) $record]);
        } catch (\Throwable $e) {
            error_log('[redcap_pedigree_editor] ' . $message);
        }
    }

    /**
     * The client for the Ontology Server and token endpoint, from the stored settings. The latest
     * one is kept so a caller can tell why its request failed.
     */
    private function fhirHttpClient(): FhirHttpClient
    {
        $this->fhirHttp = new FhirHttpClient($this->getFhirTimeout(),
            FhirHttpClient::isTicked($this->getSystemSetting('system_follow_redirects')),
            FhirHttpClient::isTicked($this->getSystemSetting('system_skip_tls_verify')));
        return $this->fhirHttp;
    }

    /**
     * @param array<string, mixed>|string $postData
     * @param list<string> $headers
     * @return string|false
     */
    private function httpPost($fullUrl, $postData, $contentType, $headers)
    {
        return $this->fhirHttpClient()->post((string) $fullUrl, $postData, (string) $contentType, $headers);
    }

    private function getAuthToken()
    {
        $this->tokenFailed = false;
        $this->tokenFromCache = false;
        $authType = $this->getSystemSetting('authentication_type');
        if ($authType === 'cc') {
            $authEndpoint = trim((string) $this->getSystemSetting('cc_token_endpoint'));
            $clientId = $this->getSystemSetting('cc_client_id');
            $clientSecret = $this->getSystemSetting('cc_client_secret');

            $token = $this->getClientCredentialsToken($authEndpoint, $clientId, $clientSecret);
            $this->tokenFailed = $token === false;
            return $token;
        }
        return false;
    }

    private function getClientCredentialsToken($tokenEndpoint, $clientId, $clientSecret)
    {
        $now = time();
        if (array_key_exists('PEDIGREE_FHIR_ONTOLOGY_TOKEN_EXPIRES', $_SESSION) &&
            array_key_exists('PEDIGREE_FHIR_ONTOLOGY_TOKEN', $_SESSION)) {
            $expire = $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_EXPIRES'];
            if ($now < $expire) {
                // not expired - and still a token that can go in a header (one cached before that
                // check came in is fetched again)
                $cached = FhirAuthToken::bearerToken($_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN']);
                if ($cached !== null) {
                    $this->tokenFromCache = true;
                    return $cached;
                }
            }
        }

        // get the access token
        $params = array(
            'grant_type' => 'client_credentials'
        );
        $headers = ['Authorization: Basic ' . base64_encode($clientId . ':' . $clientSecret)];

        $clear = true;
        try {
            $response = $this->httpPost($tokenEndpoint, $params, 'application/x-www-form-urlencoded', $headers);
            // a false or unparseable response decodes to null, and array_key_exists(null)
            // is a fatal TypeError on PHP 8
            $responseJson = is_string($response) ? json_decode($response, true) : null;
            if ($response === false && $this->fhirHttp !== null && $this->fhirHttp->refusedWithStatus() !== null) {
                error_log("Failed to negotiate auth token : " . FhirHttpClient::requestForLogging((string) $tokenEndpoint) . " answered HTTP "
                    . $this->fhirHttp->refusedWithStatus()
                    . ($this->fhirHttp->oauthError() !== '' ? ': ' . json_encode(substr($this->fhirHttp->oauthError(), 2), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES) : ''));
            } elseif (!is_array($responseJson)) {
                error_log("Failed to negotiate auth token : no parseable response from " . FhirHttpClient::urlForLogging($tokenEndpoint));
            } elseif (array_key_exists('access_token', $responseJson)) {
                // (it goes into an Authorization header: never one that could inject headers)
                $token = FhirAuthToken::bearerToken($responseJson['access_token']);
                if ($token === null) {
                    error_log("Failed to negotiate auth token : the access_token from " . FhirHttpClient::urlForLogging($tokenEndpoint) . " can't be sent in a header");
                } else {
                    $clear = false;
                    $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN'] = $token;
                    // expires_in is SECONDS (RFC 6749) and $now is seconds - the previous
                    // * 1000 cached a 3600s token for roughly 41 days. Renew early by
                    // margin = min(60, floor(lifetime / 2)): a minute early for normal
                    // lifetimes, halfway through for very short ones, and never an expiry
                    // beyond the real one.
                    $lifetime = array_key_exists('expires_in', $responseJson)
                        ? (int)$responseJson['expires_in']
                        : 3600;
                    if ($lifetime < 1) {
                        $lifetime = 1;
                    }
                    $margin = (int)min(60, floor($lifetime / 2));
                    $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_EXPIRES'] = $now + $lifetime - $margin;
                }
            } elseif (array_key_exists('error', $responseJson)) {
                error_log("Failed to negotiate auth token : " . json_encode($responseJson['error'], JSON_INVALID_UTF8_SUBSTITUTE) . " - " . json_encode($responseJson['error_description'] ?? '', JSON_INVALID_UTF8_SUBSTITUTE));
            } else {
                error_log("Failed to negotiate auth token : no access_token in " . substr((string) json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE), 0, 500));
            }
        } catch (\Exception $e) {
            $error_code = $e->getCode();
            $error_message = $e->getMessage();
            error_log("Failed to negotiate auth token : {$error_code} - {$error_message}");
        }
        if ($clear) {
            $this->forgetClientCredentialsToken(null);
            return false;
        }
        // (the checked token itself, not read back from the session, so Psalm can follow it)
        return $token;
    }

    /**
     * Drops the cached client-credentials token, so the next lookup fetches a new one - only if
     * it is still $refused (another request in the session may have stored a new one since),
     * or whatever is cached if $refused is null.
     */
    private function forgetClientCredentialsToken(?string $refused): void
    {
        if ($refused !== null && ($_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN'] ?? null) !== $refused) {
            return;
        }
        unset($_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_EXPIRES'], $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN'],
            $_SESSION['PEDIGREE_FHIR_ONTOLOGY_TOKEN_ACCEPTED']);
    }
}