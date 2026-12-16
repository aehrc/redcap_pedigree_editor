# Pedigree Editor External Module

The pedigree editor external module allows a notes field to be marked with an annotation to indicate the field will represent a pedigree diagram.

The module will then hide or disable the notes field and instead spawn a new window to allow the entry of the pedigree diagram. The diagram will then be serialised as a FHIR Composition JSON string and written into the notes field. 
The pedigree editor used is based on [https://github.com/aehrc/open-pedigree](https://github.com/aehrc/open-pedigree) which is an open version of the phenotips pedigree editor.
The module bundles a build of an open-pedigree release in `open-pedigree/dist/`. [`open-pedigree/embedded.json`](open-pedigree/embedded.json) names the release ([open-pedigree's releases](https://github.com/aehrc/open-pedigree/releases)) and the sha256 of its `open-pedigree-dist-<version>.zip` asset. To change it, run `scripts/update-open-pedigree.sh open-pedigree-v<version>`, which downloads and verifies that release's asset; CI fails if `open-pedigree/dist/` doesn't match the pinned asset. `open-pedigree/localEditor.html`, the page the module opens as the editor, is maintained in this repository and isn't replaced by the script.

**[Try the pedigree editor in the live demo](https://aehrc.github.io/open-pedigree/)**: the stand-alone editor, running in your browser with no REDCap. Linking pedigree people to REDCap records, and saving diagrams into REDCap fields, needs this module.
The plugin also makes use of [pako](https://github.com/nodeca/pako) a javascript implementation of the Zlib library.

This module will not function in Internet Explorer.

## Requirements

- REDCap 15.0.9 or later (the first LTS with External Module framework version 16; on the standard track, 14.6.4)

## Installing the module

To install first you need to retrieve the distribution. This can be found on the releases page [https://github.com/aehrc/redcap_pedigree_editor/releases](https://github.com/aehrc/redcap_pedigree_editor/releases) page or 
the official redcap repository [https://redcap.vanderbilt.edu/consortium/modules/](https://redcap.vanderbilt.edu/consortium/modules/)

Alternatively you can clone the git repository and generate your own distribution file. To do this, clone the git repository into a working directory, then use the git archive command to build a release.
```
git clone https://github.com/aehrc/redcap_pedigree_editor.git
cd redcap_pedigree_editor
git archive --format=zip  --prefix=redcap_pedigree_editor_v0.5/ -o ../redcap_pedigree_editor_v0.5.zip HEAD
```

This will give you a file redcap_pedigree_editor_v0.5.zip

## Changes

This section gives the full story behind each version's changes - why, not just what. For a terser,
automatically generated commit-by-commit record going forward, see [CHANGELOG.md](./CHANGELOG.md).

- v0.1 - Initial Release 
- v0.1.1 - Allow use inside a survey
- v0.2 - Upgrade open-pedigree version to allow use of the svg image encoded in the pedigree data to show real 
representation of the diagram, add compression for large diagrams.
- v0.3 - Change to use the new GA4GH FHIR format, do terminology lookups via a web service hosted in redcap.
- v0.3.1 - Minor bug fix in open-pedigree
- v0.3.2 - Add new action tag **@PEDIGREE** which uses configurable terminology settings.
- v0.4 - Add support for PED and DADA2 formats.
- v0.5 - Bug fix in open-pedigree, change default fhir server and valuesets to use https://tx.ontoserver.csiro.au/fhir
- v1.0.0 - Add the ability to link pedigree nodes to rows of a repeating instrument, edit those rows (or add new ones) in
  REDCap's own form from the pedigree editor, and bring their data into the nodes, via the new
  **@PEDIGREE_FIELD** action tag and *Repeating instrument*/*Search fields*/*Node-edit form source* project settings —
  see [Linking Pedigree Nodes to a Repeating Instrument](#linking-pedigree-nodes-to-a-repeating-instrument).
  In a longitudinal project the linked instrument may repeat in only one event per arm; the module refuses to save the
  setting otherwise (see [Configuring the linked instrument](#configuring-the-linked-instrument)).
  **Security**: fix two cross-site scripting holes - the terminology service echoed request parameters unescaped
  into an HTML error response, and a record's saved pedigree SVG was inserted into the form as raw HTML (it is now
  sanitised first).
  Opening a saved pedigree checks its linked people's rows, and offers to bring in any changed in REDCap since the
  pedigree was saved (see [Linking, editing and adding rows](#linking-editing-and-adding-rows)).
  An importable [example project](#family-registry-ada2) shows it all in a longitudinal registry with three fictional
  families.
  JSON pedigrees are stored so they survive moving a project by XML or re-importing its data (see
  [Moving a project](#moving-a-project)), and the size limit is checked in stored bytes, so a large pedigree is no
  longer cut short.
  **@PEDIGREE** and **@PEDIGREE_FIELD** are described in REDCap's own *Action Tags* help (Online Designer).
  `@PEDIGREE_FIELD(legend=...)` works: an ontology field (either FHIR ontology provider) can put a disorder, gene or
  phenotype on the pedigree's legend, and several fields can feed one legend. Before, it required a field shape REDCap
  can't produce.
  A pedigree's relationships can be written into REDCap fields when it's saved - a row per relationship between linked
  people, coded with GA4GH KIN codes, and each person's relationship to the proband - for branching logic, calculations
  and reports (see [Relationships in REDCap fields](#relationships-in-redcap-fields)).
  Pedigrees saved in the legacy FHIR format (by versions before v0.3) open again, and are saved in the GA4GH format:
  the *fhir_v1* storage format is now read only (see [Upgrade Issues](#upgrade-issues)).
  The project-level *Allow manual entry* setting now takes effect, and only administrators can change it. It was read
  under the wrong name, so only the system setting ever applied: a project that ticked it before will find its pedigree
  fields' stored text editable after upgrading.
  **Breaking**: remove the **@PEDIGREE_HPO**/**@PEDIGREE_SCT** action tags. Terminology is now always taken from
  the project/system *Default Terminology* setting — existing fields tagged **@PEDIGREE_HPO**/**@PEDIGREE_SCT** will stop
  being recognised as pedigree fields; update them to a bare **@PEDIGREE** tag and set *Default Terminology* accordingly.

## Moving a project

REDCap's data import - uploading a project XML file, the Data Import Tool, or the API - turns every `\"` in an
imported value into `"`, which used to leave a JSON pedigree (GA4GH or internal format) that no longer loads. Since
1.0.0 the module stores JSON pedigrees without `\"` (escaped quotes are written as `\u0022`, which reads the same), so
they survive. A pedigree saved by an earlier version keeps its old form until it's next saved: before moving a project
with its data, open and save each pedigree once, or set *Compress Data* to *Always Compress* and re-save them
(compressed pedigrees are stored as base64 and were never affected).

# Install the distribution

The distribution is installed by unzipping the distribution file into the `redcap/modules/` directory of the redcap installation.

This should result in the new directory `'redcap_pedigree_editor_v0.4'`. The external module directory name must meet a strict naming
convention, if the directory is missing the `'v'` before the version number then the module won't be picked up by redcap, so rename
the directory to match the form `'<module name>_v<version number>'`.

If everything has gone to plan the module should now appear in the list of available modules that can be enabled.

## Configuring the module

Once installed the module has a number of system-wide options:

 - *Hide Text* - Flag to indicate if the text area associated with the note should be shown. The format used to store 
   diagram will likely not make sense to anyone so this option should probably set to true.
 - *Allow Manual Entry* - Normal if the text area is shown it is made readonly to prevent accidental entry. This option
   allow manual entry into the field (it is recommended not to enable this). An administrator can also allow manual
   entry for a single project with that project's *Allow manual entry* setting (only administrators can change it).
   That can only turn it on: when the system setting is on, every project allows manual entry. With *Hide Text* on,
   the text area isn't shown at all, so manual entry makes no visible difference.
 - *Storage Format* - Allows the selection of which Storage format to use. The *fhir_v1* option is for projects that used the
   legacy FHIR format of versions before v0.3. The GA4GH format is recommended. In version 0.4 five new formats were 
   added, ***PED***, ***PEDX***, ***DADA2***, ***DADA2X*** and ***internal***. ***PED*** is a very simple format that 
   only captures the base structure of the pedigree, it was added to allow piping to construct a basic pedigree. 
   ***PEDX*** is an extension to this that wraps the ***PED*** format in an XML document to allow the resulting SVG image
   produced to also be stored. ***DADA2*** and ***DADA2X*** are a customization of the PED format for use at DADA2.org. 
   It includes an extra field for life status. Finally, ***internal*** uses the openpedigree internal json model which 
   is not documented and may not be compatible with future versions of the external module but should allow the best 
   round tripping. This format, PED and DADA2 do not include a svg version of the pedigree diagram so will not show the
   diagram except when the diagram is saved into the system. This is the system-wide setting, there is also a project 
   level storage format setting which can be used to override this. Since 1.0.0 the legacy FHIR format is read but no
   longer written: a pedigree saved in it opens when *fhir_v1* or *GA4GH* is selected, and *fhir_v1* saves in the GA4GH format.
 - *Compress Data* - Specifies how to deal with large diagrams. The fhir format returned from the open_pedigree editor 
   will now have a new section called 'Pedigree Diagram' which will contain a DocumentReference which will have an SVG 
   representation of the pedigree diagram. This diagram will be used by the redcap plugin to show the pedigree diagram. 
   Because there are size limitations for the text in the redcap database associated with the pedigree field the 
   addition of the 'Pedigree Diagram' section can quite easily exceed the limit. The 'Compress Data' options tells the
   system how to deal with the returned text exceeding 64K. The options are:
   - *Never Compress* - (this is the default) Compression is not used. If the data exceeds 65K characters the diagram will
     be stripped from the result and any future views of the diagram inside redcap will instead show a placeholder image.
   - *Compress Large Diagrams >65K* - The data is compressed if its over 65K. If it's still too large after being 
     compressed, the diagram is stripped and if it is greater than 65K its compressed.
   - *Always Compress* - The data is always compressed. If the compressed data is greater than 65K the diagram is stripped.

   The limit is checked against what's stored: bytes, with each line break counted as two (a form sends CRLF). A JSON
   pedigree is stored with its escaped quotes written as `\u0022` (see *Moving a project* below), which adds a little to
   linked pedigrees, so a project with large, heavily linked families may want *Compress Large Diagrams*.
 - *Ontology Server URL* - The URL for FHIR ontology server used to lookup disorders, phenotypes and genes.
 - *Ontology Server request timeout (seconds)* - How long to wait for the Ontology Server (and the token endpoint)
   before giving up, for the whole request. Leave blank for 10 seconds.
 - *Follow HTTP redirects from the Ontology Server and token endpoint* - Unticked (the default), a redirect from either
   server is a failed request: the module only talks to the URLs entered here, and saving the settings names where a
   redirect pointed, so that URL can be entered instead (the better fix). Ticked, redirects are followed as REDCap
   itself follows them (up to 10, http and https only). They are never followed when PHP's curl extension is
   unavailable or can't complete the request, since the access token would go with them. Only tick it on a server whose
   libcurl is 7.83 or later: older versions can send the access token or client secret on to the server a redirect
   names (7.58 to 7.82 only when it's the same host, by another scheme or port). See [Upgrade Issues](#upgrade-issues).
 - *Skip TLS certificate checks for the Ontology Server and token endpoint* - Unticked (the default), the module checks
   the TLS certificate of both servers, and a request to one whose certificate can't be verified fails (saving the
   settings says so). Prefer a certificate from a public certificate authority, or adding your certificate authority to
   PHP's CA bundle (`curl.cainfo` / `openssl.cafile`); tick this only if neither is possible. When the web server's
   CA store can't verify a certificate, REDCap's own CA bundle is tried as well if the Control Center "CA certificates"
   setting says to use it. See [Upgrade Issues](#upgrade-issues).
 - *Authentication Type* - The authentication to use when communicating with the FHIR server. This can be either `none`
      or `OAuth2 Client Credentials`. The client credentials flow uses a client id and secret to obtain an access token.
   - *OAuth2 token endpoint*  - The token endpoint used to obtain the access token. This is required for `Oauth2 Client Credentials` authentication type.
   - *Client Id* - The client id to use to fetch an access token. This is required for `Oauth2 Client Credentials` authentication type.
   - *Client Secret* - The client secret to use to fetch an access token. This is required for `Oauth2 Client Credentials` authentication type.
 - *Default Terminology* - This setting configures the system level default terminology to use with the @PEDIGREE tag. It will be one of:
   - *SNOMEDCT* - Disorders and phenotypes are coded using SNOMED-CT.
   - *HPO* - Disorders and phenotypes are coded using HPO and OMIM.
   - *Custom* - The terminology settings will be entered into additional fields.
     - *Disorder Code System* - The FHIR code system to use for disorders.
     - *Disorder Valueset* - The FHIR valueset to use for disorders.
     - *Disorder Regex* - Regular expression used to test if a code could be a member of the phenotype code system.
     - *Phenotype Code System* - The FHIR code system to use for phenotypes.
     - *Phenotype Valueset* - The FHIR valueset to use for phenotypes.
     - *Phenotype Regex* - Regular expression used to test if a code could be a member of the phenotype code system.
     - *Gene Code System* - The FHIR code system to use for genes.
     - *Gene Valueset* - The FHIR valueset to use for genes.
     - *Gene Regex* - Regular expression used to test if a code could be a member of the gene code system.

![Configure](documentation/pedigree_v0.4_system_settings.png)


### Project Settings

Each project can override the *Allow Manual Entry*, *Storage Format* and *Compress Data* setting. If left blank then the system setting will be used.
The project can also override the terminology to use with the @PEDIGREE action tag
- *Default Terminology* - This setting configures the project level default terminology to use with the @PEDIGREE tag. It will be one of:
    - *SNOMEDCT* - Disorders and phenotypes are coded using SNOMED-CT.
    - *HPO* - Disorders and phenotypes are coded using HPO and OMIM.
    - *System* - This uses the system default terminology settings.
    - *Custom* - The terminology settings will be entered into additional fields.
        - *Disorder Code System* - The FHIR code system to use for disorders.
        - *Disorder Valueset* - The FHIR valueset to use for disorders.
        - *Disorder Regex* - Regular expression used to test if a code could be a member of the phenotype code system.
        - *Phenotype Code System* - The FHIR code system to use for phenotypes.
        - *Phenotype Valueset* - The FHIR valueset to use for phenotypes.
        - *Phenotype Regex* - Regular expression used to test if a code could be a member of the phenotype code system.
        - *Gene Code System* - The FHIR code system to use for genes.
        - *Gene Valueset* - The FHIR valueset to use for genes.
        - *Gene Regex* - Regular expression used to test if a code could be a member of the gene code system.

The project can also link pedigree nodes to rows of one of its own repeating instruments, and control how the node-edit
form itself is built from that instrument — see [Linking Pedigree Nodes to a Repeating Instrument](#linking-pedigree-nodes-to-a-repeating-instrument)
below for the *Repeating instrument*/*Search fields*/*Node-edit form source* settings and the *@PEDIGREE_FIELD* action tag.

![Configure](documentation/pedigree_v0.4_project_settings.png)

## Creating a Pedigree field
To make use of the editor a field needs to be created in the online designer and marked with the *@PEDIGREE* action tag. Only fields of type `Notes Box` are considered.
Terminology (SNOMED-CT / HPO+OMIM / Custom) is always taken from the project's (or, if unset, the system's) *Default Terminology*
setting — see [System Settings](#system-settings)/[Project Settings](#project-settings) above. There is no per-field way to
override terminology on this tag.

> Versions before 1.0.0 supported *@PEDIGREE_HPO*/*@PEDIGREE_SCT* tag variants to force a field's terminology regardless of
> the project/system default. These have been removed as redundant with the *Default Terminology* setting — replace them
> with a bare *@PEDIGREE* tag and set *Default Terminology* to *HPO* or *SNOMEDCT* instead.

The default 'Hide Text' and 'Compress Data' options can be overridden in the action tag by appending '=' plus a comma 
separated list of options.
  - *HIDE_TEXT* - Hide the text area.
  - *SHOW_TEXT* - Show the text area.
  - *NEVER_COMPRESS* - Never compress the data stored in this field.
  - *COMPRESS_LARGE* - Compress the data if it exceeds 65K characters.
  - *ALWAYS_COMPRESS* - Always compress the data for this field.

An action tag of @PEDIGREE=HIDE_TEXT,NEVER_COMPRESS will hide the text area and prevent compression of the data stored
in the field.

![Online Designer](documentation/pedigree_v0.2_designer.png)


## Data Entry

In the data entry page, a notes field marked with the pedigree editor action tag will show a large image, if this is clicked 
a new window will open and allow the pedigree diagram to be edited. 
An empty field will appear as the words 'Create Diagram' with a single diamond.
A field for which a diagram has been added will show the image for the diagram extracted from the data returned from the 
editor. If this has been stripped for some reason instead a placeholder image is shown.
 

![Data Entry (empty)](documentation/pedigree_v0.2_create_diagram.png)

![Panogram Editor](documentation/panogram.png)

![Data Entry (with data extracted from pedigree data)](documentation/pedigree_v0.2_with_data_no_text.png)

If the pedigree data does not contain an image a placeholder image is shown.

![Data Entry (Placeholder as no diagram in pedigree data)](documentation/pedigree_v0.2_data_placeholder_show.png)

### Saving from the editor window

Saving in the editor sends the pedigree straight back to the form that opened it. The pedigree is put in the form's
field, and the editor closes once the form has it. Save the form as usual to store it in REDCap.

- **Only that form.** Other REDCap tabs never receive it, including another record's form, or the same form opened
  again elsewhere. The pedigree isn't kept in the browser's storage either.
- **Save & Stay is fine.** If the form is saved and reloaded while the editor is still open, the editor's next save
  still reaches it. If that tab has moved on to another record, the save doesn't land there.
- **If it can't be delivered,** the editor stays open with your changes and says why. For example, the form was
  closed, or the pedigree is too large for the field. Keep the window open and save again from a reopened form, or
  use *Export* to keep a copy.
- **One editor per tab.** Clicking a pedigree again in the same form reuses its editor window. A form in another tab
  opens its own.

### Generation numbers and the de-identified export

The editor's **Numbers** toolbar button numbers the pedigree as it's done on paper: generations in Roman numerals down
the left (I, II, III), and under each person their generation and their place in it from the left (`II-3`). It's a
view setting only: off whenever the editor opens, not saved with the pedigree, and never in the diagram image the form
shows. A group of people drawn as one symbol takes one number.

The *Export* dialog uses the same numbers:

- **SVG and PDF.** With *All data*, the export has the numbering when it's switched on. The two privacy options draw
  the pedigree de-identified, whether or not numbering is on:
  - *Remove personal information (names, IDs and dates; ages as bands)* leaves out names, external IDs and dates,
    shows each person's age as a band (`infant` under 1, `child` 1-9, `teen` 10-19, then `20s`, `30s` ...; `d. 70s`
    for someone deceased, at their age at death, or `d.` alone without both a birth and a death date; a pregnancy
    keeps its weeks), and labels each person with their generation number. Free-form comments are kept.
  - *Remove personal information and free-form comments* also leaves out comments.
- **GA4GH FHIR.** The same two privacy options apply. The first leaves out names, external IDs, dates and links to
  REDCap records. The second also leaves out comments and other free text.
- **PED.** *Generation number (e.g. II-3)* is one of the ID choices, for each person and for their parents.

### Black-and-white patterns and PNG export

The editor's **Patterns** toolbar button, next to *Numbers*, fills each disorder, gene and custom legend entry with a
black-and-white pattern instead of a colour, for printing and for colour-blind readers. The legends show the same
patterns. The first entry is solid black, as in a classic pedigree, then hatching, dots and lines. Each entry's
pattern comes from its place in the legends (disorders, then genes, then custom legends), so adding or removing an
entry can change the patterns of the entries after it. Like *Numbers*, it's a view setting only: off whenever the
editor opens and not saved with the pedigree. The diagram image the form shows is always in colour.

The *Export* dialog's SVG, PDF and **PNG** exports draw what's shown, patterns included. PNG gives the same drawing as
SVG, privacy options included, on a white background at 150, 300 (the default) or 600 DPI.

### Gene results

Each gene in a person's **Genes** list can have a result: what testing found. In the node edit form, each selected gene has a result drop-down under the Genes picker, and each tested gene is drawn as a line under the symbol. The Genes picker is in the built-in form (*Default + tags*), or comes from a field tagged `legend="candidate_genes"` (*Tags only*, see [Node-edit form source](#node-edit-form-source)):

| Result | Drawn as |
| --- | --- |
| Heterozygous | `BRCA1 +/−` |
| Homozygous | `BRCA1 +/+` |
| Hemizygous (e.g. an X-linked gene in a male) | `BRCA1 +/0` |
| Heteroplasmic, Homoplasmic (mitochondrial genes) | `MT-ND4 + (heteroplasmic)` |
| Positive, zygosity unknown | `BRCA1 +` |
| Negative | `BRCA1 −/−` |

A gene left *Not tested* draws nothing. Removing a gene removes its result. The de-identified exports keep the lines, as they keep the genes. In the GA4GH storage format a result is saved on the gene's own Observation with standard LOINC codes (69548-6 *Genetic variant assessment*, 53034-5 *Allelic state*), so other FHIR readers see the gene as before. Only the GA4GH and *internal* formats keep results; *PED*, *PEDX*, *DADA2* and *DADA2X* keep only the pedigree's structure, without genes or results.

When a person's genes come from their linked row, the genes are read-only in the editor, and so are their results. A row's result comes from a field tagged [`@PEDIGREE_FIELD(geneResult="<gene field>")`](#the-pedigree_field-action-tag), as the legends example's *Zygosity* does: change it in REDCap, and *Edit in REDCap* or the check on opening the pedigree brings it in like any linked value. A variant's classification (pathogenic, VUS) is a different thing: record it in a tagged Observation field, as the form-logic example's *Genetic test result* (LOINC 51968-6) does; that field and a gene's result are kept separately.

### Importing a pedigree file

The editor's **Import** button reads PED/LINKAGE, GEDCOM, BOADICEA, GA4GH FHIR and DADA2 files. A file with problems imports nothing, but every problem the editor can find is listed in one message, so the file can be fixed in one go. Examples are rows with too few columns, duplicate IDs, a parent ID that matches no one, a parent whose sex contradicts their role, and parts of the family not connected to the rest. A file that can't be read at all, such as one that isn't valid JSON or has more than one family, is reported on its own.

An import that works but leaves something out says so afterwards, in one "Imported, with N notes" message. That covers a child's parents beyond the two the editor shows, a gene result that couldn't be read, or details saved by an older version. These notes appear only when you import a file yourself. Opening a record's saved pedigree never shows them.

## Linking Pedigree Nodes to a Repeating Instrument

Beyond the single *@PEDIGREE* field that stores the diagram itself, the module can link an individual pedigree node
(a person in the diagram) to a row of one of the project's own **repeating instruments** — e.g. a `family_members`
instrument with one row per relative — and show that row's data in the node's edit form. The row itself is always
edited in REDCap's own form, opened from the pedigree editor, and the node refreshes from it when you're done. This
needs no custom code: it works by deriving a FHIR Questionnaire (the node-edit form's definition) from the
instrument's Data Dictionary, driven by action tags on the instrument's own fields.

To see it working, import the [example project](#family-registry-ada2).

### Configuring the linked instrument

Two project settings control this (see [Project Settings](#project-settings) above):

- ***Repeating instrument*** (`project_pedigree_import_instrument`) - which of the project's repeating instruments to
  search/link/import from. Must actually be configured as a repeating instrument (*Project Setup > Enable optional
  modules > Repeating Instruments and Events*) - the module refuses to save this setting otherwise. In a longitudinal
  project it may repeat in only one event per arm (links don't record an event); nodes are linked to rows in that
  event, whichever of the arm's events the pedigree form is opened from. The module refuses to save the setting if an
  arm has several; if an arm gains a second one later, linking in that arm stops and says why.
- ***Search fields*** (`project_pedigree_import_search_fields`) - one or more fields on that instrument used to search
  for and display a row when linking a node (e.g. first name + last name). A radio, dropdown, yes/no or true/false
  field is shown and searched by its choice label (e.g. "Mother"), not its stored code, and an SQL field by its
  stored value. A checkbox field can't be used: it's left out of the search.

### Linking, editing and adding rows

Once configured, every node's edit form gains a **Linked Record** tab (added automatically by `open-pedigree`'s own
`record-link-provider` mechanism - not something this module's derived Questionnaire builds itself, and not something
you can reposition or omit from a hand-authored Questionnaire either; see
[Advanced mode](#advanced-mode-hand-authoring-the-questionnaire) below). The linked row's `@PEDIGREE_FIELD`-tagged
fields are shown there read-only: REDCap's own data-entry form is the only place they're edited, so the pedigree never
writes to REDCap.
The tab offers:

- ***Link to existing record*** - searches this record's rows of the configured instrument by the *Search fields*
  (server-side - no REDCap API token is ever exposed to the browser) and links the person to the row you pick. A
  family's person rows live on the same REDCap record as its pedigree, so only this record's rows are offered. If the
  person's position fixes their gender (e.g. they already have a partner), only rows with a compatible gender are
  shown, and the picker says so. The row's values come in with the link.
- ***Edit in REDCap*** (once linked) - opens the row in REDCap's own data-entry form, in a new window. When that window
  closes, the person is refreshed from the row, including any values cleared in REDCap. After *Save & Exit Form* or
  *Save & Exit Record* the window closes itself. *Save & Stay* and the *Save & Go to...* buttons leave it open for you
  to carry on; switching back to the pedigree editor refreshes the person anyway. Closing it without saving changes
  nothing.
- ***Create in REDCap*** (for a person not linked yet) - opens REDCap's form for a new row, the next instance on this
  record, in the same way. Save it with any of the form's save buttons. Once the window closes or moves on from the
  form (e.g. *Save & Go to Next Form*), the person is linked to the new row and its values are brought in; a window
  that moved on stays open as an ordinary REDCap window. The module checks with REDCap that you saved the row from
  that window, so a row someone else saved at the same instance number isn't linked by mistake. Close it without
  saving (or *Cancel*) and nothing is created. One new row at a time: while one is open on its form, the button
  brings that window back to the front.

**Rows changed in REDCap.** A person's values come in when they're linked, and when an *Edit in REDCap* window
closes. A row changed in REDCap any other way - on its form directly, by a data import, by another user - isn't
brought in by itself. So when the editor opens a saved pedigree, it checks every linked person's row (in one request)
against what the pedigree last took in from it. If any have changed, a notice says how many, and each of those people
gets an orange **!** mark on the diagram:

- ***Update*** brings their rows in, exactly as closing *Edit in REDCap* would: only what changed in REDCap changes,
  and values entered in the diagram are kept. It can be undone, and nothing is stored until you save the pedigree.
- ***Dismiss*** hides the notice and the marks and changes nothing. The check runs again the next time the pedigree is
  opened.

A value changed in the diagram isn't a change in REDCap, so it isn't reported. The notice also names people linked
to a row that no longer exists, and people linked to another record's row (for example after the record was
renamed); they aren't updated - link them again. The check is only made in the editor: nothing on the REDCap form
says a pedigree is out of date before it's opened.

A few rules apply:

- **Save the form once first.** A record doesn't exist in REDCap until its first save (an auto-numbered one's ID is
  only a guess until then), so on a new record these actions explain that and do nothing. Drawing and saving the
  diagram itself works as normal. If you save the form with the pedigree editor still open, close the editor and
  reopen it from the form.
- **Only this record's rows.** A person linked to another record's row (e.g. in a pedigree imported from elsewhere) is
  refused rather than opened; link them again to one of this record's rows.
- **Pop-ups.** The REDCap windows are pop-ups opened by your click. If the browser blocks one, the editor says so -
  allow pop-ups for your REDCap site.
- **Not on surveys.** Linking needs a logged-in REDCap user, so it isn't offered when the pedigree field is on a
  survey page.
- **Changes while a window is open.** If a person is moved, re-linked or deleted in the pedigree while their REDCap
  window is open, closing the window doesn't overwrite them, and the editor explains why.

### The `@PEDIGREE_FIELD` action tag

Tag a field on the linked repeating instrument with `@PEDIGREE_FIELD` to include it in the node-edit form. Untagged
fields are never included - this is opt-in, the same way `@PEDIGREE` marks the one field storing the diagram itself.
`@PEDIGREE_FIELD` is a distinct tag from `@PEDIGREE`; there's no collision between the two.

- **Bare `@PEDIGREE_FIELD`** - include the field as a plain custom item, labelled with its field label.
- **`@PEDIGREE_FIELD(mapsTo="<target>")`** - map the field's answer onto one of the pedigree's own built-in properties
  instead of a generic custom item. The field's REDCap type must match the target's expected item type, or the mapping
  is dropped (with a logged warning) and the field falls back to a plain item:

  | `mapsTo` target | expected REDCap field type | notes |
  |---|---|---|
  | `gender` | `radio`/`dropdown` (choice) | codes should be `M`/`F`/`U` - anything else is treated as `U` |
  | `given` | `text` (string) | first name |
  | `family` | `text` (string) | last name |
  | `identifier` | `text` (string) | external ID |
  | `birthDate` | `text`, validation `date_*` | |
  | `deceasedDateTime` | `text`, validation `date_*` | |
  | `lifeStatus` | `radio`/`dropdown` (choice) | codes: `alive`, `stillborn`, `deceased`, `miscarriage`, `unborn`, `aborted` |
  | `gestationAge` | `text`, validation `integer` | |
  | `carrierStatus` | `radio`/`dropdown` (choice) | codes: `''` (not affected), `carrier`, `affected`, `presymptomatic` |
  | `comments` | `notes` (text) | |
  | `childlessStatus` | `radio`/`dropdown` (choice) | codes: `childless`, `infertile` (anything else is cleared) |
  | `isAdopted` | `yesno`/`truefalse` (boolean) | adopted in (yes); no clears adopted in only. A yes/no field that has also recorded people adopted out will now draw them adopted in - change it to an `adoption` radio and recode those rows `out` |
  | `adoption` | `radio`/`dropdown` (choice) | codes: `in` (adopted in), `out` (adopted out); anything else is not adopted. Drawn with brackets; an adopted-in child's line from their parents is dashed |
  | `monozygotic` | `yesno`/`truefalse` (boolean) | |
  | `evaluated` | `yesno`/`truefalse` (boolean) | |
  | `lostContact` | `yesno`/`truefalse` (boolean) | |

- **`@PEDIGREE_FIELD(legend="<target>")`** - put the field's value on one of the pedigree's three colour-coded
  legends: `disorders`, `candidate_genes` or `hpo_positive`. The field must be a REDCap **ontology field**: a *Text Box*
  whose ontology search is set to a FHIR value set, through either
  [redcap_fhir_ontology_provider](https://github.com/aehrc/redcap_fhir_ontology_provider) or
  [advanced_fhir_ontology_provider](https://github.com/aehrc/redcap_advanced_fhir_ontology) (with a URL-type
  valueset). Each field gives the legend one entry, and several fields can feed the same legend - e.g. a
  *Primary condition* and an *Other condition* field, both `legend="disorders"`. If the field isn't an ontology field
  bound to a value set, the mapping is dropped (with a logged warning) and the field falls back to a plain item.

  Only the code is taken from the field: the pedigree editor looks the name up itself, through the module's
  terminology server (CSIRO Ontoserver, `https://tx.ontoserver.csiro.au/fhir`, by default), and the GA4GH export
  writes the code in the editor's code system for that legend. So **bind the field to a value set in that same code
  system**, which depends on *Default Terminology*:

  | Legend | *SnomedCT* | *HPO + omim* | *Custom* |
  |---|---|---|---|
  | `disorders` | SNOMED CT (`http://snomed.info/sct`) | OMIM (`http://www.omim.org`) | the custom disorder system |
  | `hpo_positive` | SNOMED CT (`http://snomed.info/sct`) | HPO (`http://purl.obolibrary.org/obo/hp.owl`) | the custom phenotype system |
  | `candidate_genes` | HGNC (`http://purl.bioontology.org/ontology/HGNC/hgnc.owl`) | HGNC (same) | the custom gene system |

  A code from another system gets no name (it's shown as the code) and is saved as text, without a code system.
  **Changing *Default Terminology* once pedigrees have been saved** keeps their values: a saved disorder, phenotype or
  gene coded in the old system is shown by its name, and saved again with its old code. It isn't looked up in the new
  terminology, though, so it can't be searched for there, and the same condition picked from the new terminology is a
  separate legend entry. Choose the terminology before entering data where you can.

  The value is read as the ontology providers store it by default: `code|system` (redcap_fhir_ontology_provider)
  or a bare code (advanced_fhir_ontology_provider). A field whose provider has a different code template (e.g.
  `${SYSTEM}|${CODE}`) gives wrong legend entries.
- **`@PEDIGREE_FIELD(geneResult="<gene field>")`** - make a `radio` or `dropdown` field the result for the gene in a
  `legend="candidate_genes"` field of the same row (*Tags only* mode). The result is drawn beside the gene (`BRCA1 +/−`)
  and saved with it, as a result chosen in the editor is (see [Gene results](#gene-results)); the field gets no item of
  its own in the node form. Its choice codes are read, not its labels:

  | Result | Choice code | or its LOINC answer code |
  |---|---|---|
  | Heterozygous | `heterozygous` | `LA6706-1` |
  | Homozygous | `homozygous` | `LA6705-3` |
  | Hemizygous | `hemizygous` | `LA6707-9` |
  | Heteroplasmic | `heteroplasmic` | `LA6703-8` |
  | Homoplasmic | `homoplasmic` | `LA6704-6` |
  | Positive, zygosity unknown | `positive` | `LA9633-4` (Present) |
  | Negative | `negative` | `LA9634-2` (Absent) |

  A choice with any other code means "not tested", with a logged warning. A row with no gene, or no result, gives no
  result. The pairing is by field: change the gene in REDCap and the result goes with the new gene, so hide the result
  until a gene is filled in (branching logic `[gene] <> ''`). A pairing that can't work is dropped with a logged
  warning, and the field shows as a plain item: no field of that name on the instrument, a field that isn't a
  `legend="candidate_genes"` ontology field, *Default + tags* mode (where the built-in Genes and their results are
  edited in the editor), a field that isn't single-choice, or a second result field for the same gene field.
- **`@PEDIGREE_FIELD(predicate="<name>")`** - layer a graph/app-state visibility condition onto the field, for cases
  `branching_logic` has no way to express (e.g. twin-group membership). Recognised predicates: `isFetus`,
  `hasRelationships`, `isProband`, `isRelatedToProband`, `hasToBeAdopted`, `isTwin`, `isTwinWithConsistentGender`,
  `canLinkRecord`, `canCreateNewRecord`, `canEditLinkedRecord`.

`mapsTo`/`legend`/`predicate` are independent and may be combined (`geneResult` stands alone), e.g. `@PEDIGREE_FIELD(mapsTo="gestationAge",predicate="isFetus")`.

**Defaults.** A tagged field's REDCap `@DEFAULT` comes into the pedigree with the person's REDCap row. *Create in
REDCap* opens REDCap's own form, which applies `@DEFAULT` as any new form does. Once the row is saved, its values,
the default included, are brought into the pedigree. The editor doesn't apply `@DEFAULT` to people without a row:
tagged fields show only what a linked row holds.

Field types with no reasonable mechanical translation (`calc`, `sql`, `file`, `slider`, `descriptive`) are skipped with
a logged warning rather than blocking derivation of the rest of the form.

A `section_header` on the instrument starts a new tab in the node-edit form; fields before the first section header
land in an implicit *General* tab.

Simple `branching_logic` - a single comparison or an AND-chain of comparisons against other `@PEDIGREE_FIELD`-tagged
fields on the same instrument (`[field] = 'value'`, `[field] > 18`, `[field] <> ''` for "has a value", ...) - is
translated into the field's visibility condition automatically. Values may be in single or double quotes. Anything outside that (OR chains, comparisons against fields elsewhere, checkbox-option syntax,
nested parentheses, or a comparison against a *mapped* field - a mapped field's value isn't visible to this mechanism)
is left untranslated: the field is always shown, and a warning is logged.

### Node-edit form source

A third project setting, ***Node-edit form source*** (`project_pedigree_questionnaire_mode`), controls how the whole
form is assembled from the above:

- **Tags only** (default) - the form is built entirely from `@PEDIGREE_FIELD`-tagged fields, grouped into tabs as
  described above, plus the *Linked Record* tab. Nothing else is included - no disorders/genes/phenotypes legend
  unless you tag fields for it (each tagged field adds one entry).
- **Default + tags** - starts from `open-pedigree`'s own built-in default form (name, gender, date of birth, the full
  disorders/genes/phenotypes legend with live terminology search, etc. - entered directly in the pedigree editor, not
  imported from REDCap) and adds a new tab for whatever `@PEDIGREE_FIELD`-tagged fields you've configured. This is the
  easiest way to get a fully-featured form with no manual Questionnaire authoring at all. The built-in legends stay
  editable for everyone, so a `legend=` tag is ignored in this mode (with a logged warning) and the field shows as a
  plain linked item.
- **Advanced** - you supply your own FHIR Questionnaire directly (see below). `@PEDIGREE_FIELD` tags are **not**
  scanned in this mode at all.

### Advanced mode: hand-authoring the Questionnaire

In *Advanced* mode, paste a complete FHIR Questionnaire into the ***Advanced: FHIR Questionnaire JSON*** project
setting - it's used exactly as written. This is the escape hatch for anything the derivation rules above can't
express: richer branching logic, a genuinely multi-valued disorders list built from several REDCap fields, custom
`enableWhen` conditions, whatever you need.

To link an item in your own Questionnaire to a REDCap field so it's still brought in from the linked row (by *Edit in
REDCap* and *Create in REDCap*), attach the same `questionnaire-redcap-source` extension the other two modes emit
automatically:

```json
{
  "linkId": "my_custom_linkid",
  "type": "string",
  "text": "Some field",
  "extension": [
    {
      "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-redcap-source",
      "extension": [
        { "url": "instrument", "valueString": "family_members" },
        { "url": "field", "valueString": "first_name" }
      ]
    }
  ]
}
```

`linkId` is used exactly as you write it - unlike the derived modes, nothing overrides it, so you can target a
reserved legend `linkId` directly. The referenced field's REDCap type is still read from the Data Dictionary at import
time (to interpret its raw value correctly), but `@PEDIGREE_FIELD` does not need to be present on it at all.

A few starting examples:

**A plain mapped field**, importing a REDCap text field's value as-is:

```json
{
  "linkId": "external_id",
  "type": "string",
  "text": "Identifier",
  "definition": "http://hl7.org/fhir/StructureDefinition/Patient#Patient.identifier",
  "extension": [
    { "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-field-mapping", "valueCode": "mapsToField" },
    {
      "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-redcap-source",
      "extension": [
        { "url": "instrument", "valueString": "family_members" },
        { "url": "field", "valueString": "external_id" }
      ]
    }
  ]
}
```

**A disorders legend**, fed by two REDCap ontology fields bound to a SNOMED CT value set (for *Default Terminology*
*SnomedCT*; one `questionnaire-redcap-source` extension per field). *Tags only* mode derives this from two fields
tagged `@PEDIGREE_FIELD(legend="disorders")`, plus the `questionnaire-linked-record-source` extension described below:

```json
{
  "linkId": "disorders",
  "type": "choice",
  "text": "Disorders",
  "repeats": true,
  "answerValueSet": "http://snomed.info/sct?fhir_vs=refset/32570581000036105",
  "extension": [
    { "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-field-mapping", "valueCode": "mapsToLegendCondition" },
    {
      "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-redcap-source",
      "extension": [
        { "url": "instrument", "valueString": "family_members" },
        { "url": "field", "valueString": "condition_primary" }
      ]
    },
    {
      "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-redcap-source",
      "extension": [
        { "url": "instrument", "valueString": "family_members" },
        { "url": "field", "valueString": "condition_secondary" }
      ]
    }
  ]
}
```

An Advanced-mode legend item can also have a `linkId` of its own (a custom legend, with the same
`questionnaire-field-mapping` extension). Its entries from REDCap are shown by their codes, since the pedigree
editor only looks names up for the three built-in legends.

**The Linked Record tab and its Link/Create-new/Edit buttons are not part of any Questionnaire, hand-authored or
derived.** `open-pedigree`'s own `record-link-provider` mechanism adds them automatically, entirely independent of
Questionnaire content, whenever a `recordLinkProvider` is configured (which this module always does once the
*Repeating instrument* setting above is set) - there is no extension to attach and no way to reposition or omit them
from an Advanced-mode Questionnaire.

To make one of your own hand-authored items render read-only and land on that same Linked Record tab (rather than
being independently editable on whichever tab you declared it under), also attach the generic
`questionnaire-linked-record-source` extension alongside `questionnaire-redcap-source` - the two are always attached
together by the derived modes above and should be here too:

```json
{
  "linkId": "external_id",
  "type": "string",
  "text": "Identifier",
  "definition": "http://hl7.org/fhir/StructureDefinition/Patient#Patient.identifier",
  "extension": [
    { "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-field-mapping", "valueCode": "mapsToField" },
    { "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-linked-record-source", "valueBoolean": true },
    {
      "url": "https://aehrc.github.io/open-pedigree/fhir/StructureDefinition/questionnaire-redcap-source",
      "extension": [
        { "url": "instrument", "valueString": "family_members" },
        { "url": "field", "valueString": "external_id" }
      ]
    }
  ]
}
```

The full built-in default Questionnaire (used verbatim by *Default + tags* mode) is a good, complete reference for
everything else a Questionnaire item can do - tabs, `enableWhen`, the other `mapsTo`/legend targets, etc. It's the
embedded module's `open-pedigree/dist/defaultQuestionnaire.json` file.


## Relationships in REDCap fields

REDCap's branching logic, calculations and reports can't look inside the pedigree's stored data, so the module can
also write the pedigree's relationships into ordinary REDCap fields. Each time the form holding the pedigree is saved
(on a data entry form or a survey), it writes:

- **one row of a *relationship instrument* per direct relationship** between two people linked to rows of the
  [linked instrument](#linking-pedigree-nodes-to-a-repeating-instrument) - a parent and their child, two partners
  (with or without children), two twins - saying who (their row numbers) and how (a KIN code, from the kinship code
  system of the [GA4GH pedigree FHIR IG](https://github.com/GA4GH-Pedigree-Standard/pedigree-fhir-ig));
- optionally, **each linked person's relationship to the proband** (`mother`, `grandparent_maternal`, ...), on their
  own row of the linked instrument.

These fields belong to the module: they're recomputed from the pedigree on every save, and anything typed into them is
overwritten. Give each of them the `@READONLY` action tag so nobody tries, and don't use a field people fill in (such as
a `@PEDIGREE_FIELD`): the module refuses one. The module never changes any other field, and never changes the
project's design. Its writes are made for whoever saved the pedigree, and show under their name on the *Logging* page,
whether or not they could edit those instruments themselves: the fields follow from the pedigree, which they can edit.
A locked (or e-signed) relationship row is never deleted.

Only a pedigree in the **GA4GH** storage format can be read (the other formats don't say which person is linked to
which row; *fhir_v1* also works, since it saves in the GA4GH format). If the saved pedigree can't be read - another format, or corrupt - nothing is changed, and the reason is
written to the module's log (*External Modules* > *View Logs*). An empty pedigree field (nothing drawn yet) changes
nothing either, without a log entry.

### Setting it up

1. Add a **relationship instrument** with three fields, and make it a repeating instrument in the same event as the
   linked instrument (*Project Setup* > *Repeating Instruments and Events*):

   | Field | Type | What the module writes |
   |---|---|---|
   | person A | *Text Box* (integer) | the first person's row number - the parent, for a parent relationship |
   | person B | *Text Box* (integer) | the second person's row number - the child, for a parent relationship |
   | relationship type | *Drop-down List* | what person A is to person B |

   The relationship type's choices (REDCap's choice codes can't contain a `:`, so `KIN:027` is stored as `KIN_027`):

   ```
   KIN_027, Biological mother (KIN:027)
   KIN_028, Biological father (KIN:028)
   KIN_003, Biological parent (KIN:003)
   KIN_022, Adoptive parent (KIN:022)
   KIN_026, Partner (KIN:026)
   KIN_048, Separated partner (KIN:048)
   KIN_030, Consanguineous partner (KIN:030)
   KIN_049, Separated consanguineous partner (KIN:049)
   KIN_009, Twin (KIN:009)
   KIN_010, Monozygotic twin (KIN:010)
   KIN_011, Polyzygotic twin (KIN:011)
   ```

   A *Text Box* works too, and then holds the code itself (`KIN:027`).

   A parent relationship has the parent as person A (`KIN_027`: person A is person B's biological mother). Partners and
   twins are stored once, with the lower row number as person A. A relationship with someone who isn't linked to a row
   of this record has no row. A useful custom label for the repeating instrument is
   `[person_a] to [person_b]: [relationship_type]`.

2. Optionally, add a **relationship to proband** field to the linked instrument: a *Drop-down List* (or *Radio
   Buttons*, or a *Text Box*) with these choices:

   | Code | Meaning |
   |---|---|
   | `proband` | the pedigree's proband |
   | `mother`, `father` | the proband's parents (an adoptive parent included) |
   | `sibling` | has the same parents as the proband, or is the proband's twin |
   | `half_sibling_maternal`, `half_sibling_paternal` | shares only the proband's mother / father |
   | `child` | the proband's child |
   | `partner` | the proband's own partner |
   | `grandparent_maternal`, `grandparent_paternal` | a parent of the proband's mother / father |
   | `aunt_uncle_maternal`, `aunt_uncle_paternal` | another child of those grandparents |
   | `cousin_maternal`, `cousin_paternal` | a child of those aunts and uncles |
   | `niece_nephew` | a child of the proband's sibling or half-sibling |
   | `grandchild` | a child of the proband's child |
   | `other` | anyone else connected to the proband: in-laws, step-parents, an aunt or uncle by marriage, ... |

   The relationship is worked out over the whole pedigree, so it can go through people who aren't linked: a linked
   grandmother is `grandparent_maternal` even if the mother between them has no row. A person who isn't connected to
   the proband gets no value, and so does a row whose person isn't in the pedigree (or isn't linked) any more - its
   value is cleared, and the row itself is kept. When one person fits more than one code (in a family with
   consanguinity), the first in the table wins. When a code isn't among the field's choices, `other` is written if it
   is one, and otherwise nothing (and the module logs why).

3. In the module's project settings, set the *Relationships* settings: the `@PEDIGREE` field to read, the relationship
   instrument and its three fields, and (optionally) the relationship to proband field. The module refuses to save
   them if the relationship instrument doesn't repeat in the linked instrument's event, a field isn't on the
   instrument it belongs to or is the wrong type (as in the tables above), the `@PEDIGREE` field is on the linked or
   relationship instrument, or on a form that repeats or is in more than one event of an arm (each record needs one
   pedigree to read), or the *Storage Format* isn't GA4GH (or
   *fhir_v1*). Nothing is written until all the required ones are set; clearing them stops the writes
   (rows already written stay, and can be deleted by hand).

### When it runs

On every save of the pedigree's form: *Save & Exit*, *Save & Stay*, a survey page's *Next* or *Submit*, and so on.
When the relationships haven't changed, nothing is written, so an ordinary save doesn't add to the *Logging* page.
When they have, only the difference is written: rows for new relationships are added, then rows for relationships no
longer in the pedigree are deleted, and the rest keep their row numbers. If REDCap refuses the new rows - say a choice
was removed from the relationship type field - nothing is deleted, and the module logs why. A problem that lasts is
logged once, not on every save. If people in the pedigree are linked, but none to a row of this record (e.g. after the
record was renamed), nothing is changed either, and the module logs it: re-link them to put the relationships back.

REDCap doesn't run modules for a **data import or an API save**, so a pedigree changed that way (or a whole project
imported from XML with an older module version) has its relationships brought up to date the next time its form is
saved.

## Example projects

Each example is a REDCap project XML you can import, with made-up people and families, and a list of the module
settings to apply afterwards (REDCap's project XML doesn't carry module settings). The XML files were exported from
REDCap 16.0.32 and haven't been tested on earlier versions; each has a `data-dictionary.csv` beside it with its
instruments alone.

- [Family registry (ADA2)](#family-registry-ada2) - linking people to a repeating instrument in a longitudinal project,
  and relationships written into REDCap fields.
- [Legends and terminology](#legends-and-terminology) - ontology fields feeding the pedigree's disorders, candidate genes
  and phenotypes legends, in a classic (non-longitudinal) project.
- [Form logic and Advanced questionnaire](#form-logic-and-advanced-questionnaire) - REDCap branching logic carried into
  the node form, checkbox codes REDCap renames in exports, and a hand-authored Questionnaire for *Advanced* mode.
- [Storage and upgrade](#storage-and-upgrade) - storage formats, compression, and what a site upgrading from before
  1.0.0 sees: a legacy *fhir_v1* pedigree, and a field still tagged `@PEDIGREE_HPO`.
- [Multi-arm and relationship edges](#multi-arm-and-relationship-edges) - linking and relationship rows in a project
  with two arms, with no relationship-to-proband field, and what happens to locked rows and renamed records.

### Family registry (ADA2)

[`documentation/example-project/`](documentation/example-project/) holds a project you can import to see the linking
at work: an illustrative registry for a rare inherited condition (ADA2 deficiency), with three fictional families. The
people, and the registry itself, are made up for this example; it's modelled on the kind of data a rare-disease registry
collects, and isn't any organisation's project.

**What it shows**

- A longitudinal project. The *Enrolment* event holds *Participant enrolment*, *Family history* (with the diagram field,
  `@PEDIGREE=HIDE_TEXT` so the form shows the diagram without its box of stored data) and *Family members*, which repeats in that event only, as linking requires. *Follow up 12m* and
  *Follow up 24m* hold a *Clinical follow-up* form.
- *Family members* uses `@PEDIGREE_FIELD` with `mapsTo` for first and last name, sex, date of birth, adoption (in or out), vital
  status, date of death, ADA2 status (carrier status: affected / carrier / pre-symptomatic) and tested. Relationship,
  ADA2 variants, ADA2 enzyme activity and *Notes about this person* are linked but unmapped, and *Contact notes* has no
  tag, so it never reaches the diagram.
- [Relationships in REDCap fields](#relationships-in-redcap-fields): *Family relationships* repeats in the *Enrolment*
  event too, with a row per relationship between linked people, and *Family members* has a read-only *Relationship to
  the participant (from the pedigree)* beside the hand-entered *Relationship*. Both are written by the module when a
  pedigree is saved; in records 1 and 3 the computed relationship matches the hand-entered one (the proband's code is
  `proband` where the hand-entered field says `participant`), and aunt Beth, who isn't drawn, has none.
- Three families, one per record:
  - **Record 1, the Example family** - complete. All nine people are linked to their rows, including two grandparents
    whose rows were made with *Create in REDCap*.
  - **Record 2, the Sample family** - rows entered, no pedigree yet: draw one and link each person.
  - **Record 3, the Demo family** - a partial pedigree. Noah's older sister is drawn but has no row yet (try *Create in
    REDCap*), and aunt Beth has a row but isn't drawn.

![The Example family's pedigree: three generations, every person linked to their Family members row](documentation/example-project/pedigree-example-family.png)

Maya's (the participant's) *Linked Record* tab, with the values from her row:

![Maya's Linked Record tab: the actions, then her row's fields under the instrument's section headers](documentation/example-project/linked-record-tab.png)

**Importing it**

1. *New Project* > *Upload a REDCap project XML file (CDISC ODM format)*, and choose
   `documentation/example-project/pedigree-editor-example.REDCap.xml`.
2. On the new project's *External Modules* page, enable the Pedigree Editor module (unless it's enabled for all
   projects).
3. Configure the module - REDCap's project XML doesn't carry module settings:
   - *Repeating instrument*: `family_members`
   - *Search fields*: `first_name`, `last_name`, `relationship`
   - *Node-edit form source*: *Tags only*
   - *Storage Format*: *GA4GH - Recommended Format*
   - *Compress Data*: *Compress Large Diagrams >65K* - record 1's pedigree is over the field's size
     limit, so without compression its diagram would be dropped the next time it's saved.
   - *Relationships*: read from `pedigree_diagram`; relationship instrument `family_relationships`, with `person_a`,
     `person_b` and `relationship_type`; relationship to proband `relationship_to_proband`.

   Set *Storage Format* and *Compress Data* here rather than relying on the system settings, which may be unset.

This example needs no other module, so it has no legend fields; the [Legends and terminology](#legends-and-terminology)
example shows them. To add the instruments to an existing project from `data-dictionary.csv`, the events and the
repeating setup need setting up by hand. Record 1's pedigree is stored compressed, since it's over the field's size
limit.

### Legends and terminology

[`documentation/example-legends/`](documentation/example-legends/) holds a fictional inherited-cardiomyopathy family
clinic. Each relative's conditions, gene and main clinical feature are REDCap ontology fields, searched through
[redcap_fhir_ontology_provider](https://github.com/aehrc/redcap_fhir_ontology_provider) on CSIRO's Ontoserver, and
feed the pedigree's legends once the relative is linked.

**What it shows**

- A classic (non-longitudinal) project: *Family history* holds the diagram field (`@PEDIGREE=HIDE_TEXT,COMPRESS_LARGE`,
  so both families' pedigrees, each over the field's size limit, are stored compressed whatever the project's
  *Compress Data* setting) and *Relatives* repeats, one row per relative, so linking works without events too.
- *Relatives* maps first and last name, sex, date of birth and carrier status with `mapsTo`, and has four ontology
  fields tagged with [`@PEDIGREE_FIELD(legend=...)`](#the-pedigree_field-action-tag):
  - *Primary condition* and *Other condition* - SNOMED CT (`http://snomed.info/sct?fhir_vs=refset/32570581000036105`),
    both `legend="disorders"`, so a person with two conditions shows both;
  - *Gene with a variant* - HGNC (`http://www.genenames.org`), `legend="candidate_genes"`, with its result in *Zygosity*
    (a radio tagged `geneResult="gene"`, shown once a gene is filled in), drawn beside the gene;
  - *Main clinical feature* - SNOMED CT (`http://ga4gh.org/fhir/ValueSet/phenotype`), `legend="hpo_positive"`.

  *Clinic notes* has no tag, so it never reaches the diagram.
- Two families, both drawn with every person linked:
  - **Record 1, the Ashby family** - hypertrophic cardiomyopathy and MYBPC3. Mark has two conditions (hypertrophic
    cardiomyopathy and atrial fibrillation); his son Owen carries the variant with no condition (pre-symptomatic).
  - **Record 2, the Brook family** - dilated cardiomyopathy and TTN; Theo's sister Nina carries the variant
    (pre-symptomatic; her zygosity wasn't reported, so her result is *positive, zygosity unknown*). Every carrier's
    gene is drawn with its result, e.g. `TTN +/−` for Theo.

![The Ashby family's pedigree with its disorders, candidate genes and phenotypes legends](documentation/example-legends/legends-ashby-family.png)

**Importing it**

1. *New Project* > *Upload a REDCap project XML file (CDISC ODM format)*, and choose
   `documentation/example-legends/pedigree-editor-example-legends.REDCap.xml`.
2. Make sure redcap_fhir_ontology_provider is installed with *FHIR API URL* `https://tx.ontoserver.csiro.au/fhir`
   (Control Center), and enable both it and the Pedigree Editor module on the new project before using it: the
   ontology fields keep their value sets through the import, but are only searchable, and only feed the legends, with
   the provider enabled. Names for values that aren't saved in a pedigree yet are looked up through the Pedigree
   Editor's own *Ontology Server URL* system setting, so that needs to be a FHIR terminology server that knows SNOMED
   CT and HGNC (Ontoserver, the default, does).
3. Configure the Pedigree Editor module:
   - *Repeating instrument*: `relatives`
   - *Search fields*: `first_name`, `last_name`, `relationship`
   - *Node-edit form source*: *Tags only*
   - *Default Terminology*: *SnomedCT*
   - *Storage Format*: *GA4GH - Recommended Format*
   - *Compress Data*: *Compress Large Diagrams >65K* (the diagram field's own `COMPRESS_LARGE` does this for it too)

To add the instruments to an existing project from `data-dictionary.csv` instead, make *Relatives* a repeating
instrument by hand.

The values are stored the way redcap_fhir_ontology_provider stores them by default (`code|system`). The legends use
the code; the system is ignored, so a bare code works too.

**Try this**

- **A row changed in REDCap.** Give Ruth Ashby a carrier status (or another condition) on her *Relatives* row - not
  through the pedigree editor - and save it. Open the Ashby family's pedigree: the editor says one person's linked
  record has changed, and Ruth has an orange **!** mark. *Update* brings the change in; close without saving to leave
  the pedigree as it was, and put Ruth's row back.
- **Node-edit form source *Default + tags*.** The editor's own legends are used, editable in the editor, and the
  `legend=` tags are ignored: the four fields become ordinary linked items, and each time the editor opens, the web
  server's PHP error log gets one warning per field (`... but the built-in form already has that legend in "default +
  tags" mode ...`). A pedigree keeps the legend entries it already has.
- ***Default Terminology* HPO + omim** - shows what changing the terminology does to pedigrees already saved. The
  stored SNOMED CT disorders and phenotypes don't belong to the HPO terminology's code systems, so the legends show
  them by name only (e.g. *Hypertrophic cardiomyopathy*), and they can't be searched for in the pickers. Saving keeps
  their SNOMED CT codes, so set it back to *SnomedCT* and the legends are as before. The genes are unaffected, as HGNC
  is used either way. This is why the terminology is best chosen before data is entered.
- ***Default Terminology* Custom**, set up as SnomedCT is (the setting's help lists each value): *Disorder Code
  System* `http://snomed.info/sct` with *Disorder Value Set* `http://snomed.info/sct?fhir_vs=refset/32570581000036105`;
  *Phenotype Code System* `http://snomed.info/sct` with *Phenotype Value Set* `http://ga4gh.org/fhir/ValueSet/phenotype`;
  *Gene Code System* `http://purl.bioontology.org/ontology/HGNC/hgnc.owl` with *Gene Value Set*
  `http://www.genenames.org`; and each *Regex* `[0-9]+`. The legends show the same as with SnomedCT.

### Form logic and Advanced questionnaire

[`documentation/example-form-logic/`](documentation/example-form-logic/) holds a fictional inherited hearing-loss
clinic. The branching logic on its *Relatives* form decides which items each linked person's node form shows, and
[`questionnaire.json`](documentation/example-form-logic/questionnaire.json) is an *Advanced* mode Questionnaire over the
same fields.

**What it shows**

- A classic project: *Family history* holds the diagram field (`@PEDIGREE=HIDE_TEXT`) and *Relatives* repeats, one row
  per relative. Name, sex and date of birth are mapped with `mapsTo`; the other fields are linked but unmapped, and
  *Clinic notes* has no tag.
- Branching logic of each kind the module [translates into the node form](#the-pedigree_field-action-tag):
  - an equality - *Type of hearing loss* and *Age at onset* show if `[hearing_status] = 'loss'`;
  - "is empty" - *Hearing not recorded yet: why?* shows if `[hearing_status] = ''`;
  - "has a value" - *Onset notes* shows if `[age_at_onset] <> ''`;
  - an AND-chain - *Genetic test result* shows if `[genetic_test] = '1' and [hearing_status] = 'loss'`.

  *Why not tested?* (`[genetic_test] = '0' or [genetic_test] = ''`) is an OR-chain, which isn't translated, so it's
  always shown.
- *Features noted* (under *Other features*) is a checkbox field with the option codes `1`, `2`, `A` and `-1`. REDCap
  renames the last two in exports (`other_features___a`, `other_features____1`); they still come through ticked on the
  node form.
- Two families:
  - **Record 1, the Carver family** - drawn, with every person linked. Ella (the proband) has hearing loss and a
    pathogenic result, so everything but the "why?" item is shown, with tinnitus (`A`) ticked; her father Tom wasn't tested, so his test result is hidden and his reason shown, with "Not
    known" (`-1`) ticked; her mother Rose has normal hearing, so the hearing-loss items and her (tested) result are
    hidden; her brother Sam's hearing isn't recorded, so he has the "why?" item instead.
  - **Record 2, the Dunn family** - rows entered, no pedigree yet: draw one and link each person (or use it for the
    *Advanced* step below).

Tom's node form - the test result hidden, *Why not tested?* shown, and *Not known* ticked:

![Tom Carver's node form: the hearing-loss items shown, his test result hidden and his reason for not testing shown](documentation/example-form-logic/node-form-branching.png)

**Importing it**

1. *New Project* > *Upload a REDCap project XML file (CDISC ODM format)*, and choose
   `documentation/example-form-logic/pedigree-editor-example-form-logic.REDCap.xml`.
2. Enable the Pedigree Editor module on the new project.
3. Configure the module:
   - *Repeating instrument*: `relatives`
   - *Search fields*: `first_name`, `last_name`, `relationship`
   - *Node-edit form source*: *Tags only*
   - *Default Terminology*: *SnomedCT*
   - *Storage Format*: *GA4GH - Recommended Format*
   - *Compress Data*: *Compress Large Diagrams >65K*

Each time the editor opens, the web server's PHP error log gets one notice for the OR-chain - this is expected:

```
[redcap_pedigree_editor] Questionnaire derivation (project N): Field "not_tested_reason": branching_logic "[genetic_test] = '0' or [genetic_test] = ''" contains an OR chain (only AND-chains are supported) — deriving field with no enableWhen (always visible)
```

**Try this**

- **Change a row from the node form.** Use *Edit in REDCap* on Sam, give him a hearing status and save the row: his
  node form now hides *Hearing not recorded yet: why?* and shows the items for that status.
- **Clear a value in REDCap.** Use *Edit in REDCap* on Tom, empty *Why not tested?* and *Save & Exit Form*: when the
  window closes, his node form's *Why not tested?* is empty too - a value cleared in REDCap is cleared on the person,
  not left as it was.
- **Link before the record is saved.** *Add / Edit Records* > *Add new record*, open the new record's *Family
  pedigree* and try *Link to existing record*: the editor says *Save this form first* and does nothing, since the
  record doesn't exist in REDCap yet. Drawing still works; once the form is saved and the editor reopened, *Link to
  existing record* opens the search (empty for this new family until it has *Relatives* rows - or use *Create in
  REDCap*).
- ***Advanced* mode with `questionnaire.json`.** Paste the file into *Advanced: FHIR Questionnaire JSON* and set
  *Node-edit form source* to *Advanced*. Then draw record 2 (the Dunn family) and link each person:
  - the *Personal* tab has the Questionnaire's own items: a *Link to a relative's row* button (`invokesAction`
    `linkRecord`, shown by the `canLinkRecord` predicate - the same action as *Link to existing record*, placed where
    the Questionnaire wants it) and *Prenatal notes*, shown only for a fetus (`isFetus`);
  - the *Linked Record* tab has the items read from the row, under the Questionnaire's *Personal*, *Hearing*, *Genetic
    testing* and *Other features* groups;
  - *Type of hearing loss* is the pedigree's disorders legend, shown for hearing loss only as in REDCap (`mapsToLegendCondition`, filled from the row's
    `diagnosis` through `questionnaire-redcap-source`), so Leo's conductive hearing loss is a SNOMED CT-coded
    disorder;
  - *Genetic test result* is an Observation (LOINC 51968-6) and *Hereditary hearing loss* a fixed-code Condition
    (SNOMED CT 788953003), both in the stored GA4GH data once the pedigree is saved. Leo's result is a VUS, so to see the Condition use
    *Edit in REDCap* on him, set *Genetic test result* to *Pathogenic* and *Hereditary hearing loss confirmed?* to
    *Yes*, and save the row (the node form's linked items are read-only);
  - *Why not tested?* is shown or hidden by an `enableWhen` with `enableBehavior` `any` - the OR the branching logic
    couldn't express.

  Record 1's people were linked under *Tags only*, so their stored answers belong to that mode's Questionnaire and
  their node forms come up empty in *Advanced*: link them again to bring their rows in.

### Storage and upgrade

[`documentation/example-storage/`](documentation/example-storage/) holds a classic project with one form, *Family
history*, and three diagram fields, with no linking: it's about how pedigrees are stored, and what changes for a site
upgrading to 1.0.0.

**What it shows**

- *Pedigree* (`@PEDIGREE=SHOW_TEXT`) is stored the project's way - GA4GH, always compressed (`GZ:` followed by the
  compressed data).
- *Pedigree (never compressed)* (`@PEDIGREE=SHOW_TEXT,NEVER_COMPRESS`) overrides the project's *Compress Data* for that
  field, so its GA4GH JSON is readable. It also shows the size limit at work: uncompressed, even a seven-person GA4GH
  pedigree is over the field's limit (about 65K), so it's stored without its diagram image, and once the form is saved
  and reopened it shows a placeholder instead of the diagram. The pedigree itself is all there, and opens in the editor
  as usual.
- *Pedigree (tagged @PEDIGREE_HPO before 1.0.0)* is tagged `@PEDIGREE_HPO`, which 1.0.0 no longer recognises, so it's a
  plain notes field showing the stored text.
- Three families:
  - **Record 1, the Fenwick family** - the same three-generation family drawn in both of the first two fields.
  - **Record 2, the Example family** - *Pedigree* holds a pedigree saved in the legacy *fhir_v1* format by version
    0.3.2 (open-pedigree's own test fixture of the [ADA2 example](#family-registry-ada2)'s family). It opens, and is
    saved in the GA4GH format the next time it's saved.
  - **Record 3, the Upgrade family** - the same legacy pedigree in the `@PEDIGREE_HPO` field, as a site that hasn't
    re-tagged its field would see it.

![Record 1's form: the compressed pedigree with its diagram, the never-compressed one with a placeholder, and the old-tag field as a plain notes box](documentation/example-storage/storage-fields.png)

**Importing it**

1. *New Project* > *Upload a REDCap project XML file (CDISC ODM format)*, and choose
   `documentation/example-storage/pedigree-editor-example-storage.REDCap.xml`.
2. Enable the Pedigree Editor module on the new project.
3. Configure the module:
   - *Default Terminology*: *HPO + omim* - the legacy pedigree's terms are OMIM and HPO codes
   - *Storage Format*: *GA4GH - Recommended Format*
   - *Compress Data*: *Always compress*

When record 2's pedigree is opened, Maya's gene and phenotype are named (ADA2, Seizure) and saved coded again. Her
disorder, OMIM 615688, isn't in Ontoserver's OMIM, so it's shown and saved as its code, as text. Opening it also logs
lookup errors in the browser's console for that code and for the *affected* status; they're expected.

**Try this**

- **Upgrade the old-tag field.** In the Online Designer, change *Pedigree (tagged @PEDIGREE_HPO before 1.0.0)*'s
  action tag to `@PEDIGREE` (*Default Terminology* is already *HPO + omim*, as `@PEDIGREE_HPO` used to force): record
  3's legacy pedigree now shows as a diagram, and opens.
- **Storage formats.** Set *Storage Format* to *PED*, *PEDX*, *DADA2*, *DADA2X* or *Open-pedigree internal format*,
  with *Compress Data* *Never compress* so the stored text is readable, and draw a pedigree on a new record:
  - *PED* stores a line per person (`OPENPED 1 2 3 1 -9`: family, person, father, mother, sex, affected) and *DADA2*
    the same with an extra column; neither keeps names, dates or a diagram image, so the form shows a placeholder;
  - *PEDX* and *DADA2X* wrap the same lines in XML with the diagram's SVG image;
  - *internal* stores open-pedigree's own graph JSON, with names and dates but no diagram image.

  Records 1 and 2 hold GA4GH and legacy data, which none of these formats can read: the editor shows an *Error
  importing pedigree* (or *Error loading pedigree*) alert, then opens empty with the template picker, and **saving would
  replace the pedigree**. Close the editor without saving, and set the format back to *GA4GH* afterwards.
- **Compression.** With *Compress Data* *Never compress*, a newly saved pedigree is stored as readable JSON, without its
  diagram image once it's over the limit; with *Compress Large Diagrams >65K*, it's compressed only then.
- **Allow manual entry** (administrators only). Unless the system's *Allow Manual Entry* is on, the stored text is
  read-only on the form; tick the project's *Allow manual entry* and it can be typed into. Only an administrator should
  ever do that - the text must stay a valid pedigree in the project's storage format.

### Multi-arm and relationship edges

[`documentation/example-multi-arm/`](documentation/example-multi-arm/) holds a fictional familial
hypercholesterolaemia cascade-screening study with two arms: *Index families*, and *Referred relatives* who come to the
study through a relative elsewhere. Each record has its own pedigree, linked *Members* rows and
[relationship rows](#relationships-in-redcap-fields), in its arm's first event.

**What it shows**

- A longitudinal project with two arms, each with a first event holding *Family History* (the diagram field,
  `@PEDIGREE=HIDE_TEXT`), *Members* and *Relationships* (both repeating, in that event only), and a *Review 12m*
  event:
  - arm 1, *Index families*: *Enrolment* and *Review 12m*;
  - arm 2, *Referred relatives*: *Referral* and *Review 12m*.

  Linking needs the linked instrument to repeat in only one event per arm; each arm's search, import and relationship
  rows use that arm's own event, since a record belongs to one arm.
- *Members* maps first and last name, sex, date of birth and familial hypercholesterolaemia status (carrier status:
  affected / carrier / pre-symptomatic). *Role in the study* and *LDL cholesterol* are linked but unmapped, and
  *Screening notes* has no tag.
- *Relationships* is filled by the module, but there's no relationship-to-proband field: it's optional.
- Two families, both drawn with every person linked:
  - **Record 1, the Hale family** (arm 1) - Ruth, the index case, her parents and brother, her partner and their
    daughter: eight relationship rows (six parent-child, two partnerships).
  - **Record 2, the Quinn family** (arm 2) - Lena, referred, with her parents and brother: five relationship rows.

Record 2's home page - its rows, and the relationship rows the module wrote, in arm 2's *Referral* event:

![Record 2's home page in arm 2: four Members rows and five Relationships rows in the Referral event](documentation/example-multi-arm/arm-2-record-home.png)

**Importing it**

1. *New Project* > *Upload a REDCap project XML file (CDISC ODM format)*, and choose
   `documentation/example-multi-arm/pedigree-editor-example-multi-arm.REDCap.xml`.
2. Enable the Pedigree Editor module on the new project.
3. Configure the module:
   - *Repeating instrument*: `members`
   - *Search fields*: `first_name`, `last_name`, `role`
   - *Node-edit form source*: *Tags only*
   - *Storage Format*: *GA4GH - Recommended Format*
   - *Compress Data*: *Compress Large Diagrams >65K*
   - *Relationships*: read from `family_pedigree`; relationship instrument `relationships`, with `person_a`,
     `person_b` and `relationship_type`; leave the relationship to proband field empty.

REDCap's project XML doesn't carry locked records, so locking is a "try" step below.

**Try this**

- **A locked row is kept.** On record 1, lock the *Relationships* row `2 to 4: Biological father (KIN:028)` (Victor
  to Felix; open it and tick *Lock this instrument?*, which needs the *Lock/Unlock Records* user right). Then delete
  Felix from the pedigree and save the *Family History* form: Joan's row to Felix is deleted, but the locked one stays,
  and the module's log (*External Modules* > *View Logs*) says
  `Relationship row N no longer in the pedigree is locked, so kept.`
- **Rename a record.** *Choose action for record* > *Rename record* on record 2, then open and save its pedigree:
  every person is still linked to a row of record `2`, which no longer exists, so no relationship row changes and the
  log says `Relationships were not updated: the pedigree's people are linked, but none to a "members" row of this
  record (was the record renamed?).`
- **Re-link them.** Link each person in the renamed record to their row again and save: the relationship rows follow
  the pedigree again (delete Jonah and save, and his two rows go).

# Upgrade Issues

Version 0.3 of this plugin stores data using the fhir format developed by GA4GH (Global Alliance for Genomics and Health).
Information on the proposed format can be found https://github.com/GA4GH-Pedigree-Standard/pedigree-fhir-ig
This is a different format to ealier version of the plugin.

Versions of the module before v0.3 use a different FHIR based representation, referred to as `Legacy FHIR` (*fhir_v1*).
The open-pedigree editor reads both formats when *Storage Format* is *fhir_v1* or *GA4GH* (the PED, DADA2 and internal
formats can't read it), and saves a pedigree opened from the old format in the new one, so opening and saving a diagram moves it into the new format. (From v0.4 until 1.0.0 the
bundled editor could neither read nor write the old format.)

The open-pedigree editor has three different lookups which are queried from a FHIR terminology server.
These are in the clinical tab of a person and are disorders, genes and phenotypic features. For versions
before v0.3, these lookups are made from web browser to the FHIR terminology server. In v0.3 this was
changed to go via redcap. This change was made to allow the use of a terminology server which requires
authentication. Along with this change, the default Fhir server changed from 
`https://genomics.ontoserver.csiro.au/fhir` to `https://r4.ontoserver.csiro.au/fhir`. This also meant
some changes in the FHIR valuesets used. This may mean that opening a previously saved diagram may have
problems reloading the disorder, genes and phenotypic features fields. In version 0.5 these defaults were changed again
to use `https://tx.ontoserver.csiro.au/fhir` along with the corresponding code systems and value sets found on this server.

**open-pedigree 2.0.0 (this version): resolvable FHIR definition URLs.** open-pedigree's own FHIR extensions and
definitions moved from `https://github.com/aehrc/open-pedigree/...` (which never resolved) to
[`https://aehrc.github.io/open-pedigree/fhir/`](https://aehrc.github.io/open-pedigree/fhir/), where each one is
described; the module's Questionnaires use the new URLs too. The old URLs are no longer read. This only affects
pedigrees saved by module 1.0.0 or 1.1.0 (versions up to 0.4 used none of these URLs): reopened, they lose their
fetus dates of death, the adoption of a person with no parents in the pedigree, and their links to repeating-instrument
rows. An advanced-mode Questionnaire that still uses an old URL is refused when the module settings are saved, naming
the URL to use. `scripts/rewrite-fhir-urls.js <file>...` rewrites a project's XML or a data export to the new URLs
(compressed values included) before it is imported again.

**Redirects from the Ontology Server are no longer followed by default.** Earlier versions followed up to 10 HTTP
redirects from the Ontology Server and the OAuth2 token endpoint, to any host, taking the access token or client
credentials with them. Now a redirect is a failed request unless *Follow HTTP redirects from the Ontology Server and
token endpoint* is ticked. A site whose server redirects (for example from `http://` to `https://`, or to a new path)
will find lookups in the editor failing after the upgrade, with an error saying an administrator needs to check the
Ontology Server settings. Saving the module settings names where the redirect points: enter that URL (the better fix), or
tick the setting. The editor also now gets the server's response re-encoded, so markup in a display name can't run as
script, and a response that isn't JSON is an error rather than being passed on.

**TLS certificates from the Ontology Server are now checked.** Earlier versions, like REDCap itself, accepted any
certificate from the Ontology Server and the OAuth2 token endpoint: expired, self-signed, or for another host, so
anyone on the network path could receive the client secret and access tokens and answer lookups with codes of their
choosing. Now the certificate and its host name must verify, unless *Skip TLS certificate checks for the Ontology
Server and token endpoint* is ticked. A site whose server has a self-signed or internal certificate will find lookups
in the editor failing after the upgrade, with an error saying the certificate could not be verified. Saving the module
settings says so too. The better fixes are a certificate from a public certificate authority, or adding your
certificate authority to PHP's CA bundle (`curl.cainfo` and `openssl.cafile` in `php.ini`); tick the setting only if
neither is possible.

**Which CA certificates are trusted.** A certificate is checked against the web server's own CA store first (PHP's
`curl.cainfo` / `openssl.cafile`, or the operating system's). If that store can't verify it, or can't be loaded, and
REDCap's Control Center "CA certificates" setting says to use the bundle of CA certificates included in REDCap (the
default), the request is sent once more checking against REDCap's bundle, the one REDCap's own FHIR/EHR features use.
So an internal certificate authority keeps working when it is in the web server's store, and a server whose own store
is missing or out of date can still check public certificates. The second try is made only when the first failed
before the request was sent (not after a redirect), and only within the module's timeout. The PHP error log notes,
once a session for each server, when only REDCap's bundle could verify a certificate.

**Requests through REDCap's proxy.** Requests to the Ontology Server and token endpoint go through the proxy set in
REDCap's Control Center as REDCap's own do. On REDCap 17.6 and later that includes "Use the configured proxy for
same-host requests?": when it is Yes, an Ontology Server on the REDCap server's own host is reached through the proxy
too. On earlier versions, as before, a request goes through the proxy unless its host is the REDCap server's own.

**Refused requests and tokens.** Any status of 400 or above from the Ontology Server or token endpoint is now a failed
request (before, only 404, 407 and 5xx were, so a 401 from `/metadata` passed the settings check, and a refused
lookup's answer went to the editor as if it were a result). The settings check names the status. With OAuth2 client
credentials, a lookup is no longer sent when no access token could be obtained; the editor's error says an
administrator needs to check the settings. The settings check now gets the token first and sends it with its
`/metadata` request, as lookups do, so a server that protects `/metadata` passes. A token endpoint that answers a POST with a 303 now gets a GET, as HTTP
defines.

**A token the Ontology Server stops accepting is replaced.** The OAuth2 access token is kept for the session until
shortly before it expires. If the Ontology Server refuses it before then (HTTP 401: the token was revoked, or the
server rotated its signing key or restarted), the module now drops it, fetches a new one and sends the lookup once
more, instead of failing every lookup until the token expires. Only a token the server has accepted before is
replaced: one it has never accepted (wrong client, audience or scope) isn't fetched again on every lookup, and a 403
isn't retried either.
An empty *OAuth2 token endpoint* is now reported as empty when the settings are saved (it used to fail with a server
error), and the `file_get_contents` fallback now keeps the body of a refused answer, so the settings check shows the
token endpoint's OAuth2 error on that path too.

## Terminology Changes

| Field                | <v0.3 Value                                             | v0.3 Value                                              |
|----------------------|---------------------------------------------------------|---------------------------------------------------------|
| HPO                  |
| Disorder CodeSystem  | http://www.omim.org                                     | http://www.omim.org                                     |
| Disorder ValueSet    | http://www.omim.org                                     | http://www.omim.org?vs                                  |
| Gene CodeSystem      | http://www.genenames.org                                | http://www.genenames.org/geneId                         |
| Gene ValueSet        | http://www.genenames.org                                | http://www.genenames.org/geneId?vs                      |
| Phenotype CodeSystem | http://purl.obolibrary.org/obo/hp.owl                   | http://purl.obolibrary.org/obo/hp.fhir                  |
| Phenotype ValueSet   | http://purl.obolibrary.org/obo/hp.owl?vs                | http://purl.obolibrary.org/obo/hp.fhir?vs               |
| SCT                  |
| Disorder CodeSystem  | http://snomed.info/sct                                  | http://snomed.info/sct                                  |
| Disorder ValueSet    | http://snomed.info/sct?fhir_vs=refset/32570581000036105 | http://snomed.info/sct?fhir_vs=refset/32570581000036105 |
| Gene CodeSystem      | http://www.genenames.org                                | http://www.genenames.org/geneId                         |
| Gene ValueSet        | http://www.genenames.org                                | http://www.genenames.org/geneId?vs                      |
| Phenotype CodeSystem | http://snomed.info/sct                                  | http://snomed.info/sct                                  |
| Phenotype ValueSet   | http://ga4gh.org/fhir/ValueSet/phenotype                | http://ga4gh.org/fhir/ValueSet/phenotype                |
| -------------------- | ------------------------------------------------------- | ------------------------------------------------------- |

This was changed again in version 0.5

| Field                | v0.3 Value                                              | v0.5 Value                                              |
|----------------------|---------------------------------------------------------|---------------------------------------------------------|
| HPO                  |
| Disorder CodeSystem  | http://www.omim.org                                     | http://www.omim.org                                     |
| Disorder ValueSet    | http://www.omim.org?vs                                  | http://www.omim.org/vs                                  |
| Gene CodeSystem      | http://www.genenames.org/geneId                         | http://purl.bioontology.org/ontology/HGNC/hgnc.owl      |
| Gene ValueSet        | http://www.genenames.org/geneId?vs                      | http://www.genenames.org                                |
| Phenotype CodeSystem | http://purl.obolibrary.org/obo/hp.owl                   | http://purl.obolibrary.org/obo/hp.owl                   |
| Phenotype ValueSet   | http://purl.obolibrary.org/obo/hp.owl?vs                | http://purl.obolibrary.org/obo/hp.owl?vs                |
| SCT                  |
| Disorder CodeSystem  | http://snomed.info/sct                                  | http://snomed.info/sct                                  |
| Disorder ValueSet    | http://snomed.info/sct?fhir_vs=refset/32570581000036105 | http://snomed.info/sct?fhir_vs=refset/32570581000036105 |
| Gene CodeSystem      | http://www.genenames.org                                | http://purl.bioontology.org/ontology/HGNC/hgnc.owl      |
| Gene ValueSet        | http://www.genenames.org                                | http://www.genenames.org                                |
| Phenotype CodeSystem | http://snomed.info/sct                                  | http://snomed.info/sct                                  |
| Phenotype ValueSet   | http://ga4gh.org/fhir/ValueSet/phenotype                | http://ga4gh.org/fhir/ValueSet/phenotype                |
| -------------------- | ------------------------------------------------------- | ------------------------------------------------------- |

In version 0.3.2 a new action tag **@PEDIGREE** was added, this will use the terminology configured as the default terminology.
The default terminology may be a custom set of terminology bindings.


# Large Data Issues
A redcap notes field can store up to 65K of character data. This should be fine if someone was typing a note, but with
adding an SVG representation of the pedigree diagram as well as the verbose nature of FHIR a large diagram can hit this
limit. The compress data option will tell the plugin how to handle large data.  
Compressed data will be gzipped, converted to base64 and have 'GZ:' appended to the start of the text.

# GA4GH FHIR Formation Limitations
There is a slight disconnect between the data that can be entered into the open-pedigree editor and what
is stored in the GA4GH FHIR format. The editor allows for the entry of a multi-person node, which represents multiple
offspring. In the GA4GH format these will be represented as a single individual and the count will be lost.

# PED and DADA2 Formats
In version 0.4 of this external module, support was added for the PED and DADA2 formats. Julie Williams from the 
[dada2 Foundation](https://dada2.org/) made the suggestion of using piping to pre-populate the pedigree diagram. The
two existing FHIR formats are a bit complex for such a procedure but the pedigree editor could already import and export
using the very simple PED format, which made it a possible candidate for piping. We had some success using `@CALCTEXT`
and `@DEFAULT` to build up a default value for the pedigree diagram using this PED format. We then extended the existing
PED format to include an information on life status and called this version DADA2 format. A slight tweak was made to the
PED format to allow lines starting with a `#` to be considered a comment. This is because new lines are not well
supported by CALCTEXT, and blank values are replaced by `____` with DEFAULT. The PEDX and DADA2X formats were added to
allow the SVG of the image to be included in the resulting format.

## PED format
The PED format described in the open-pedigree source as follows:

```
 * PED format:
 * (from http://pngu.mgh.harvard.edu/~purcell/plink/data.shtml#ped)
 *   Family ID
 *   Individual ID
 *   Paternal ID
 *   Maternal ID
 *   Sex (1=male; 2=female; other=unknown)
 *   Phenotype
 *
 *   Phenotype, by default, should be coded as:
 *      -9 missing
 *       0 missing
 *       1 unaffected
 *       2 affected
```
Here is an example:
```
OPENPED Proband Father Mother 1 2
OPENPED Mother 0 0 2 2
OPENPED Father 0 0 1 -9
OPENPED Sister Father Mother 2 2
```

**A couple with no children.** PED records only each person's parents, so it can't hold two partners who have no
children together. The editor writes such a couple with one extra row: a child of unknown sex whose ID is reserved,
`_placeholder_` and a number (`_placeholder_1`, `_placeholder_2`, ...). It reads that row back as the couple having no
children, and nothing is drawn for it. Here the proband (1) and their partner (2) have no children, as a *PED* or
*PEDX* field stores it (the editor numbers people when it stores PED):
```
OPENPED 1 0 0 1 -9
OPENPED 2 0 0 2 -9
OPENPED _placeholder_1 1 2 3 -9
```
*DADA2* and *DADA2X* store the same row with their life-status column: `DADA2 _placeholder_1 1 2 3 -9 1`. Another
program reading the file sees one child of unknown sex under the couple.

On reading, a reserved-ID row only means "no children" exactly as the editor writes it: not the first row (the
proband), a child of the couple, unknown sex, a missing phenotype (`-9` or `0`; in DADA2 also alive and not adopted),
and no partners or children of its own. If the couple also has other children, the row is left out. Any other row with
a reserved ID is an ordinary person. (In the *Export* dialog, where people can be written by name, external ID or
generation number, a person whose own ID starts with `_placeholder_` is written with an extra `_` in front, so it can't
be taken for one.)

## DADA2 format
The format is based on PED, but there is a field for life status and adopted, and the phenotype
mapping includes 0=missing; 1= unaffected; 2=affected; 3=Carrier; 4=Pre-symptomatic;-9=missing

First entry is the proband.

 * Family ID
 * Individual ID
 * Paternal ID
 * Maternal ID
 * Sex (1=male; 2=female; other=unknown)
 * Affected (1= unaffected; 2=affected; 3=Carrier; 4=Pre-symptomatic;other=unaffected)
 * Life Status (1=Alive; 2=Deceased; 3=Unborn; 4=Stillborn; 5=Miscarriage; 6=Aborted; other/blank=Alive)
 * Adopted Outs (0=Not Adopted; 1=Adopted Out; other/blank=Not Adopted)

Here is an example:
```
DADA2 1 2 3 1 2 1
DADA2 2 0 0 1 -9 2
DADA2 3 0 0 2 2 1
DADA2 4 3 2 2 3 1
```

## PEDX Format
The open-pedigree editor which is used to create the pedigree diagram returns an SVG of the diagram to the redcap. This
will be displayed in the form. The existing FHIR format includes this svg, but it may be removed if the fhir format with
the diagram is larger than 65K. This allows the external module to show the diagram if the form is returned to at a
later date. The PEDX and DADA2X format are meant to allow the same mechanism to exist but for these simpler formats.
The PEDX format is XML with two main elements, `<ped>` which contains the PED format of the diagram and `<image>`
which contains the SVG image of the diagram. Like the PED format, it should be possible to use `@CALCTEXT` and `@DEFAULT`
to pipe variables into the pedigree field to prepopulate the diagram.

```xml
<openpedigree>
    <ped>
OPENPED Proband Father Mother 1 2
OPENPED Mother 0 0 2 2
OPENPED Father 0 0 1 -9
OPENPED Sister Father Mother 2 2        
    </ped>
    <image>
        ...
    </image>
</openpedigree>
```

## DADAX Format
Like the PEDX format, DADA2X is the DADA2 format inside of an XML document to allow the svg image of the pedigree diagram
to be included.

```xml
<openpedigree>
    <dada2>
DADA2 1 2 3 1 2 1
DADA2 2 0 0 1 -9 2
DADA2 3 0 0 2 2 1
DADA2 4 3 2 2 3 1
    </dada2>
    <image>
        ...
    </image>
</openpedigree>
```

# Legacy FHIR Formation Limitations
Since 1.0.0 the legacy FHIR format is only read, never written; this section describes pedigrees saved in it by earlier
versions. Unfortunately the legacy FHIR format specification does not map all the data field in the open-pedigree editor into the
format. Additionally, some aspects of the mapping do not translate directly, where possible
naming conventions are used to try and account for these. For example the FHIR FamilyHistory resource has a single
name field which is a string. The pedigree editor has a first name, last name and a last name at birth, these were
written into the FamilyHistory resource as <first name> <last name> (<last name at birth>). When importing the FHIR
resource everything but the last word is the first name a trailing '(name)' will be taken as last name at birth.

Heredity options - This can be 'Childless' or 'Infertile' in the editor, but is not currently stored on the fhir resource.
Carrier Status - This can be 'Carrier' or 'Pre-symptomatic' in the editor, but is not currently stored on the fhir resource.
Evaluated - This is a checkbox in the editor, but is not currently stored on the fhir resource.
Lost Contact - This is a checkbox in the editor, but is not currently stored on the fhir resource. 
Multiple Sibling Nodes - In the editor you can create a single node to represent multiple siblings, at the moment these
will be saved as a single family history resource with no name and the number of siblings will be lost.

Phenotype and Candidate Genes are both stored as Observation Resources associated with a family history resource. The
system uses a naming convention to distinguish the two, otherwise it tries to match the code system to try and determine
if the observation represents a Phenotype or Candidate gene.

Life status - This can be 'unborn', 'stillborn' and 'aborted' with an associated gestation age. This will be written into
the deceasedString field on the family history resource in a form like 'stillborn 34 weeks'.

#Legacy FHIR format

This is a breakdown of how the legacy FHIR format used in version of the plugin before v0.3.

The FHIR format uses a Composition as a container for the data.
https://www.hl7.org/fhir/composition.html


The composition contains 2-3 sections:
- Patient Condition - Contains information on the proband
- Family History - Contains information on family members
- Pedigree Diagram (may not be present) - If present will contain the pedigree diagram

The base composition will look like:
```json
{
  "resourceType" : "Composition", 
  "status" : "preliminary", 
  "type" : {
      "coding" : {
        "system" : "http://loinc.org", 
        "code" : "11488-4",
        "display" : "Consult note"
      }
    }, 
  "subject" : {
      "type": "Patient",
      "reference": "#pat"
    },
  "date" : "2019-11-11T11:44:25-10:00",
  "title" : "Pedigree Details",	  
  "section" : [
          {
            "title": "Patient Condition",
            "entry": [
              {
                "type": "Condition",
                "reference": "#cond_0"
              },
              {
                "type": "Observation",
                "reference": "#fmh_clinical_0_0"
              }
            ]
          },
          {
            "title": "Family History",
            "code": {
              "coding": {
                "system": "http://loinc.org",
                "code": "10157-6",
                "display": "History of family member diseases"
              }
            },
            "entry": [
              {
                "type": "FamilyMemberHistory",
                "reference": "#FMH_0"
              },
              {
                "type": "FamilyMemberHistory",
                "reference": "#FMH_1"
              },
              {
                "type": "FamilyMemberHistory",
                "reference": "#FMH_2"
              }
            ]
          },
          {
            "title" : "Pedigree Diagram",
            "entry" : [{
              "type" : "DocumentReference",
              "reference" : "#pedigreeImage"
            }]
          }
        ], 
  "contained" : [
          //the resources
  ]
}
```

Within the pedigree editor each node contains the following data.
- parents - parent nodes - Are encoded in the fmh resource using an extension.
- partners - nodes who are/were a partner of the person
- twins - siblings associated with same birth
- monozygotic - a flag to indicate twin type
- disorders - Set of disorders associated with the person
- hpo terms - Set of phenotypes associated with the person
- candidate genes - Set of genes associated with the person
- carrier status - flag to indicate if the person is a carrier of the disorder
- childless status - flag to indicate if the person is childless
- Last name
- First name
- Last name at birth
- gender
- Date of Birth
- Date of Death
- life status - This can be 'unborn', 'stillborn' and 'aborted'.
- gestation age - Used with life status to indicate gestation age for the status
- comments
- external ID

Each node is converted into a Family Member History resource, including the proband.
https://www.hl7.org/FHIR/familymemberhistory.html

Three different extensions are used to add data to the family member history resource
- http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-parent - This extension is used to
  indicate the family members whom are the direct parents of this family member. The standard relationship field
  in family member history is how the person is related to the patient, not how other family members relate to
  each other.
- http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-sibling - This extension is used to
  indicate the family member who is a sibling of this family member. This is used primarily to indicate twins or
  similar same birth siblings.
- http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-observation - Links an observation
  resource to this family member. Normally in FHIR observations relate to the patient.

Disorders are encoded as a condition in the family member history record, which is not a separate resource. The
probands disorders will also have an associated Condition resource added (in the Patient Condition section).

Phenotypes and Genes are encoded as Observation resources.

Here is an example family member history resource
```json
{
      "resourceType": "FamilyMemberHistory",
      "id": "FMH_0",
      "status": "completed",
      "patient": {
        "type": "Patient",
        "reference": "#pat"
      },
      "name": "Jane Smith (Cooper)",
      "sex": {
        "coding": [
          {
            "system": "http://hl7.org/fhir/administrative-gender",
            "code": "female",
            "display": "Female"
          }
        ]
      },
      "relationship": {
        "coding": [
          {
            "system": "http://terminology.hl7.org/CodeSystem/v3-RoleCode",
            "code": "ONESELF",
            "display": "self"
          }
        ]
      },
      "extension": [
        {
          "url": "http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-parent",
          "extension": [
            {
              "url": "type",
              "valueCodeableConcept": {
                "coding": [
                  {
                    "system": "http://terminology.hl7.org/CodeSystem/v3-RoleCode",
                    "code": "NMTH",
                    "display": "natural mother"
                  }
                ]
              }
            },
            {
              "url": "reference",
              "valueReference": {
                "reference": "#FMH_1"
              }
            }
          ]
        },
        {
          "url": "http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-parent",
          "extension": [
            {
              "url": "type",
              "valueCodeableConcept": {
                "coding": [
                  {
                    "system": "http://terminology.hl7.org/CodeSystem/v3-RoleCode",
                    "code": "NFTH",
                    "display": "natural father"
                  }
                ]
              }
            },
            {
              "url": "reference",
              "valueReference": {
                "reference": "#FMH_2"
              }
            }
          ]
        },
        {
          "url": "http://hl7.org/fhir/StructureDefinition/family-member-history-genetics-observation",
          "valueReference": {
            "type": "Observation",
            "reference": "#fmh_clinical_0_0"
          }
        }
      ],
      "bornDate": "1970-02-10",
      "note": [
        {
          "text": "This is the comment"
        }
      ],
      "condition": [
        {
          "code": {
            "coding": [
              {
                "system": "http://snomed.info/sct",
                "code": "59494005",
                "display": "Congenital septal defect of heart"
              }
            ]
          }
        }
      ]
    }
```
