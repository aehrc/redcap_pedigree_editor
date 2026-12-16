# Changelog

## [1.1.0](https://github.com/aehrc/redcap_pedigree_editor/compare/v1.0.0...v1.1.0) (2026-12-16)


### Features

* a gene's result from the linked row (@PEDIGREE_FIELD geneResult) ([#83](https://github.com/aehrc/redcap_pedigree_editor/issues/83)) ([37bda49](https://github.com/aehrc/redcap_pedigree_editor/commit/37bda496b1a14bebd7cfe08702b86e23ae5eeac5))
* adopted in and adopted out, drawn in standard notation ([#89](https://github.com/aehrc/redcap_pedigree_editor/issues/89)) ([8bdc39f](https://github.com/aehrc/redcap_pedigree_editor/commit/8bdc39f8109811b2a7f61826d57369c7404ada21))
* bundle open-pedigree 1.6.0 - a partner without a child, and fixes for issues 7 and 8 ([#76](https://github.com/aehrc/redcap_pedigree_editor/issues/76)) ([cd012d1](https://github.com/aehrc/redcap_pedigree_editor/commit/cd012d1539afc6687015b13b0a7a6c67f0517627))
* bundle open-pedigree 2.1.0 - a result for each gene ([#81](https://github.com/aehrc/redcap_pedigree_editor/issues/81)) ([0bcac47](https://github.com/aehrc/redcap_pedigree_editor/commit/0bcac47c67dbdf206c7dd9b75542b7b1617e7685))
* bundle open-pedigree 2.2.0 - imports list every problem in the file ([#82](https://github.com/aehrc/redcap_pedigree_editor/issues/82)) ([14d0e9e](https://github.com/aehrc/redcap_pedigree_editor/commit/14d0e9e9e80c4ac2a452a0667708fd104a94b247))
* bundle open-pedigree 2.4.0 - black-and-white patterns and PNG export ([#84](https://github.com/aehrc/redcap_pedigree_editor/issues/84)) ([2088d6a](https://github.com/aehrc/redcap_pedigree_editor/commit/2088d6ace8081dc321b053f267a649d355ae0a0a))


### Bug Fixes

* bundle open-pedigree 2.5.1 - a pedigree that fails to load is offered templates and never replaced unasked ([#94](https://github.com/aehrc/redcap_pedigree_editor/issues/94)) ([a82d7b5](https://github.com/aehrc/redcap_pedigree_editor/commit/a82d7b53e6a4d6bb274bf04266687774742b6892))
* check the Ontology Server's TLS certificate and treat refused requests as failures ([#96](https://github.com/aehrc/redcap_pedigree_editor/issues/96)) ([546b6e3](https://github.com/aehrc/redcap_pedigree_editor/commit/546b6e341c111b765e863045e98f8e8bd7dabdc7))
* follow REDCap's proxy rule and retry a failed certificate check with REDCap's CA bundle ([#98](https://github.com/aehrc/redcap_pedigree_editor/issues/98)) ([6600620](https://github.com/aehrc/redcap_pedigree_editor/commit/6600620e6f6db639fdf53a8b22049c902a78d97a))
* hand the pedigree directly between the form and the editor window ([#79](https://github.com/aehrc/redcap_pedigree_editor/issues/79)) ([b2a232a](https://github.com/aehrc/redcap_pedigree_editor/commit/b2a232a032a10c8418db87dc58bf82c42f2fa547))
* pass REDCap's External Module security scan, except one finding for VUMC ([#99](https://github.com/aehrc/redcap_pedigree_editor/issues/99)) ([522191b](https://github.com/aehrc/redcap_pedigree_editor/commit/522191b018da7fb68ea1c15b3abc657f1be1a743))
* refuse a terminology-server token that could inject a header ([#88](https://github.com/aehrc/redcap_pedigree_editor/issues/88)) ([2d0715e](https://github.com/aehrc/redcap_pedigree_editor/commit/2d0715ec2ef03dc265c795d4747384501bfe9326))
* refuse HTTP redirects from the Ontology Server unless an admin allows them ([#95](https://github.com/aehrc/redcap_pedigree_editor/issues/95)) ([b358f90](https://github.com/aehrc/redcap_pedigree_editor/commit/b358f90430ab644b44345766ed72ab1cf881deb6))
* replace a refused cached token, refuse non-http(s) URLs, keep the fallback's refusal body ([#97](https://github.com/aehrc/redcap_pedigree_editor/issues/97)) ([0cde62a](https://github.com/aehrc/redcap_pedigree_editor/commit/0cde62ad8442e02a7bd770b40a163d32251233e1))
* use open-pedigree's resolvable FHIR definition URLs ([#80](https://github.com/aehrc/redcap_pedigree_editor/issues/80)) ([b88d1ef](https://github.com/aehrc/redcap_pedigree_editor/commit/b88d1ef8ddda883b5006c86a3b15baa15684e45b))

## [1.0.0](https://github.com/aehrc/redcap_pedigree_editor/compare/v0.4.1...v1.0.0) (2026-11-05)


### ⚠ BREAKING CHANGES

* removes the `@PEDIGREE_HPO`/`@PEDIGREE_SCT` action tags. Terminology is now always taken from the project/system *Default Terminology* setting - existing fields tagged `@PEDIGREE_HPO`/`@PEDIGREE_SCT` will stop being recognised as pedigree fields; update them to a bare `@PEDIGREE` tag and set *Default Terminology* accordingly.

### Features

* add repeating-instrument linking, re-targeted onto RecordLinkProvider ([#9](https://github.com/aehrc/redcap_pedigree_editor/issues/9)) ([a1a8566](https://github.com/aehrc/redcap_pedigree_editor/commit/a1a85668735820676629d5597e76a28473d7da5b))
* bring a linked row's values in when a person is linked ([#23](https://github.com/aehrc/redcap_pedigree_editor/issues/23)) ([49c6366](https://github.com/aehrc/redcap_pedigree_editor/commit/49c6366140609f01f43483b2711f94048d5b6e38))
* close the Edit in REDCap window after its row is saved ([#19](https://github.com/aehrc/redcap_pedigree_editor/issues/19)) ([d274c95](https://github.com/aehrc/redcap_pedigree_editor/commit/d274c95802f302137ed8854d14d1adc26ad71c91))
* create a person's row in REDCap from the pedigree editor ([#21](https://github.com/aehrc/redcap_pedigree_editor/issues/21)) ([b74772b](https://github.com/aehrc/redcap_pedigree_editor/commit/b74772be71cd2fc39537ba868d3a06568ab5acd6))
* describe @PEDIGREE and @PEDIGREE_FIELD in REDCap's Action Tags help ([#36](https://github.com/aehrc/redcap_pedigree_editor/issues/36)) ([850190c](https://github.com/aehrc/redcap_pedigree_editor/commit/850190c00e0a63c605677a2649f519f4de2a4601))
* edit linked rows in REDCap's own form, re-importing on close ([#14](https://github.com/aehrc/redcap_pedigree_editor/issues/14)) ([b97f823](https://github.com/aehrc/redcap_pedigree_editor/commit/b97f823dc0d1eb2189f680d0daec4231ede626b0))
* gate record linking on record existence and scope it to the current record ([#13](https://github.com/aehrc/redcap_pedigree_editor/issues/13)) ([1651213](https://github.com/aehrc/redcap_pedigree_editor/commit/165121333f25aa1e5cf8afba2dbb9557b646119d))
* let ontology fields feed the pedigree's legends ([#33](https://github.com/aehrc/redcap_pedigree_editor/issues/33)) ([67f6cb1](https://github.com/aehrc/redcap_pedigree_editor/commit/67f6cb1e8310f2e6335705d6b7d83408ca9ba9da))
* tell the user when linked rows changed in REDCap since the pedigree was saved ([#66](https://github.com/aehrc/redcap_pedigree_editor/issues/66)) ([c5bed7a](https://github.com/aehrc/redcap_pedigree_editor/commit/c5bed7a78520af8462e9632b37b68b1f3af2107f))
* write pedigree relationships into REDCap fields ([#41](https://github.com/aehrc/redcap_pedigree_editor/issues/41)) ([0ec2413](https://github.com/aehrc/redcap_pedigree_editor/commit/0ec2413b421c4ca213b01d27ae01652d19fb7b9d))


### Bug Fixes

* add CI/CD pipeline; fix reflected XSS in TerminologyService ([#10](https://github.com/aehrc/redcap_pedigree_editor/issues/10)) ([412a73a](https://github.com/aehrc/redcap_pedigree_editor/commit/412a73abb737a945af9811bd28e54c8178ee78ff))
* bundle open-pedigree 1.4.10, so legacy pedigrees keep their term names and codes ([#57](https://github.com/aehrc/redcap_pedigree_editor/issues/57)) ([852138a](https://github.com/aehrc/redcap_pedigree_editor/commit/852138a137aafc8ee9c4fdde7698bf40fa59a374))
* bundle open-pedigree 1.4.11, so a parent is related as mother or father by their own gender ([#59](https://github.com/aehrc/redcap_pedigree_editor/issues/59)) ([16ab6f1](https://github.com/aehrc/redcap_pedigree_editor/commit/16ab6f10ffad3ce5aae39dfd2e31699b69fcb5c5))
* bundle open-pedigree 1.4.12, so same-sex parents read back and the deceased aren't saved as unborn ([#62](https://github.com/aehrc/redcap_pedigree_editor/issues/62)) ([3f40460](https://github.com/aehrc/redcap_pedigree_editor/commit/3f404605e4096e20699f355a62f0d3e76ac3f923))
* bundle open-pedigree 1.4.14, so the node form shows each person's own answers and a blank drop-down shows '-' ([#64](https://github.com/aehrc/redcap_pedigree_editor/issues/64)) ([65c1b40](https://github.com/aehrc/redcap_pedigree_editor/commit/65c1b40e846d415bfb33c2e45eb749bb0c47e278))
* bundle open-pedigree 1.4.7, so linked people are counted once in the legends ([#52](https://github.com/aehrc/redcap_pedigree_editor/issues/52)) ([67676f5](https://github.com/aehrc/redcap_pedigree_editor/commit/67676f5bc00bca4662b8be3b83dd61044ccfb698))
* bundle open-pedigree 1.4.8, so legend values are saved with their codings ([#53](https://github.com/aehrc/redcap_pedigree_editor/issues/53)) ([838abfd](https://github.com/aehrc/redcap_pedigree_editor/commit/838abfd2f65ebb69182aea02cb6a1292eb78f014))
* bundle open-pedigree 1.4.9, so legend codings survive reloads and HPO codes are looked up ([#54](https://github.com/aehrc/redcap_pedigree_editor/issues/54)) ([af1735b](https://github.com/aehrc/redcap_pedigree_editor/commit/af1735bc2e998039d4a8c9a3381ddaec99300487))
* bundle open-pedigree 1.5.1 - changing Default Terminology keeps saved codes ([#68](https://github.com/aehrc/redcap_pedigree_editor/issues/68)) ([2e20e71](https://github.com/aehrc/redcap_pedigree_editor/commit/2e20e7178ef0559053b51ab3f4835753d27c4dc9))
* bundle open-pedigree 1.5.2 - redo works again ([#69](https://github.com/aehrc/redcap_pedigree_editor/issues/69)) ([724c0df](https://github.com/aehrc/redcap_pedigree_editor/commit/724c0dfe8f8a8990b3f9ec6b03da7d7df82e415f))
* bundle open-pedigree 1.5.3 - custom legend answers kept on opening, radio reset ([#71](https://github.com/aehrc/redcap_pedigree_editor/issues/71)) ([7566ef0](https://github.com/aehrc/redcap_pedigree_editor/commit/7566ef0ae249e8e1193e5f2e998e5a64b965135e))
* bundle open-pedigree 1.5.5 - choice defaults, typing and paste, fetus and adoption kept ([#74](https://github.com/aehrc/redcap_pedigree_editor/issues/74)) ([a39ccac](https://github.com/aehrc/redcap_pedigree_editor/commit/a39ccac3ca89ec56a527a16912a2befb952c6dee))
* honour the project-level Allow manual entry setting ([#51](https://github.com/aehrc/redcap_pedigree_editor/issues/51)) ([25cfe92](https://github.com/aehrc/redcap_pedigree_editor/commit/25cfe921f2417c3f5b910df00a4f34e49e66544c))
* link a Create in REDCap row after any save button, confirmed by the module ([#70](https://github.com/aehrc/redcap_pedigree_editor/issues/70)) ([be45170](https://github.com/aehrc/redcap_pedigree_editor/commit/be451701be46483a2c5417021c0066ce53baa131))
* open pedigrees saved in the legacy FHIR format again (bundle open-pedigree 1.4.5) ([#32](https://github.com/aehrc/redcap_pedigree_editor/issues/32)) ([7ff9359](https://github.com/aehrc/redcap_pedigree_editor/commit/7ff93596ded981322227ae5f2d7817008b2edcb9))
* read checkbox options whose codes REDCap renames in exports ([#15](https://github.com/aehrc/redcap_pedigree_editor/issues/15)) ([80f2f30](https://github.com/aehrc/redcap_pedigree_editor/commit/80f2f30b4a66e2a4d7807a45ad709f4905ab6940))
* read the linked instrument from one event per arm in longitudinal projects ([#18](https://github.com/aehrc/redcap_pedigree_editor/issues/18)) ([8346839](https://github.com/aehrc/redcap_pedigree_editor/commit/83468392b6c8a2de260f71d206bad60e6ad8a14d))
* say when a read fails, not that the record isn't in your Data Access Group ([#72](https://github.com/aehrc/redcap_pedigree_editor/issues/72)) ([ac5e567](https://github.com/aehrc/redcap_pedigree_editor/commit/ac5e567ac78e1304b89fec8e837c754d14f928e6))
* send cleared REDCap fields to the pedigree so re-import clears them ([#16](https://github.com/aehrc/redcap_pedigree_editor/issues/16)) ([dd6ca77](https://github.com/aehrc/redcap_pedigree_editor/commit/dd6ca7718e10f0db7236e9ccf5bbea3e15a3fd6f))
* show and search a search field's choice label, not its code ([#26](https://github.com/aehrc/redcap_pedigree_editor/issues/26)) ([446cbbd](https://github.com/aehrc/redcap_pedigree_editor/commit/446cbbd84ca5c9029aacef48c8ded8ffa6db4cf0))
* store a JSON pedigree so REDCap's data import can't break it ([#27](https://github.com/aehrc/redcap_pedigree_editor/issues/27)) ([e33cfd0](https://github.com/aehrc/redcap_pedigree_editor/commit/e33cfd0a993e312a37c399ac577632b609ebdb5e))
* translate branching logic that compares with an empty value, instead of failing ([#34](https://github.com/aehrc/redcap_pedigree_editor/issues/34)) ([f64d3d7](https://github.com/aehrc/redcap_pedigree_editor/commit/f64d3d7f3a1849e3307167df9eb1dece3f335a1b))

## [0.4.1] - 2025-07-31
- Fix a bug in project settings

## [0.4] - 2023-11-15
- Add support for alternative pedigree storage formats (in addition to FHIR), enabling simple pedigrees to be built by piping in earlier form fields

## [0.3.2] - 2022-06-01
- Add a `@PEDIGREE` action tag allowing the terminology to use to be configured via module settings, rather than hard-coded to SNOMED CT/HPO as `@PEDIGREE_SCT`/`@PEDIGREE_HPO` do

## [0.3.1] - 2021-12-02
- Upgrade `open-pedigree`: fix loading pedigrees with a gene/phenotype that has no terminology, fix gene colour display in nodes, more graceful error handling

## [0.3] - 2021-11-19
- Upgrade `open-pedigree` to support the new GA4GH FHIR storage format
- Fetch terminology data via a REDCap web service backed by a FHIR terminology server, instead of binding directly

## [0.2.1] - 2020-11-13
- Don't fail FHIR server URL validation when `curl` isn't available in the PHP install
- Stop referencing `open-pedigree` files via the REDCap API endpoint, which didn't work

## [0.2] - 2020-06-29
- Upgrade `open-pedigree` to store an SVG rendering of the diagram (via a `DocumentReference`) alongside the FHIR data, and show that instead of the interactive editor where possible
- Add a "Compress Data" setting (never / only if over 65K / always) to handle the SVG addition pushing stored data past REDCap's field size limit

## [0.1.1] - 2020-06-23
- Allow the pedigree editor control to activate inside a survey, not just a standard data entry form

## [0.1] - 2020-01-28
- Initial release: a notes field tagged with an annotation is hidden/disabled and replaced with a pedigree editor window, serialising the diagram as FHIR `Composition` JSON back into the field
